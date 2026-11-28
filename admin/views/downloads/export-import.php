<?php

/**
 * The admin Downloads > Export / Import screen: moves downloads, their categories and their files between sites.
 *
 * @package LumoraPress
 * @subpackage Admin
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

use LumoraPress\Core\Security\Csrf;
use LumoraPress\Plugins\Downloads\DownloadCategoryService;
use LumoraPress\Plugins\Downloads\DownloadService;
use LumoraPress\Plugins\Downloads\DownloadsPortabilityService;
use LumoraPress\Plugins\Downloads\GitHubSourceStore;

/** @var \LumoraPress\Core\Kernel $kernel */
/** @var \LumoraPress\Models\User $currentUser */
if (!isset($kernel)) {
    http_response_code(403);
    exit('Direct access is not permitted.');
}

$tablePrefix = (string) $kernel->config->get('table_prefix', 'lp_');
$transferDirectory = LUMORA_ROOT . '/storage/downloads-transfer';
$downloadCategories = new DownloadCategoryService($kernel->database, $tablePrefix);
$portability = new DownloadsPortabilityService(
    $downloadCategories,
    new DownloadService($kernel->database, $tablePrefix, $kernel->media, $kernel->redirects, $downloadCategories, $kernel->thumbnails, $kernel->mediaStats),
    $kernel->media,
    $kernel->redirects,
    $kernel->folders,
    $kernel->mediaStats,
    new GitHubSourceStore($kernel->database, $tablePrefix),
    LUMORA_ROOT . '/content/uploads',
    home_url(),
    \LumoraPress\Core\Http\BasePath::get(),
    $transferDirectory,
    (string) (require LUMORA_ROOT . '/version.php')['version'],
    $kernel->thumbnails,
);
$screenUrl = admin_url('downloads/export-import');
// For exports too large to upload: files placed here over FTP are offered for import.
$incomingDirectory = $transferDirectory . '/incoming';
$incomingFiles = array_map('basename', glob($incomingDirectory . '/*.zip') ?: []);

// Abandoned jobs and undownloaded exports are removed after an hour.
foreach (glob($transferDirectory . '/*') ?: [] as $staleFile) {
    if (is_file($staleFile) && filemtime($staleFile) < time() - 3600) {
        unlink($staleFile);
    }
}

// The file is never addressable by URL: only the session that made it can download it, once.
$pendingExport = is_array($_SESSION['lp_downloads_export'] ?? null) ? $_SESSION['lp_downloads_export'] : null;

if (is_string($_GET['download'] ?? null) && $pendingExport !== null && hash_equals((string) $pendingExport['token'], $_GET['download'])) {
    unset($_SESSION['lp_downloads_export']);

    if (is_file((string) $pendingExport['path'])) {
        set_time_limit(0);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="lumorapress-downloads-' . date('Y-m-d') . '.zip"');
        header('Content-Length: ' . (string) filesize((string) $pendingExport['path']));
        header('X-Content-Type-Options: nosniff');
        readfile((string) $pendingExport['path']);
        unlink((string) $pendingExport['path']);
        exit;
    }

    $pendingExport = null;
}

$isAjaxRequest = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
$form = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && is_string($_POST['form'] ?? null) ? $_POST['form'] : '';
$transferError = null;

$respondJson = static function (array $payload): never {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json');
    echo json_encode($payload);
    exit;
};

