<?php

/**
 * Converts rendered post HTML into Tumblr's Neue Post Format blocks.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.6.0
 */

declare(strict_types=1);

namespace LumoraPress\Plugins\Crossposter;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Tumblr counts text length and formatting offsets in Unicode code points,
 * so every position here is measured with mb_ functions.
 */
final class TumblrContentConverter
{
    private const MAX_TEXT = 4096;
    private const MAX_BLOCKS = 1000;
    private const MAX_IMAGES = 30;
    private const MAX_LINK_BLOCKS = 10;
    private const MAX_INLINE_LINKS = 100;

    private const SKIPPED = ['script', 'style', 'form', 'input', 'button', 'select', 'textarea', 'svg', 'noscript', 'template'];

    private const INLINE_FORMATS = ['strong' => 'bold', 'b' => 'bold', 'em' => 'italic', 'i' => 'italic', 's' => 'strikethrough', 'del' => 'strikethrough', 'strike' => 'strikethrough', 'small' => 'small'];

    private const CONTAINERS = ['p', 'div', 'section', 'article', 'aside', 'header', 'footer', 'nav', 'main', 'figure', 'figcaption', 'blockquote', 'pre', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'dl', 'dt', 'dd', 'details', 'summary', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr'];

    /** @var array<int, array<string, mixed>> */
    private array $blocks = [];

    private string $text = '';

    /** @var array<int, array<string, mixed>> */
    private array $formatting = [];

    private ?string $subtype = null;
    private int $indent = 0;
    private bool $preformatted = false;
    private int $images = 0;
    private int $linkBlocks = 0;
    private int $inlineLinks = 0;

    private const MAX_PER_ROW = 3;

    /** @var array<int, int> Image block position => the gallery or paragraph it came from. */
    private array $imageGroups = [];

    public function __construct(private readonly string $siteOrigin, private readonly bool $fullImages = true)
    {
    }

    /** @return array<int, array<string, mixed>> */
    public function convert(string $html): array
    {
        $this->blocks = [];
        $this->text = '';
        $this->formatting = [];
        $this->imageGroups = [];
        $this->subtype = null;
        $this->indent = 0;
        $this->preformatted = false;
        $this->images = $this->linkBlocks = $this->inlineLinks = 0;

        if (trim($html) === '') {
            return [];
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $document->getElementsByTagName('body')->item(0);

        if ($body !== null) {
            $this->walk($body);
        }

        $this->flush();

        // Two blocks are left free for the title and the link back.
        return array_slice($this->blocks, 0, self::MAX_BLOCKS - 2);
    }

    /**
     * Rows for the blocks of the last conversion, so images that sit side by side on the site still do.
     *
     * @param int $count How many blocks there are.
     * @return array<int, array<int, int>> Block positions, row by row.
     */
    public function rows(int $count): array
    {
        $rows = [];
        $group = null;

        for ($position = 0; $position < $count; $position++) {
            $own = $this->imageGroups[$position] ?? null;
            $last = array_key_last($rows);

            if ($own !== null && $own === $group && count($rows[$last]) < self::MAX_PER_ROW) {
                $rows[$last][] = $position;
            } else {
                $rows[] = [$position];
            }

            $group = $own;
        }

        return $rows;
    }

    /** The nearest list, gallery or paragraph around an image. */
    private static function groupOf(DOMElement $element): ?int
    {
        for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            if (in_array(strtolower($node->tagName), ['ul', 'ol', 'p'], true) || str_contains($node->getAttribute('class'), 'gallery__')) {
                return spl_object_id($node);
            }
        }

        return null;
    }

    private function walk(DOMNode $parent): void
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMText) {
                $this->append($node->textContent);
            } elseif ($node instanceof DOMElement) {
                $this->element($node);
            }
        }
    }

    private function element(DOMElement $element): void
    {
        $tag = strtolower($element->tagName);

        if (in_array($tag, self::SKIPPED, true)) {
            return;
        }

        if ($tag === 'br') {
            $this->text = rtrim($this->text, ' ') . "\n";

            return;
        }

        if ($tag === 'img') {
            $this->image($element);

            return;
        }

        if (in_array($tag, ['iframe', 'video', 'audio'], true)) {
            $this->embed($element);

            return;
        }

        if (isset(self::INLINE_FORMATS[$tag])) {
            $this->formatted($element, ['type' => self::INLINE_FORMATS[$tag]]);

            return;
        }

        if ($tag === 'a') {
            $url = $this->absolute($element->getAttribute('href'));
            $thumbnail = $url !== null && $this->fullImages ? self::thumbnailLinkingTo($element, $url) : null;

            // Tumblr opens its own images full screen, so sending the full file keeps what the link did.
            if ($thumbnail !== null) {
                $this->image($thumbnail, $url);

                return;
            }

            if ($url !== null && $this->inlineLinks < self::MAX_INLINE_LINKS) {
                $this->inlineLinks++;
                $this->formatted($element, ['type' => 'link', 'url' => $url]);
            } else {
                $this->walk($element);
            }

            return;
        }

        if ($tag === 'td' || $tag === 'th') {
            if ($this->text !== '') {
                $this->text = rtrim($this->text) . ' | ';
            }

            $this->walk($element);

            return;
        }

        if (!in_array($tag, self::CONTAINERS, true)) {
            $this->walk($element);

            return;
        }

        $this->block($element, $tag);
    }

    private function block(DOMElement $element, string $tag): void
    {
        $this->flush();

        [$subtype, $indent, $preformatted] = [$this->subtype, $this->indent, $this->preformatted];

        if ($tag === 'h1') {
            $this->subtype = 'heading1';
        } elseif (preg_match('/^h[2-6]$/', $tag) === 1) {
            $this->subtype = 'heading2';
        } elseif ($tag === 'blockquote') {
            $this->subtype = 'indented';
        } elseif ($tag === 'pre') {
            $this->subtype = 'chat';
            $this->preformatted = true;
        } elseif ($tag === 'li') {
            $list = $element->parentNode instanceof DOMElement ? strtolower($element->parentNode->tagName) : 'ul';
            $this->subtype = $list === 'ol' ? 'ordered-list-item' : 'unordered-list-item';
            $depth = 0;

            for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
                $depth += in_array(strtolower($node->tagName), ['ul', 'ol'], true) ? 1 : 0;
            }

            $this->indent = min(7, max(0, $depth - 1));
        }

        $this->walk($element);
        $this->flush();

        [$this->subtype, $this->indent, $this->preformatted] = [$subtype, $indent, $preformatted];
    }

    private function append(string $text): void
    {
        if (!$this->preformatted) {
            $text = (string) preg_replace('/[ \t\r\n\f]+/', ' ', $text);

            if ($this->text === '' || str_ends_with($this->text, ' ') || str_ends_with($this->text, "\n")) {
                $text = ltrim($text, ' ');
            }
        }

        $this->text .= $text;
    }

    /** @param array<string, mixed> $format */
    private function formatted(DOMElement $element, array $format): void
    {
        $start = mb_strlen($this->text);
        $blocksBefore = count($this->blocks);
        $this->walk($element);

        // A block or image inside the element has already closed the text it started in.
        if (count($this->blocks) !== $blocksBefore) {
            $start = 0;
        }

        $end = mb_strlen($this->text);

        if ($end > $start) {
            // Italics inside italics would overlap, which Tumblr refuses; the outer range already covers it.
            $this->formatting = array_values(array_filter(
                $this->formatting,
                static fn (array $inner): bool => $inner['type'] !== $format['type'] || $inner['start'] < $start,
            ));
            $this->formatting[] = ['start' => $start, 'end' => $end] + $format;
        }
    }

    private function image(DOMElement $element, ?string $fullUrl = null): void
    {
        $url = $fullUrl ?? $this->absolute($element->getAttribute('src'));

        if ($url === null || $this->images >= self::MAX_IMAGES) {
            return;
        }

        $this->flush();
        $this->images++;
        $group = self::groupOf($element);

        if ($group !== null) {
            $this->imageGroups[count($this->blocks)] = $group;
        }
        $block = ['type' => 'image', 'media' => [['url' => $url]]];
        $alt = trim($element->getAttribute('alt'));

        if ($alt !== '') {
            $block['alt_text'] = mb_substr($alt, 0, 4096);
        }

        $this->blocks[] = $block;
    }

    /** The image inside a link to an image file, when the link holds nothing else. */
    private static function thumbnailLinkingTo(DOMElement $link, string $url): ?DOMElement
    {
        if (preg_match('#\.(?:jpe?g|png|gif|webp)$#i', (string) parse_url($url, PHP_URL_PATH)) !== 1
            || trim($link->textContent) !== '') {
            return null;
        }

        $images = $link->getElementsByTagName('img');

        return $images->length === 1 ? $images->item(0) : null;
    }

    private function embed(DOMElement $element): void
    {
        $source = $element->getAttribute('src');

        if ($source === '') {
            $source = $element->getElementsByTagName('source')->item(0)?->getAttribute('src') ?? '';
        }

        $url = $this->absolute($source);

        if ($url !== null && $this->linkBlocks < self::MAX_LINK_BLOCKS) {
            $this->flush();
            $this->linkBlocks++;
            $this->blocks[] = ['type' => 'link', 'url' => self::watchUrl($url)];
        }
    }

    /** A video player's address is no use to a reader who follows it, so link the video's own page. */
    private static function watchUrl(string $url): string
    {
        if (preg_match('#^https?://(?:www\.)?youtube(?:-nocookie)?\.com/embed/(?!videoseries)([A-Za-z0-9_-]{6,15})/?(?:\?(.*))?$#', $url, $m) === 1) {
            parse_str($m[2] ?? '', $query);
            $start = $query['start'] ?? null;

            return 'https://www.youtube.com/watch?v=' . $m[1] . (is_string($start) && ctype_digit($start) ? '&t=' . $start . 's' : '');
        }

        // An unlisted video's player address carries a key the plain page would lose, so it is left alone.
        if (preg_match('#^https?://player\.vimeo\.com/video/(\d+)/?$#', $url, $m) === 1) {
            return 'https://vimeo.com/' . $m[1];
        }

        return $url;
    }

    private function absolute(string $url): ?string
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '#')) {
            return null;
        }

        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
            return preg_match('#^(https?|mailto):#i', $url) === 1 ? $url : null;
        }

        return $this->siteOrigin . '/' . ltrim($url, '/');
    }

    private function flush(): void
    {
        $leading = $this->preformatted ? 0 : mb_strlen($this->text) - mb_strlen(ltrim($this->text));
        $text = $this->preformatted ? rtrim($this->text, "\n") : trim($this->text);
        $formatting = $this->formatting;
        $this->text = '';
        $this->formatting = [];

        if (trim($text) === '') {
            return;
        }

        $length = mb_strlen($text);

        for ($offset = 0; $offset < $length; $offset += self::MAX_TEXT) {
            $block = ['type' => 'text', 'text' => mb_substr($text, $offset, self::MAX_TEXT)];

            if ($this->subtype !== null) {
                $block['subtype'] = $this->subtype;
            }

            if ($this->indent > 0) {
                $block['indent_level'] = $this->indent;
            }

            $size = mb_strlen($block['text']);

            foreach ($formatting as $format) {
                $start = max(0, $format['start'] - $leading - $offset);
                $end = min($size, $format['end'] - $leading - $offset);

                if ($end > $start) {
                    $block['formatting'][] = ['start' => $start, 'end' => $end] + $format;
                }
            }

            $this->blocks[] = $block;
        }
    }
}
