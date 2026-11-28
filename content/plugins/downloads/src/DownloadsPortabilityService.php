<?php

/**
 * Exports downloads, their categories and their files to a ZIP, and imports such a ZIP, in steps.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

namespace LumoraPress\Plugins\Downloads;

use DateTimeImmutable;
use LumoraPress\Models\ContentFormat;
use LumoraPress\Services\FolderService;
use LumoraPress\Services\MediaService;
use LumoraPress\Services\MediaStatsService;
use LumoraPress\Services\RedirectService;
use LumoraPress\Services\ThumbnailService;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Both directions keep their progress in a plain array the caller stores between
 * requests, so a large library stays within shared-hosting limits.
 *
 * Only download data is written: no option is ever read, so the GitHub token and
 * other credentials can't end up in an export. On import, archive entry names are
 * never used as paths; each file is unpacked to a name chosen here and then goes
 * through the Media Library's own size and type checks.
 */
final class DownloadsPortabilityService
{
    private const FORMAT_VERSION = 1;

    private const MANIFEST_NAME = 'downloads.json';

    private const MAX_MANIFEST_BYTES = 20 * 1024 * 1024;

    private const MAX_FILE_BYTES = 100 * 1024 * 1024;

    private const BATCH_MAX_ITEMS = 10;

    private const BATCH_MAX_BYTES = 25 * 1024 * 1024;