if ($form !== '') {
    $kind = str_starts_with($form, 'export') ? 'export' : 'import';
    $isContinue = str_ends_with($form, '_continue');
    $tokenName = 'downloads_' . $kind . ($isContinue ? '_continue' : '');
    $jobKey = 'lp_downloads_' . $kind . '_job';

    try {
        if (!Csrf::verify($tokenName, is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
            throw new RuntimeException('Your session expired or the request could not be verified. Reload the page and try again.');
        }

        set_time_limit(0);
        $jobFile = is_string($_SESSION[$jobKey] ?? null) ? $_SESSION[$jobKey] : '';

        if ($isContinue) {
            $state = $jobFile !== '' && is_file($jobFile) ? json_decode((string) file_get_contents($jobFile), true) : null;

            if (!is_array($state)) {
                throw new RuntimeException('The ' . $kind . ' was interrupted. Start it again.');
            }
        } elseif ($kind === 'export') {
            $state = $portability->beginExport();
        } elseif (is_string($_POST['server_file'] ?? null) && $_POST['server_file'] !== '') {
            // Matched against the folder listing, so the value can't name any other file.
            if (!in_array($_POST['server_file'], $incomingFiles, true)) {
                throw new RuntimeException('That file is no longer on the server.');
            }

            $state = $portability->beginImport($incomingDirectory . '/' . $_POST['server_file']);
        } else {
            $upload = $_FILES['import_file'] ?? null;

            if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Please choose a Downloads export to upload. A file larger than this server\'s upload limit is refused.');
            }

            if (!is_dir($transferDirectory) && !mkdir($transferDirectory, 0755, true) && !is_dir($transferDirectory)) {
                throw new RuntimeException('Unable to store the uploaded file.');
            }

            $stored = $transferDirectory . '/' . bin2hex(random_bytes(16)) . '.zip';

            if (!move_uploaded_file((string) $upload['tmp_name'], $stored)) {
                throw new RuntimeException('Unable to store the uploaded file.');
            }

            $state = $portability->beginImport($stored);
        }

        if (!$isContinue) {
            $jobFile = $transferDirectory . '/' . bin2hex(random_bytes(16)) . '.job.json';
            $_SESSION[$jobKey] = $jobFile;
        }

        $save = static function (array $current) use ($jobFile): void {
            file_put_contents($jobFile, json_encode($current, JSON_THROW_ON_ERROR), LOCK_EX);
        };
        $save($state);

        // Without JavaScript the whole job runs in this one request.
        do {
            if ($isContinue || !$isAjaxRequest) {
                $state = $kind === 'export' ? $portability->exportStep($state) : $portability->importStep($state, $currentUser->id, $save);
                $save($state);
            }

            $finished = (int) $state['cursor'] >= (int) $state['total'];
        } while (!$isAjaxRequest && !$finished);

        if ($finished) {
            unlink($jobFile);
            unset($_SESSION[$jobKey]);

            if ($kind === 'export') {
                $_SESSION['lp_downloads_export'] = [
                    'token' => bin2hex(random_bytes(16)),
                    'path' => $state['path'],
                    'size' => (int) filesize((string) $state['path']),
                    'downloads' => $state['downloads'],
                    'skipped' => $state['skipped'],
                ];
            } else {
                // A file the administrator placed on the server is theirs to remove.
                if (dirname((string) $state['path']) === $transferDirectory) {
                    unlink((string) $state['path']);
                }

                $_SESSION['lp_downloads_import_result'] = [
                    'downloads' => $state['downloadsCreated'],
                    'categories' => $state['categoriesCreated'],
                    'skipped' => $state['skipped'],
                ];
            }

            $doneUrl = $screenUrl . ($kind === 'export' ? '?generated=1' : '?imported=1');

            if ($isAjaxRequest) {
                $respondJson(['done' => true, 'redirect' => $doneUrl]);
            }

            header('Location: ' . $doneUrl);
            exit;
        }

        $respondJson([
            'done' => false,
            'message' => ($kind === 'export' ? 'Adding files: ' : 'Importing downloads: ') . (int) $state['cursor'] . ' of ' . (int) $state['total'],
            'percent' => (int) round((int) $state['cursor'] / max(1, (int) $state['total']) * 100),
            'continue_form' => $kind . '_continue',
            'csrf_token' => Csrf::token('downloads_' . $kind . '_continue'),
        ]);
    } catch (\RuntimeException | \JsonException $exception) {
        $transferError = $exception instanceof \JsonException ? 'The ' . $kind . ' could not be completed.' : $exception->getMessage();

        if ($isAjaxRequest) {
            // The form's single-use token was just spent, so a fresh one goes back with the error.
            $respondJson(['error' => $transferError, 'form_csrf_token' => Csrf::token('downloads_' . $kind)]);
        }
    }
}

$showExport = isset($_GET['generated']) && $pendingExport !== null;
$importResult = null;

if (isset($_GET['imported']) && is_array($_SESSION['lp_downloads_import_result'] ?? null)) {
    $importResult = $_SESSION['lp_downloads_import_result'];
    unset($_SESSION['lp_downloads_import_result']);
}

$progressBlock = static function (): void {
    ?>
    <div class="lp-export-progress" data-lp-step-progress hidden>
        <p data-lp-step-status role="status"></p>
        <div class="lp-thumbnails__progress" role="progressbar" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100" data-lp-step-bar-wrap>
            <div class="lp-thumbnails__progress-bar" data-lp-step-bar></div>
        </div>
    </div>
    <div class="lp-alert lp-alert--error" data-lp-step-error role="alert" hidden></div>
    <?php
};
?>
<h1 class="lp-admin__title">Downloads &mdash; Export / Import</h1>

