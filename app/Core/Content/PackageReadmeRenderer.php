<?php

/**
 * Renders a theme's or plugin's README for its admin details panel.
 *
 * @package LumoraPress
 * @subpackage Content
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.8.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Content;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * A README arrives with a third-party package, so it is treated as untrusted:
 * the parsed Markdown is sanitized and then narrowed further to suit the
 * admin page it is shown on.
 */
final class PackageReadmeRenderer
{
    /** The panel's own title is an h3, so a README's top heading sits one below it. */
    private const TOP_HEADING_LEVEL = 4;

    public function __construct(
        private readonly MarkdownParser $markdown = new MarkdownParser(),
        private readonly HtmlSanitizer $sanitizer = new HtmlSanitizer(),
    ) {
    }

    public static function isMarkdown(string $filename): bool
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'md';
    }

    /**
     * @param string $packageUrl URL of the package's folder, which relative image paths are resolved against
     *
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public function render(string $source, string $packageUrl): string
    {
        $html = $this->sanitizer->clean($this->markdown->toHtml($source));

        if ($html === '') {
            return '';
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><div id="lp-readme-root">' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();

        $root = $dom->getElementById('lp-readme-root');

        if ($root === null) {
            return '';
        }

        $xpath = new DOMXPath($dom);
        $this->restrictLinks($xpath, $root);
        $this->resolveImages($xpath, $root, rtrim($packageUrl, '/') . '/');
        // The panel is copied into a dialog, and a README's own ids could
        // duplicate or take over ids the admin scripts look for.
        foreach (iterator_to_array($xpath->query('.//*[@id]', $root) ?: []) as $element) {
            if ($element instanceof DOMElement) {
                $element->removeAttribute('id');
            }
        }
        $this->shiftHeadings($xpath, $root);

        $output = '';

        foreach (iterator_to_array($root->childNodes) as $child) {
            $output .= $dom->saveHTML($child);
        }

        return trim($output);
    }

    /**
     * Only links that leave for another site survive. A relative or fragment
     * link would point somewhere in the admin, so just its text is kept.
     */
    private function restrictLinks(DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//a', $root) ?: []) as $link) {
            if (!$link instanceof DOMElement || $link->parentNode === null) {
                continue;
            }

            if (preg_match('#^(?:https?://|mailto:)#i', $link->getAttribute('href')) === 1) {
                $link->setAttribute('target', '_blank');
                $link->setAttribute('rel', 'noopener noreferrer');

                continue;
            }

            while ($link->firstChild !== null) {
                $link->parentNode->insertBefore($link->firstChild, $link);
            }

            $link->parentNode->removeChild($link);
        }
    }

    /**
     * Relative image paths are resolved inside the package's own folder.
     * Anything else that is not a full http(s) address is replaced by its
     * alt text, so a README can't make the browser request an admin URL.
     */
    private function resolveImages(DOMXPath $xpath, DOMElement $root, string $packageUrl): void
    {
        foreach (iterator_to_array($xpath->query('.//img', $root) ?: []) as $image) {
            if (!$image instanceof DOMElement || $image->parentNode === null) {
                continue;
            }

            $source = $image->getAttribute('src');

            if (preg_match('#^https?://#i', $source) === 1) {
                continue;
            }

            $path = preg_replace('#^(?:\./)+#', '', $source) ?? '';

            if (preg_match('#^[A-Za-z0-9_-][A-Za-z0-9_./ -]*\.(?:png|jpe?g|gif|webp|svg)$#i', $path) === 1 && !str_contains($path, '..')) {
                $image->setAttribute('src', $packageUrl . str_replace(' ', '%20', $path));

                continue;
            }

            $image->parentNode->replaceChild($root->ownerDocument->createTextNode($image->getAttribute('alt')), $image);
        }
    }

    private function shiftHeadings(DOMXPath $xpath, DOMElement $root): void
    {
        $headings = iterator_to_array($xpath->query('.//h1|.//h2|.//h3|.//h4|.//h5|.//h6', $root) ?: []);

        if ($headings === []) {
            return;
        }

        $highest = min(array_map(static fn (DOMElement $heading): int => (int) substr($heading->tagName, 1), $headings));

        foreach ($headings as $heading) {
            $level = min(6, (int) substr($heading->tagName, 1) - $highest + self::TOP_HEADING_LEVEL);
            $replacement = $root->ownerDocument->createElement('h' . $level);

            if ($heading->hasAttribute('class')) {
                $replacement->setAttribute('class', $heading->getAttribute('class'));
            }

            while ($heading->firstChild !== null) {
                $replacement->appendChild($heading->firstChild);
            }

            $heading->parentNode?->replaceChild($replacement, $heading);
        }
    }
}