    // Already compressed, so deflating them again only costs time.
    private const STORED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'zip', 'rar', '7z', 'mp3', 'mp4', 'webm', 'mov', 'ogg', 'm4a'];

    public function __construct(
        private readonly DownloadCategoryService $categories,
        private readonly DownloadService $downloads,
        private readonly MediaService $media,
        private readonly RedirectService $redirects,
        private readonly FolderService $folders,
        private readonly MediaStatsService $mediaStats,
        private readonly GitHubSourceStore $github,
        private readonly string $uploadsPath,
        private readonly string $siteUrl,
        private readonly string $basePath,
        private readonly string $workingDirectory,
        private readonly string $appVersion = '',
        private readonly ?ThumbnailService $thumbnails = null,
    ) {
    }

    /**
     * Writes the manifest and lists the files still to be added.
     *
     * @return array<string, mixed> state for exportStep()
     */
    public function beginExport(): array
    {
        $files = [];
        $queue = [];
        $missing = [];
        $folderPaths = $this->folderPaths();
        $rows = [];

        foreach ($this->downloads->listAllForExport() as $download) {
            $description = $download->description;
            $references = $this->extractReferences($description, $files, $queue, $missing);
            $source = $this->github->find($download->id);
            $images = [];

            foreach ($source === null ? [] : $this->github->images($download->id) as $image) {
                $key = $this->addMediaFile($image['mediaId'], $files, $queue, $missing, $download->title);

                if ($key !== null) {
                    $images[] = ['path' => $image['repoPath'], 'sha' => $image['blobSha'], 'media' => $key];
                }
            }

            $redirect = $download->redirectId !== null ? $this->redirects->find($download->redirectId) : null;

            $rows[] = [
                'title' => $download->title,
                'description' => $description,
                'descriptionFormat' => $download->descriptionFormat->value,
                'references' => $references,
                'categoryId' => $download->categoryId,
                'folder' => $folderPaths[$download->folderId ?? 0] ?? [],
                'type' => $download->type->value,
                'createdAt' => $download->createdAt->format('Y-m-d H:i:s'),
                'updatedAt' => $download->updatedAt->format('Y-m-d H:i:s'),
                'trashedAt' => $download->trashedAt?->format('Y-m-d H:i:s'),
                'downloadCount' => $this->downloads->downloadCount($download),
                'file' => $download->mediaId !== null ? $this->addMediaFile($download->mediaId, $files, $queue, $missing, $download->title) : null,
                'fileOwned' => $download->mediaOwned,
                'thumbnail' => $download->thumbnailMediaId !== null ? $this->addMediaFile($download->thumbnailMediaId, $files, $queue, $missing, $download->title) : null,
                'link' => $redirect === null ? null : [
                    'id' => (int) $redirect['id'],
                    'sourcePath' => (string) $redirect['source_path'],
                    'targetUrl' => (string) $redirect['target_url'],
                    'statusCode' => (int) $redirect['status_code'],
                ],
                'github' => $source === null ? null : [
                    'owner' => $source['ref']->owner,
                    'repo' => $source['ref']->repo,
                    'branch' => $source['branch'],
                    'titleHash' => $source['titleHash'],
                    'descriptionHash' => $source['descriptionHash'],
                    'readmeHash' => $source['readmeHash'],
                    'images' => $images,
                ],
            ];
        }

        $manifest = json_encode([
            'lumoraPressDownloadsExport' => true,
            'formatVersion' => self::FORMAT_VERSION,
            'exportedAt' => date('c'),
            'exportedFromVersion' => $this->appVersion,
            'categories' => array_map(
                static fn (array $row): array => ['id' => $row['category']->id, 'name' => $row['category']->name, 'parentId' => $row['category']->parentId],
                $this->categories->listAllForTree(),
            ),
            'files' => (object) $files,
            'downloads' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        $path = $this->newPath('zip');
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true || !$zip->addFromString(self::MANIFEST_NAME, $manifest) || !$zip->close()) {
            throw new RuntimeException('Unable to create the export file.');
        }

        return ['path' => $path, 'queue' => $queue, 'cursor' => 0, 'total' => count($queue), 'skipped' => $missing, 'downloads' => count($rows)];
    }

    /**
     * Adds the next batch of files. The export is complete once cursor reaches total.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public function exportStep(array $state): array
    {
        $queue = (array) $state['queue'];
        $cursor = (int) $state['cursor'];

        if ($cursor >= count($queue)) {
            return $state;
        }

        $zip = new ZipArchive();

        if (!is_file((string) $state['path']) || $zip->open((string) $state['path']) !== true) {
            throw new RuntimeException('The export file could not be reopened.');
        }

        $items = 0;
        $bytes = 0;

        while ($cursor < count($queue) && $items < self::BATCH_MAX_ITEMS && $bytes < self::BATCH_MAX_BYTES) {
            [$source, $entry] = $queue[$cursor];

            if (is_file((string) $source)) {
                $zip->addFile((string) $source, (string) $entry);
                $bytes += (int) filesize((string) $source);

                if (in_array(strtolower(pathinfo((string) $entry, PATHINFO_EXTENSION)), self::STORED_EXTENSIONS, true)) {
                    $zip->setCompressionName((string) $entry, ZipArchive::CM_STORE);
                }
            }

            $items++;
            $cursor++;
        }

        if (!$zip->close()) {
            throw new RuntimeException('Unable to write the export file.');
        }

        $state['cursor'] = $cursor;

        return $state;
    }

    /**
     * Checks an uploaded archive and creates its categories. Existing content is
     * never changed.
     *
     * @return array<string, mixed> state for importStep()
     */
    public function beginImport(string $zipPath): array
    {
        $manifest = $this->readManifest($zipPath);
        $categoryIds = [];
        $created = 0;

        foreach ($manifest['categories'] as $row) {
            if (!is_array($row) || !is_string($row['name'] ?? null) || trim($row['name']) === '') {
                continue;
            }

            $parent = $row['parentId'] ?? null;
            $category = $this->categories->create(
                mb_substr(trim($row['name']), 0, 191),
                is_int($parent) && isset($categoryIds[$parent]) ? $categoryIds[$parent] : null,
            );
            $created++;

            if (is_int($row['id'] ?? null)) {
                $categoryIds[$row['id']] = $category->id;
            }
        }

        return [
            'path' => $zipPath,
            'cursor' => 0,
            'total' => count($manifest['downloads']),
            'categoryIds' => $categoryIds,
            'mediaIds' => [],
            'redirectIds' => [],
            'categoriesCreated' => $created,
            'downloadsCreated' => 0,
            'skipped' => [],
        ];
    }

    /**
     * Imports the next batch of downloads. Each one is created completely or not
     * at all, and the import is complete once cursor reaches total.
     *
     * @param array<string, mixed> $state
     * @param ?callable(array<string, mixed>): void $checkpoint Called after each download, so a request
     *     cut short by the server resumes without importing any of them twice.
     * @return array<string, mixed>
     */
    public function importStep(array $state, int $userId, ?callable $checkpoint = null): array
    {
        $manifest = $this->readManifest((string) $state['path']);
        $zip = new ZipArchive();

        if ($zip->open((string) $state['path']) !== true) {
            throw new RuntimeException('The uploaded file could not be reopened.');
        }

        try {
            $items = 0;
            $bytes = 0;

            while ((int) $state['cursor'] < (int) $state['total'] && $items < self::BATCH_MAX_ITEMS && $bytes < self::BATCH_MAX_BYTES) {
                $row = $manifest['downloads'][(int) $state['cursor']] ?? null;
                $state = $this->importDownload($zip, $manifest['files'], is_array($row) ? $row : [], $state, $userId, $bytes);
                $state['cursor'] = (int) $state['cursor'] + 1;
                $items++;

                if ($checkpoint !== null) {
                    $checkpoint($state);
                }
            }
        } finally {
            $zip->close();
        }

        return $state;
    }

    /**
     * @param array<string, mixed> $files
     * @param array<string, mixed> $row
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function importDownload(ZipArchive $zip, array $files, array $row, array $state, int $userId, int &$bytes): array
    {
        $title = is_string($row['title'] ?? null) ? mb_substr(trim($row['title']), 0, 255) : '';
        $type = DownloadType::tryFrom((string) ($row['type'] ?? ''));

        if ($title === '' || $type === null) {
            $state['skipped'][] = 'An entry without a title or a recognized type.';

            return $state;
        }

        // Everything this download adds, so a failure part-way can be undone.
        $newMedia = [];
        $newRedirect = null;
        $downloadId = null;
        $before = $state;
        $notes = [];

        try {
            $folderId = $this->folderId(is_array($row['folder'] ?? null) ? $row['folder'] : []);
            $import = function (mixed $key, ?int $folder) use ($zip, $files, &$state, &$newMedia, &$bytes, &$notes, $userId, $title): ?int {
                if (!is_string($key)) {
                    return null;
                }

                if (isset($state['mediaIds'][$key]) && $this->media->find((int) $state['mediaIds'][$key]) !== null) {
                    return (int) $state['mediaIds'][$key];
                }

                try {
                    $item = $this->importFile($zip, is_array($files[$key] ?? null) ? $files[$key] : [], $userId, $folder);
                } catch (RuntimeException $exception) {
                    $notes[] = "\"{$title}\": " . $exception->getMessage();

                    return null;
                }

                $newMedia[] = (int) $item['id'];
                $bytes += (int) $item['file_size'];

                return $state['mediaIds'][$key] = (int) $item['id'];
            };

            $mediaId = null;
            $redirectId = null;
            $link = is_array($row['link'] ?? null) ? $row['link'] : null;

            if ($type === DownloadType::File) {
                $mediaId = $import($row['file'] ?? null, $folderId);

                if ($mediaId === null) {
                    throw new RuntimeException($notes === [] ? 'Its file is not in the export.' : 'Its file could not be imported.');
                }
            } else {
                $sharedLink = $link !== null ? (int) ($link['id'] ?? 0) : 0;

                if (isset($state['redirectIds'][$sharedLink]) && $this->redirects->find((int) $state['redirectIds'][$sharedLink]) !== null) {
                    $redirectId = (int) $state['redirectIds'][$sharedLink];
                } else {
                    $target = $link !== null ? trim((string) ($link['targetUrl'] ?? '')) : '';

                    if (!$this->isSafeLink($target)) {
                        throw new RuntimeException('Its link is missing or not a web address.');
                    }

                    $status = (int) ($link['statusCode'] ?? 301);
                    $redirect = $this->redirects->create(
                        $this->freeSourcePath((string) ($link['sourcePath'] ?? ''), $title),
                        $target,
                        in_array($status, [301, 302, 307, 308], true) ? $status : 301,
                        $folderId,
                    );
                    $redirectId = $newRedirect = (int) $redirect['id'];
                    $this->redirects->setHitCount($redirectId, max(0, (int) ($row['downloadCount'] ?? 0)));
                    $state['redirectIds'][$sharedLink] = $redirectId;
                }
            }

            $original = is_string($row['description'] ?? null) ? $row['description'] : '';
            $description = $original;

            foreach (is_array($row['references'] ?? null) ? $row['references'] : [] as $placeholder => $reference) {
                if (!is_array($reference)) {
                    continue;
                }

                $referenced = $import($reference['file'] ?? null, null);
                $replacement = (string) ($reference['url'] ?? '');

                if ($referenced !== null) {
                    $item = $this->media->find($referenced);
                    $route = (string) ($reference['route'] ?? '');
                    $replacement = $route === 'view' || $route === 'download'
                        ? rtrim($this->siteUrl, '/') . "/media/{$referenced}/{$route}"
                        : $this->media->url((array) $item);
                }

                $description = str_replace((string) $placeholder, $replacement, $description);
            }

            $thumbnailId = $import($row['thumbnail'] ?? null, null);
            $category = $row['categoryId'] ?? null;
            $download = $this->downloads->recordExisting(
                $title,
                $description,
                $folderId,
                $type,
                $mediaId,
                $redirectId,
                ContentFormat::tryFrom((string) ($row['descriptionFormat'] ?? '')) ?? ContentFormat::Plain,
                $thumbnailId,
                (bool) ($row['fileOwned'] ?? true),
                is_int($category) && isset($state['categoryIds'][$category]) ? (int) $state['categoryIds'][$category] : null,
            );
            $downloadId = $download->id;

            if ($mediaId !== null && in_array($mediaId, $newMedia, true)) {
                $this->mediaStats->seed($mediaId, max(0, (int) ($row['downloadCount'] ?? 0)));
            }

            $this->downloads->restoreHistory(
                $download->id,
                $this->date($row['createdAt'] ?? null) ?? new DateTimeImmutable(),
                $this->date($row['updatedAt'] ?? null) ?? new DateTimeImmutable(),
                $this->date($row['trashedAt'] ?? null),
            );

            if (is_array($row['github'] ?? null)) {
                $unedited = $this->originalDescription($original, (array) ($row['references'] ?? []));
                $this->importGitHubSource($download->id, $row['github'], $unedited, $description, $import);
            }

            $state['downloadsCreated'] = (int) $state['downloadsCreated'] + 1;
        } catch (Throwable $exception) {
            if ($downloadId !== null) {
                $this->downloads->delete($downloadId);
                $this->github->deleteForDownload($downloadId);
            }

            if ($newRedirect !== null) {
                $this->redirects->delete($newRedirect);
            }

            foreach ($newMedia as $id) {
                $this->media->delete($id);
            }

            $state = $before;
            // Only this class's own messages are safe to show; others may name server paths.
            $notes[] = "\"{$title}\" was not imported. " . ($exception instanceof RuntimeException && $exception::class === RuntimeException::class ? $exception->getMessage() : 'It could not be saved.');
        }

        array_push($state['skipped'], ...$notes);

        return $state;
    }

    /**
     * @param array<string, mixed> $source
     * @param callable(mixed, ?int): ?int $import
     */
    private function importGitHubSource(int $downloadId, array $source, string $unedited, string $imported, callable $import): void
    {
        $ref = GitHubRepositoryRef::fromParts((string) ($source['owner'] ?? ''), (string) ($source['repo'] ?? ''));

        if ($ref === null) {
            return;
        }

        $descriptionHash = (string) ($source['descriptionHash'] ?? '');

        // New image addresses change the text; keep an unedited description reading as unedited.
        if (hash('sha256', ReadmeTransformer::withoutGallery($unedited)) === $descriptionHash) {
            $descriptionHash = hash('sha256', ReadmeTransformer::withoutGallery($imported));
        }

        $this->github->record(
            $downloadId,
            $ref,
            (string) ($source['branch'] ?? ''),
            (string) ($source['titleHash'] ?? ''),
            $descriptionHash,
            (string) ($source['readmeHash'] ?? ''),
        );

        foreach (is_array($source['images'] ?? null) ? $source['images'] : [] as $image) {
            $mediaId = is_array($image) ? $import($image['media'] ?? null, null) : null;

            if ($mediaId !== null) {
                $this->github->saveImage($downloadId, (string) $image['path'], (string) $image['sha'], $mediaId);
            }
        }
    }

    /**
     * @param array<string, mixed> $references
     */
    private function originalDescription(string $exported, array $references): string
    {
        foreach ($references as $placeholder => $reference) {
            $exported = str_replace((string) $placeholder, (string) ($reference['url'] ?? ''), $exported);
        }

        return $exported;
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed> the new media row
     */
    private function importFile(ZipArchive $zip, array $file, int $userId, ?int $folderId): array
    {
        $entry = (string) ($file['entry'] ?? '');
        $name = basename(str_replace('\\', '/', (string) ($file['name'] ?? '')));

        if (preg_match('#^files/[a-z0-9]+(\.[a-z0-9]+)?$#', $entry) !== 1 || $name === '') {
            throw new RuntimeException('A file in the export has an invalid name.');
        }

        $stat = $zip->statName($entry);

        if ($stat === false) {
            throw new RuntimeException("The file {$name} is not in the export.");
        }

        if ($stat['size'] > self::MAX_FILE_BYTES) {
            throw new RuntimeException("The file {$name} is larger than the upload limit.");
        }

        $source = $zip->getStream($entry);
        $temporary = $this->newPath('tmp');
        $target = $source === false ? false : fopen($temporary, 'wb');

        if ($source === false || $target === false) {
            throw new RuntimeException("The file {$name} could not be unpacked.");
        }

        // Capped, since the size recorded in an archive can't be trusted.
        $copied = stream_copy_to_stream($source, $target, self::MAX_FILE_BYTES + 1);
        fclose($source);
        fclose($target);

        try {
            if ($copied === false || $copied > self::MAX_FILE_BYTES) {
                throw new RuntimeException("The file {$name} is larger than the upload limit.");
            }

            try {
                $item = $this->media->addLocalFile($temporary, $name, $userId, $folderId);
            } catch (RuntimeException $exception) {
                throw new RuntimeException("The file {$name} was rejected. " . $exception->getMessage());
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        $this->media->updateMetadata(
            (int) $item['id'],
            $this->text($file['alt'] ?? null),
            $this->text($file['caption'] ?? null),
            $this->text($file['description'] ?? null),
            null,
        );
        $this->thumbnails?->generate($item);

        return $item;
    }

    /**
     * @return array{categories: array<int, mixed>, files: array<string, mixed>, downloads: array<int, mixed>}
     */
    private function readManifest(string $zipPath): array
    {
        $invalid = 'That file is not a valid Downloads export.';
        $zip = new ZipArchive();

        if (!is_file($zipPath) || $zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException($invalid);
        }

        $stat = $zip->statName(self::MANIFEST_NAME);
        $json = $stat !== false && $stat['size'] <= self::MAX_MANIFEST_BYTES ? $zip->getFromName(self::MANIFEST_NAME) : false;
        $zip->close();
        $manifest = is_string($json) ? json_decode($json, true) : null;

        if (
            !is_array($manifest)
            || ($manifest['lumoraPressDownloadsExport'] ?? false) !== true
            || !is_array($manifest['categories'] ?? null)
            || !is_array($manifest['files'] ?? null)
            || !is_array($manifest['downloads'] ?? null)
        ) {
            throw new RuntimeException($invalid);
        }

        if (($manifest['formatVersion'] ?? null) !== self::FORMAT_VERSION) {
            throw new RuntimeException('That export was made by a newer version of Downloads. Update this site first.');
        }

        return [
            'categories' => array_values($manifest['categories']),
            'files' => $manifest['files'],
            'downloads' => array_values($manifest['downloads']),
        ];
    }

    /**
     * @param array<string, array<string, string>> $files
     * @param array<int, array{0: string, 1: string}> $queue
     * @param array<int, string> $missing
     */
    private function addMediaFile(int $mediaId, array &$files, array &$queue, array &$missing, string $title): ?string
    {
        $key = 'm' . $mediaId;

        if (isset($files[$key])) {
            return $key;
        }

        $item = $this->media->find($mediaId);

        if ($item === null || !is_file($this->media->absolutePath($item))) {
            $missing[] = "\"{$title}\": " . ($item === null ? 'a file' : (string) $item['file_name']) . ' is missing from this site, so it was left out.';

            return null;
        }

        $entry = $this->entryName($key, (string) $item['file_path']);
        $files[$key] = [
            'entry' => $entry,
            'name' => (string) $item['file_name'],
            'alt' => (string) ($item['alt_text'] ?? ''),
            'caption' => (string) ($item['caption'] ?? ''),
            'description' => (string) ($item['description'] ?? ''),
        ];
        $queue[] = [$this->media->absolutePath($item), $entry];

        return $key;
    }

    /**
     * Swaps the addresses of this site's own files in a description for
     * placeholders, and adds those files to the export.
     *
     * @param array<string, array<string, string>> $files
     * @param array<int, array{0: string, 1: string}> $queue
     * @param array<int, string> $missing
     * @return array<string, array{file: string, url: string, route: string}> keyed by placeholder
     */
    private function extractReferences(string &$description, array &$files, array &$queue, array &$missing): array
    {
        $hosts = '(?:' . preg_quote(rtrim($this->siteUrl, '/'), '#') . '|(?<![A-Za-z0-9._~/-])' . preg_quote(rtrim($this->basePath, '/'), '#') . ')';
        $pattern = '#' . $hosts . '/(?:content/uploads/([^\s"\'()<>?\#\]]+)|media/(\d+)/(view|download))#';
        $references = [];

        $description = (string) preg_replace_callback($pattern, function (array $match) use (&$references, &$files, &$queue, &$missing): string {
            $url = $match[0];
            $route = $match[3] ?? '';

            if ($route !== '') {
                $key = $this->addMediaFile((int) $match[2], $files, $queue, $missing, 'A description');
            } else {
                $key = $this->addUploadsFile(rawurldecode($match[1]), $files, $queue, $missing);
            }

            if ($key === null) {
                return $url;
            }

            $placeholder = 'lp-file:' . substr(hash('sha256', $url), 0, 24) . ';';
            $references[$placeholder] = ['file' => $key, 'url' => $url, 'route' => $route];

            return $placeholder;
        }, $description);

        return $references;
    }

    /**
     * A resized copy has no Media record of its own, so it travels as a plain file.
     *
     * @param array<string, array<string, string>> $files
     * @param array<int, array{0: string, 1: string}> $queue
     * @param array<int, string> $missing
     */
    private function addUploadsFile(string $relativePath, array &$files, array &$queue, array &$missing): ?string
    {
        $item = $this->media->findByFilePath($relativePath);

        if ($item !== null) {
            return $this->addMediaFile((int) $item['id'], $files, $queue, $missing, 'A description');
        }

        $root = realpath($this->uploadsPath);
        $path = realpath(rtrim($this->uploadsPath, '/') . '/' . $relativePath);

        if ($root === false || $path === false || !str_starts_with($path, $root . '/') || !is_file($path)) {
            $missing[] = "A description links to {$relativePath}, which is missing from this site, so it was left out.";

            return null;
        }

        $key = 'f' . substr(hash('sha256', $relativePath), 0, 24);

        if (!isset($files[$key])) {
            $entry = $this->entryName($key, $path);
            $files[$key] = ['entry' => $entry, 'name' => basename($path), 'alt' => '', 'caption' => '', 'description' => ''];
            $queue[] = [$path, $entry];
        }

        return $key;
    }

    private function entryName(string $key, string $path): string
    {
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($path, PATHINFO_EXTENSION))) ?? '';

        return 'files/' . $key . ($extension !== '' ? '.' . $extension : '');
    }

    /**
     * @return array<int, array<int, string>> folder id => names from the top level down
     */
    private function folderPaths(): array
    {
        $byId = [];

        foreach ($this->folders->listAll() as $folder) {
            $byId[$folder->id] = $folder;
        }

        $paths = [];

        foreach ($byId as $id => $folder) {
            $names = [];
            $seen = [];

            while ($folder !== null && !isset($seen[$folder->id])) {
                $seen[$folder->id] = true;
                array_unshift($names, $folder->name);
                $folder = $folder->parentId !== null ? ($byId[$folder->parentId] ?? null) : null;
            }

            $paths[$id] = $names;
        }

        return $paths;
    }

    /**
     * Reuses a folder with the same name in the same place, creating what is missing.
     *
     * @param array<int, mixed> $names
     */
    private function folderId(array $names): ?int
    {
        $parentId = null;

        foreach (array_slice($names, 0, 20) as $name) {
            if (!is_string($name) || trim($name) === '') {
                break;
            }

            $name = mb_substr(trim($name), 0, 191);
            $match = null;

            foreach ($this->folders->listAll() as $folder) {
                if ($folder->parentId === $parentId && strcasecmp($folder->name, $name) === 0) {
                    $match = $folder;

                    break;
                }
            }

            $parentId = ($match ?? $this->folders->create($name, $parentId))->id;
        }

        return $parentId;
    }

    private function isSafeLink(string $url): bool
    {
        if ($url === '') {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        return $scheme === null ? str_starts_with($url, '/') : in_array(strtolower((string) $scheme), ['http', 'https', 'ftp'], true);
    }

    private function freeSourcePath(string $wanted, string $title): string
    {
        $wanted = trim($wanted, '/');

        if (preg_match('#^downloads/[a-z0-9-]+$#', $wanted) !== 1) {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)) ?? '', '-');
            $wanted = 'downloads/' . ($slug !== '' ? $slug : 'download');
        }

        $path = $wanted;

        for ($suffix = 2; $this->redirects->findBySourcePath($path) !== null; $suffix++) {
            $path = $wanted . '-' . $suffix;
        }

        return $path;
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);

        return $date === false ? null : $date;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function newPath(string $extension): string
    {
        if (!is_dir($this->workingDirectory) && !mkdir($this->workingDirectory, 0755, true) && !is_dir($this->workingDirectory)) {
            throw new RuntimeException('Unable to create the working directory.');
        }

        return rtrim($this->workingDirectory, '/') . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
    }
}