<?php if ($transferError !== null): ?>
    <div class="lp-alert lp-alert--error"><?= esc_html($transferError) ?></div>
<?php endif; ?>

<?php if ($importResult !== null): ?>
    <div class="lp-alert lp-alert--success">
        Imported <?= (int) $importResult['downloads'] ?> download<?= (int) $importResult['downloads'] === 1 ? '' : 's' ?>
        and <?= (int) $importResult['categories'] ?> categor<?= (int) $importResult['categories'] === 1 ? 'y' : 'ies' ?>.
    </div>
<?php endif; ?>

<?php $transferNotes = $importResult['skipped'] ?? ($showExport ? $pendingExport['skipped'] : []); ?>
<?php if ($transferNotes !== []): ?>
    <div class="lp-alert lp-alert--warning">
        <strong>Some things were left out:</strong>
        <ul>
            <?php foreach ($transferNotes as $note): ?>
                <li><?= esc_html((string) $note) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($showExport): ?>
    <section class="lp-admin__panel">
        <h2>Export Ready</h2>
        <p>
            <?= (int) $pendingExport['downloads'] ?> download<?= (int) $pendingExport['downloads'] === 1 ? '' : 's' ?>,
            <?= esc_html(number_format((int) $pendingExport['size'] / 1048576, 1)) ?> MB. The file can be downloaded once, and is deleted from this server right after (or after an hour if it's never downloaded).
        </p>
        <a class="lp-button lp-button--primary" href="<?= esc_url($screenUrl . '?download=' . rawurlencode((string) $pendingExport['token'])) ?>">Download Export File</a>
    </section>
<?php endif; ?>

<section class="lp-admin__panel" id="downloads-export">
    <h2>Export</h2>
    <p class="lp-field__hint">
        Creates one ZIP file holding every download (including those in the Trash), the download categories, uploaded files, thumbnails, images used in descriptions, external links, download counts, and links to GitHub repositories. Your GitHub token and other settings are not included.
    </p>
    <form method="post" action="<?= esc_url($screenUrl) ?>" data-lp-step-form="downloads-export">
        <?= Csrf::field('downloads_export') ?>
        <input type="hidden" name="form" value="export">
        <button type="submit" class="lp-button lp-button--primary">Create Export File</button>
    </form>
    <?php $progressBlock(); ?>
</section>

<section class="lp-admin__panel" id="downloads-import">
    <h2>Import</h2>
    <p class="lp-field__hint">
        Upload a Downloads export from this or another Lumora Press site. Everything in it is added as new and nothing already here is changed or removed, so importing the same file twice creates duplicates. This server accepts uploads up to <?= esc_html((string) ini_get('upload_max_filesize')) ?> (form limit <?= esc_html((string) ini_get('post_max_size')) ?>).
    </p>
    <form method="post" action="<?= esc_url($screenUrl) ?>" enctype="multipart/form-data" data-lp-step-form="downloads-import">
        <?= Csrf::field('downloads_import') ?>
        <input type="hidden" name="form" value="import">
        <p class="lp-field">
            <label for="downloads-import-file">Downloads export file</label>
            <input type="file" id="downloads-import-file" name="import_file" accept=".zip,application/zip" required>
        </p>
        <button type="submit" class="lp-button lp-button--primary">Upload and Import</button>
    </form>
    <?php $progressBlock(); ?>
</section>

<section class="lp-admin__panel" id="downloads-import-server">
    <h2>Import a File From the Server</h2>
    <p class="lp-field__hint">
        For an export too large to upload: copy the ZIP into <code>storage/downloads-transfer/incoming/</code> with FTP, SSH, or your hosting file manager, then reload this page. Delete it from there once the import has finished.
    </p>
    <?php if ($incomingFiles === []): ?>
        <p class="lp-admin__widget-placeholder">No export files are in that folder.</p>
    <?php else: ?>
        <form method="post" action="<?= esc_url($screenUrl) ?>" data-lp-step-form="downloads-import-server">
            <?= Csrf::field('downloads_import') ?>
            <input type="hidden" name="form" value="import">
            <p class="lp-field">
                <label for="downloads-server-file">Export file</label>
                <select id="downloads-server-file" name="server_file" required>
                    <?php foreach ($incomingFiles as $incomingFile): ?>
                        <option value="<?= esc_attr($incomingFile) ?>"><?= esc_html($incomingFile) ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <button type="submit" class="lp-button lp-button--primary">Import</button>
        </form>
        <?php $progressBlock(); ?>
    <?php endif; ?>
</section>
