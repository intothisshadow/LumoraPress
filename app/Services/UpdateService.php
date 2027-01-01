<?php

/**
 * Orchestrates the manual ZIP update pipeline: validate, stage, back up, and apply an uploaded update.
 *
 * @package LumoraPress
 * @subpackage Services
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

namespace LumoraPress\Services;

use LumoraPress\Core\Database\Database;
use LumoraPress\Core\Database\Migrator;
use LumoraPress\Core\Errors\QuietCall;
use LumoraPress\Core\Hooks\HookManager;
use LumoraPress\Core\InstallerCleanup;
use LumoraPress\Core\Plugin\PluginRegistry;
use LumoraPress\Core\PressConfig;
use LumoraPress\Core\RequirementsCheck;
use LumoraPress\Core\Theme\ThemeRegistry;
use LumoraPress\Models\UpdateStatus;
use RuntimeException;
use Throwable;

/**
 * Orchestrates the manual ZIP update pipeline: validate + stage an upload,
 * show the administrator a summary, and — once confirmed — back up, apply,
 * migrate, verify, and log the result, rolling back files and the database
 * automatically if anything after the backup fails.
 */
final class UpdateService
{
    private const PENDING_FILE = 'pending.json';

    private const PENDING_TTL_SECONDS = 1800;

    private const LOCK_STALE_SECONDS = 600;

    private const MIN_MYSQL_VERSION = '5.6.4';

    private const MIN_MARIADB_VERSION = '10.0.5';

    /** @var array<int, string> */
    private const REQUIRED_CONFIG_KEYS = [
        'db_host', 'db_name', 'db_user', 'db_password', 'db_charset', 'table_prefix', 'secret_key',
    ];

    private const MIN_BACKUP_FREE_BYTES = 50 * 1024 * 1024;

    /**
     * An admin is considered still active if their last authenticated
     * request was within this window.
     */
    private const ACTIVE_USER_WINDOW_SECONDS = 300;

    /**
     * A wall of dozens of modified filenames would bury the actionable
     * part of the warning, so the list is capped and the rest summarized.
     */
    private const MAX_MODIFIED_FILES_SHOWN = 10;

    private const PLUGINS_PATH_PREFIX = 'content/plugins/';

    private const THEMES_PATH_PREFIX = 'content/themes/';

    /** What include/bootstrap.php renders when no usable theme is set, so it is always restored. */
    private const FALLBACK_THEME = 'lumora-classic';

    /**
     * An unfinished update whose progress record changed this recently may
     * still be running in another browser tab, so it can't be discarded yet.
     */
    private const UNFINISHED_INSTALL_GRACE_SECONDS = 60;

    private const UNFINISHED_INSTALL_MESSAGE = 'An earlier update did not finish. Resume or discard it on the Maintenance > Updates screen before starting a new one.';

    /** Stages that run after the new files may already be on disk. */
    private const FILES_APPLIED_STAGES = ['apply_files', 'migrate', 'clear_cache', 'cleanup'];

    /**
     * Removed bundled plugins and themes the last applyFilesStage() left alone.
     *
     * @var array<int, string>
     */
    private array $skippedBundledPaths = [];

    /**
     * @param array<int, string> $corePaths Paths (relative to $installRoot) the
     *     updater overlays from the staged package onto the installation.
     * @param ?string $configFilePath config/config.php's absolute path —
     *     nullable so test call sites keep compiling; "Configuration
     *     compatibility" is skipped when null. bootstrap.php always passes one.
     * @param ?PressConfig $config Nullable for the same reason — when
     *     absent, "Maintenance mode during update" is skipped.
     * @param ?UserService $users Nullable for the same reason — when
     *     absent, "Warn about active users" always reports no problems.
     * @param ?UpdateProgress $progress Nullable for the same reason —
     *     when absent, every `$this->progress?->` call below is a no-op.
     *     Unlike the other nullable dependencies, callers never `reset()`
     *     through this property — that responsibility belongs to the view.
     */
    public function __construct(
        private readonly Database $database,
        private readonly string $tablePrefix,
        private readonly HookManager $hooks,
        private readonly UpdatePackageValidator $validator,
        private readonly UpdateBackupService $backups,
        private readonly string $installRoot,
        private readonly string $migrationsPath,
        private readonly string $versionFilePath,
        private readonly string $stagingRoot,
        private readonly string $lockFilePath,
        private readonly array $corePaths,
        private readonly UpdateManifest $manifest,
        private readonly ?string $configFilePath = null,
        private readonly ?PressConfig $config = null,
        private readonly ?UserService $users = null,
        private readonly ?UpdateChecksumManifest $checksums = null,
        private readonly ?UpdateProgress $progress = null,
        private readonly ?PluginVersionManifest $pluginVersions = null,
        private readonly ?PluginVersionManifest $themeVersions = null,
    ) {
    }

    /**
     * Bundled plugins are exactly the `content/plugins/{slug}` entries in
     * core-paths.php — the only plugins a release asset can ever update.
     *
     * @return array<int, string>
     */
    public function bundledPluginSlugs(): array
    {
        return $this->bundledSlugs(self::PLUGINS_PATH_PREFIX);
    }

    /**
     * @return array<int, string>
     */
    private function bundledSlugs(string $pathPrefix): array
    {
        $slugs = [];

        foreach ($this->corePaths as $corePath) {
            if (!str_starts_with($corePath, $pathPrefix)) {
                continue;
            }

            $slug = substr($corePath, strlen($pathPrefix));

            if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug) === 1) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    public function isBundledPlugin(string $slug): bool
    {
        return in_array($slug, $this->bundledPluginSlugs(), true);
    }

    /**
     * Bundled plugin and theme directories the running version ships that are no longer on disk,
     * meaning someone removed them on purpose. A path only the new package declares is new in
     * that release and is never listed here. The fallback theme and the active theme are left
     * out so an update can never leave the site without a theme to render.
     *
     * @return array<int, string> paths relative to the install root
     */
    public function removedBundledPaths(): array
    {
        $activeTheme = (string) ($this->config?->option('active_theme', self::FALLBACK_THEME) ?? self::FALLBACK_THEME);
        $removed = [];

        foreach ($this->corePaths as $corePath) {
            $isPlugin = str_starts_with($corePath, self::PLUGINS_PATH_PREFIX);
            $isTheme = str_starts_with($corePath, self::THEMES_PATH_PREFIX);

            if (!$isPlugin && !$isTheme) {
                continue;
            }

            $slug = substr($corePath, strlen($isPlugin ? self::PLUGINS_PATH_PREFIX : self::THEMES_PATH_PREFIX));

            if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug) !== 1) {
                continue;
            }

            if ($isTheme && in_array($slug, [self::FALLBACK_THEME, $activeTheme], true)) {
                continue;
            }

            if (!file_exists(rtrim($this->installRoot, '/') . '/' . $corePath)) {
                $removed[] = $corePath;
            }
        }

        return $removed;
    }

    /**
     * The same list as slugs, for the Plugins and Themes screens' Restore buttons.
     *
     * @return array{plugins: array<int, string>, themes: array<int, string>}
     */
    public function removedBundledComponents(): array
    {
        $components = ['plugins' => [], 'themes' => []];

        foreach ($this->removedBundledPaths() as $path) {
            if (str_starts_with($path, self::PLUGINS_PATH_PREFIX)) {
                $components['plugins'][] = substr($path, strlen(self::PLUGINS_PATH_PREFIX));
            } else {
                $components['themes'][] = substr($path, strlen(self::THEMES_PATH_PREFIX));
            }
        }

        return $components;
    }

    /**
     * Installed versions of every bundled plugin present on disk, synced
     * against each plugin's own header (which stays authoritative).
     *
     * @return array<string, string>
     */
    public function installedPluginVersions(): array
    {
        $headerVersions = [];

        foreach ($this->bundledPluginSlugs() as $slug) {
            $mainFile = $this->componentMainFile('plugin', $slug);

            if (is_file($mainFile)) {
                $headerVersions[$slug] = PluginRegistry::parseHeader($mainFile)['version'];
            }
        }

        if ($this->pluginVersions === null) {
            return array_filter($headerVersions, static fn (string $version): bool => $version !== '');
        }

        $recorded = $this->pluginVersions->sync($headerVersions);

        // Only plugins still installed — a deleted plugin's stale entry is harmless on disk but must not show as updatable.
        return array_intersect_key($recorded, $headerVersions);
    }

    /**
     * Bundled themes are exactly the `content/themes/{slug}` entries in
     * core-paths.php — the same rule bundledPluginSlugs() applies.
     *
     * @return array<int, string>
     */
    public function bundledThemeSlugs(): array
    {
        return $this->bundledSlugs(self::THEMES_PATH_PREFIX);
    }

    public function isBundledTheme(string $slug): bool
    {
        return in_array($slug, $this->bundledThemeSlugs(), true);
    }

    /**
     * Installed versions of every bundled theme present on disk, synced
     * against each theme's own style.css header (which stays authoritative).
     *
     * @return array<string, string>
     */
    public function installedThemeVersions(): array
    {
        $headerVersions = [];

        foreach ($this->bundledThemeSlugs() as $slug) {
            $styleFile = $this->componentMainFile('theme', $slug);

            if (is_file($styleFile)) {
                $headerVersions[$slug] = ThemeRegistry::parseHeader($styleFile)['version'];
            }
        }

        if ($this->themeVersions === null) {
            return array_filter($headerVersions, static fn (string $version): bool => $version !== '');
        }

        return array_intersect_key($this->themeVersions->sync($headerVersions), $headerVersions);
    }

    /**
     * Blocking problems with installing a plugin (or, via $component, theme) package whose header
     * declares these requirements. Pure logic, split out so it's
     * unit-testable; an unrecognisable version string fails open, the
     * same as isDatabaseVersionSupported().
     *
     * @return array<int, string>
     */
    public static function pluginRequirementProblems(string $requiresAtLeast, string $requiresPhp, string $coreVersion, string $phpVersion = PHP_VERSION, string $component = 'plugin'): array
    {
        $problems = [];
        $requiresAtLeast = trim($requiresAtLeast);
        $requiresPhp = trim($requiresPhp);

        if (preg_match('/^\d+(\.\d+)*$/', $requiresAtLeast) === 1 && version_compare($coreVersion, $requiresAtLeast, '<')) {
            $problems[] = sprintf(
                'This version of the %s requires Lumora Press %s or higher; this site is running %s. Update Lumora Press itself first.',
                $component,
                $requiresAtLeast,
                $coreVersion,
            );
        }

        if (preg_match('/^\d+(\.\d+)*$/', $requiresPhp) === 1 && version_compare($phpVersion, $requiresPhp, '<')) {
            $problems[] = sprintf(
                'This version of the %s requires PHP %s or higher; the server is running PHP %s.',
                $component,
                $requiresPhp,
                $phpVersion,
            );
        }

        return $problems;
    }

    /**
     * The plugin-scoped counterpart to checkUpload(): validates and stages
     * a single bundled plugin's package, then hands off to the same
     * beginInstall()/continueInstall() pipeline core updates use.
     *
     * @return array{
     *     blocking: array<int, string>,
     *     warnings: array<int, string>,
     *     slug: string,
     *     name: string,
     *     from_version: string,
     *     to_version: string,
     *     token: string,
     * }
     */
    public function checkPluginPackage(string $slug, string $zipPath, ?int $currentUserId = null): array
    {
        if (!$this->isBundledPlugin($slug)) {
            throw new RuntimeException('Only plugins bundled with Lumora Press can be updated this way.');
        }

        $fromVersion = $this->installedPluginVersions()[$slug] ?? '0.0.0';

        $this->progress?->stage('validate');

        $result = $this->validator->validateAndStagePlugin($zipPath, $slug, $fromVersion);

        $this->progress?->stage('compatibility');

        array_push($result['blocking'], ...$this->unfinishedInstallProblems());
        array_push($result['blocking'], ...self::pluginRequirementProblems($result['requires_at_least'], $result['requires_php'], $this->installedVersion()));
        array_push($result['blocking'], ...$this->backupLocationProblems());

        array_push($result['warnings'], ...$this->activeUserProblems($currentUserId));
        array_push($result['warnings'], ...$this->modifiedCoreFileProblems(self::PLUGINS_PATH_PREFIX . $slug . '/'));

        $this->progress?->complete(
            $result['blocking'] === [],
            $result['blocking'] === [] ? 'Ready to install.' : 'Please resolve the issues below and try again.',
        );

        if ($result['blocking'] === []) {
            file_put_contents(rtrim($result['staging_path'], '/') . '/' . self::PENDING_FILE, json_encode([
                'scope' => 'plugin',
                'plugin_slug' => $slug,
                'plugin_name' => $result['name'],
                'from_version' => $result['from_version'],
                'to_version' => $result['to_version'],
                'root_prefix' => $result['root_prefix'],
                'source' => 'plugin',
                'created_at' => time(),
            ], JSON_THROW_ON_ERROR));
        } else {
            $this->removeDirectory($result['staging_path']);
        }

        return [
            'blocking' => $result['blocking'],
            'warnings' => $result['warnings'],
            'slug' => $slug,
            'name' => $result['name'],
            'from_version' => $result['from_version'],
            'to_version' => $result['to_version'],
            'token' => $result['token'],
        ];
    }

    /**
     * The theme-scoped counterpart to checkPluginPackage(): validates and
     * stages a single bundled theme's package for the same staged pipeline.
     *
     * @return array{
     *     blocking: array<int, string>,
     *     warnings: array<int, string>,
     *     slug: string,
     *     name: string,
     *     from_version: string,
     *     to_version: string,
     *     token: string,
     * }
     */
    public function checkThemePackage(string $slug, string $zipPath, ?int $currentUserId = null): array
    {
        if (!$this->isBundledTheme($slug)) {
            throw new RuntimeException('Only themes bundled with Lumora Press can be updated this way.');
        }

        $fromVersion = $this->installedThemeVersions()[$slug] ?? '0.0.0';

        $this->progress?->stage('validate');

        $result = $this->validator->validateAndStageTheme($zipPath, $slug, $fromVersion);

        $this->progress?->stage('compatibility');

        array_push($result['blocking'], ...$this->unfinishedInstallProblems());
        array_push($result['blocking'], ...self::pluginRequirementProblems($result['requires_at_least'], $result['requires_php'], $this->installedVersion(), PHP_VERSION, 'theme'));
        array_push($result['blocking'], ...$this->backupLocationProblems());

        array_push($result['warnings'], ...$this->activeUserProblems($currentUserId));
        array_push($result['warnings'], ...$this->modifiedCoreFileProblems(self::THEMES_PATH_PREFIX . $slug . '/'));

        $this->progress?->complete(
            $result['blocking'] === [],
            $result['blocking'] === [] ? 'Ready to install.' : 'Please resolve the issues below and try again.',
        );

        if ($result['blocking'] === []) {
            file_put_contents(rtrim($result['staging_path'], '/') . '/' . self::PENDING_FILE, json_encode([
                'scope' => 'theme',
                'theme_slug' => $slug,
                'theme_name' => $result['name'],
                'from_version' => $result['from_version'],
                'to_version' => $result['to_version'],
                'root_prefix' => $result['root_prefix'],
                'source' => 'theme',
                'created_at' => time(),
            ], JSON_THROW_ON_ERROR));
        } else {
            $this->removeDirectory($result['staging_path']);
        }

        return [
            'blocking' => $result['blocking'],
            'warnings' => $result['warnings'],
            'slug' => $slug,
            'name' => $result['name'],
            'from_version' => $result['from_version'],
            'to_version' => $result['to_version'],
            'token' => $result['token'],
        ];
    }

    /**
     * @return array{
     *     blocking: array<int, string>,
     *     warnings: array<int, string>,
     *     from_version: string,
     *     to_version: string,
     *     token: string,
     * }
     */
    public function checkUpload(string $uploadedZipPath, bool $allowDowngrade, string $source = 'manual', ?int $currentUserId = null): array
    {
        $installedVersion = $this->installedVersion();

        // reset() for the stage list is the view's job, not this method's — see the constructor docblock's $progress note.
        $this->progress?->stage('validate');

        $result = $this->validator->validateAndStage($uploadedZipPath, $installedVersion, $allowDowngrade);

        $this->progress?->stage('compatibility');

        // Package-dependent checks (PHP version/extensions/writability) already ran in UpdatePackageValidator; these depend only on this server's own state.
        array_push($result['blocking'], ...$this->unfinishedInstallProblems());
        array_push($result['blocking'], ...$this->databaseVersionProblems());
        array_push($result['blocking'], ...$this->configCompatibilityProblems());
        array_push($result['blocking'], ...$this->backupLocationProblems());

        // Warnings, not blockers — an administrator may deliberately proceed anyway.
        array_push($result['warnings'], ...$this->activeUserProblems($currentUserId));
        array_push($result['warnings'], ...$this->modifiedCoreFileProblems());

        $this->progress?->complete(
            $result['blocking'] === [],
            $result['blocking'] === [] ? 'Ready to install.' : 'Please resolve the issues below and try again.',
        );

        if ($result['blocking'] === []) {
            $pendingPath = rtrim($result['staging_path'], '/') . '/' . self::PENDING_FILE;

            file_put_contents($pendingPath, json_encode([
                'from_version' => $result['from_version'],
                'to_version' => $result['to_version'],
                'root_prefix' => $result['root_prefix'],
                'source' => $source,
                'created_at' => time(),
            ], JSON_THROW_ON_ERROR));
        } else {
            // validateAndStage() only cleans up after its own blocking reasons, never ours.
            $this->removeDirectory($result['staging_path']);
        }

        unset($result['staging_path']);

        return $result;
    }

    /**
     * The connected MySQL/MariaDB server's own version — not to be
     * confused with migrationStatus()'s migration count. Mirrors
     * README.md's stated minimum (InnoDB FULLTEXT support, used by search).
     *
     * @return array<int, string>
     */
    public function databaseVersionProblems(): array
    {
        try {
            $rawVersion = (string) $this->database->fetchColumn('SELECT VERSION()');
        } catch (Throwable) {
            // Most likely a non-MySQL-protocol connection (e.g. a test fixture) — nothing meaningful to check.
            return [];
        }

        if ($rawVersion === '' || self::isDatabaseVersionSupported($rawVersion)) {
            return [];
        }

        return [sprintf(
            'The connected database server (%s) is older than the minimum supported version (MySQL %s+ or MariaDB %s+).',
            $rawVersion,
            self::MIN_MYSQL_VERSION,
            self::MIN_MARIADB_VERSION,
        )];
    }

    /**
     * Pure version-string logic split out from databaseVersionProblems()
     * so it's unit-testable without a real database connection.
     */
    public static function isDatabaseVersionSupported(string $rawVersion): bool
    {
        if (preg_match('/^\d+\.\d+\.\d+/', $rawVersion, $matches) !== 1) {
            // Fail open rather than block over an unrecognised version format.
            return true;
        }

        $numericVersion = $matches[0];
        $isMariaDb = stripos($rawVersion, 'mariadb') !== false;
        $minimum = $isMariaDb ? self::MIN_MARIADB_VERSION : self::MIN_MYSQL_VERSION;

        return version_compare($numericVersion, $minimum, '>=');
    }

    /**
     * config/config.php survives an update untouched, so this confirms
     * it's healthy before the update runs rather than risking a
     * config failure being misattributed to the update itself.
     *
     * @return array<int, string>
     */
    public function configCompatibilityProblems(): array
    {
        if ($this->configFilePath === null) {
            return [];
        }

        if (!is_file($this->configFilePath)) {
            return ["The configuration file ({$this->configFilePath}) could not be found."];
        }

        $data = require $this->configFilePath;

        if (!is_array($data)) {
            return ["The configuration file ({$this->configFilePath}) must return an array."];
        }

        $problems = [];

        foreach (self::REQUIRED_CONFIG_KEYS as $key) {
            if (!array_key_exists($key, $data)) {
                $problems[] = "The configuration file is missing the required \"{$key}\" setting.";
            }
        }

        foreach (['secret_key', 'table_prefix'] as $key) {
            if (array_key_exists($key, $data) && trim((string) $data[$key]) === '') {
                $problems[] = "The configuration file's \"{$key}\" setting is empty.";
            }
        }

        return $problems;
    }

    /**
     * Confirms the backup destination is writable with enough free space
     * before an update proceeds, rather than discovering the problem
     * deep inside install(). The directory is created lazily on first
     * backup, so a fresh install checks the nearest existing ancestor.
     *
     * @return array<int, string>
     */
    public function backupLocationProblems(): array
    {
        $backupsPath = $this->backups->backupsPath();
        $existingAncestor = is_dir($backupsPath) ? $backupsPath : $this->nearestExistingDirectory(dirname($backupsPath));

        if (!is_writable($existingAncestor)) {
            return ["The backup directory ({$backupsPath}) is not writable by the web server."];
        }

        $freeSpace = QuietCall::run(static fn (): float|false => disk_free_space($existingAncestor));

        if ($freeSpace !== false && $freeSpace < self::MIN_BACKUP_FREE_BYTES) {
            return [sprintf(
                'There is not enough free disk space at the backup location (%s) — only %s available.',
                $backupsPath,
                number_format($freeSpace / 1024 / 1024, 1) . ' MB',
            )];
        }

        return [];
    }

    /**
     * A non-blocking heads-up when another admin/editor session has been
     * active recently, since an update briefly enables maintenance mode
     * and overwrites core files out from under anyone mid-edit.
     *
     * @return array<int, string>
     */
    public function activeUserProblems(?int $currentUserId): array
    {
        if ($this->users === null || $currentUserId === null) {
            return [];
        }

        $others = $this->users->activeUsernamesExcluding($currentUserId, self::ACTIVE_USER_WINDOW_SECONDS);

        if ($others === []) {
            return [];
        }

        return [sprintf(
            'Other users are currently active in the admin area (%s) — consider waiting until they are done, since this update will briefly enable maintenance mode and replace core files.',
            implode(', ', $others),
        )];
    }

    /**
     * Compares the live filesystem against checksums recorded after the
     * last successful install(). A mismatch means a core file was
     * hand-edited since then and will be silently overwritten. Returns
     * [] when nothing was recorded yet — fail-safe, not a false alarm.
     * $pathPrefix narrows the check to the files a plugin-scoped update
     * would actually overwrite.
     *
     * @return array<int, string>
     */
    public function modifiedCoreFileProblems(?string $pathPrefix = null): array
    {
        if ($this->checksums === null) {
            return [];
        }

        $expected = $this->checksums->read();

        if ($expected === []) {
            return [];
        }

        $modified = [];
        $removed = array_map(static fn (string $path): string => $path . '/', $this->removedBundledPaths());

        foreach ($expected as $relativePath => $expectedHash) {
            if ($pathPrefix !== null && !str_starts_with($relativePath, $pathPrefix)) {
                continue;
            }

            // A plugin or theme you removed is not a modified file, just one that no longer exists.
            foreach ($removed as $removedPrefix) {
                if (str_starts_with($relativePath, $removedPrefix)) {
                    continue 2;
                }
            }

            $absolute = rtrim($this->installRoot, '/') . '/' . $relativePath;
            $actualHash = is_file($absolute) ? hash_file('sha256', $absolute) : false;

            if ($actualHash !== $expectedHash) {
                $modified[] = $relativePath;
            }
        }

        if ($modified === []) {
            return [];
        }

        sort($modified);
        $shown = array_slice($modified, 0, self::MAX_MODIFIED_FILES_SHOWN);
        $remaining = count($modified) - count($shown);

        return [sprintf(
            'The following core file(s) appear to have been modified since they were installed and will be overwritten by this update: %s%s.',
            implode(', ', $shown),
            $remaining > 0 ? sprintf(' (and %d more)', $remaining) : '',
        )];
    }

    private function nearestExistingDirectory(string $path): string
    {
        while (!is_dir($path)) {
            $parent = dirname($path);

            if ($parent === $path) {
                break;
            }

            $path = $parent;
        }

        return $path;
    }

    public function cancel(string $token): void
    {
        $this->validateToken($token);
        $this->removeDirectory($this->stagingPathFor($token));
    }

    /**
     * @return array{status: UpdateStatus, message: string, from_version: string, to_version: string}
     */
    public function install(string $token, ?int $performedByUserId): array
    {
        $this->validateToken($token);

        $stagingPath = $this->stagingPathFor($token);
        $pending = $this->readPending($stagingPath);

        if ($pending['scope'] !== 'core') {
            throw new RuntimeException('Plugin and theme updates must be installed through the staged update pipeline.');
        }

        $fromVersion = $pending['from_version'];
        $toVersion = $pending['to_version'];
        $rootPrefix = $pending['root_prefix'];
        $source = $pending['source'];

        $this->acquireLock();

        $filesBackupPath = null;
        $databaseBackupPath = null;
        $previousMaintenanceMode = $this->beginMaintenanceMode();

        try {
            $this->hooks->doAction('lumora_press_before_update', $fromVersion, $toVersion);

            $this->progress?->stage('backup_files');
            $filesBackupPath = $this->backups->backupFiles($fromVersion);

            $this->progress?->stage('backup_database');
            $databaseBackupPath = $this->backups->backupDatabase($fromVersion);

            $this->progress?->stage('apply_files');
            $effectiveCorePaths = $this->applyFilesStage($stagingPath, $rootPrefix);

            $this->progress?->stage('migrate');
            $this->migrateStage();

            $this->progress?->stage('clear_cache');
            $this->clearCacheAndVerifyStage($toVersion);

            $this->progress?->stage('cleanup');
            $this->cleanupStage($effectiveCorePaths, $stagingPath);

            $this->logAttempt($fromVersion, $toVersion, $source, UpdateStatus::Success, 'Update applied successfully.', $filesBackupPath, $databaseBackupPath, $performedByUserId);
            $this->hooks->doAction('lumora_press_after_update', $fromVersion, $toVersion, UpdateStatus::Success);
            $successMessage = "Successfully updated from {$fromVersion} to {$toVersion}." . $this->skippedComponentsNote($this->skippedBundledPaths);
            $this->progress?->complete(true, $successMessage);

            return [
                'status' => UpdateStatus::Success,
                'message' => $successMessage,
                'from_version' => $fromVersion,
                'to_version' => $toVersion,
            ];
        } catch (Throwable $exception) {
            ['status' => $status, 'message' => $message] = $this->rollbackAndFail($exception, $filesBackupPath, $databaseBackupPath);

            $this->removeDirectory($stagingPath);
            $this->logAttempt($fromVersion, $toVersion, $source, $status, $message, $filesBackupPath, $databaseBackupPath, $performedByUserId);
            $this->hooks->doAction('lumora_press_after_update', $fromVersion, $toVersion, $status);
            $this->progress?->complete(false, $message);

            return [
                'status' => $status,
                'message' => $message,
                'from_version' => $fromVersion,
                'to_version' => $toVersion,
            ];
        } finally {
            $this->endMaintenanceMode($previousMaintenanceMode);
            $this->releaseLock();
        }
    }

    /**
     * Spans multiple HTTP requests. Does the one-time setup (validate token, acquire lock,
     * begin maintenance mode, fire the "before" hook) and persists a JSON state file;
     * continueInstall() is then called once per request until done. install() remains
     * available as a single synchronous call; the admin Updates page uses this pair instead.
     *
     * @return array{token: string, stage: string, from_version: string, to_version: string}
     */
    public function beginInstall(string $token, ?int $performedByUserId): array
    {
        $this->validateToken($token);

        $stagingPath = $this->stagingPathFor($token);
        $pending = $this->readPending($stagingPath);

        // Starting over would leave the earlier attempt's files live with no
        // record of them, so it has to be resumed or discarded first.
        $unfinished = $this->unfinishedInstall();

        if ($unfinished !== null && $unfinished['token'] !== $token) {
            throw new RuntimeException(self::UNFINISHED_INSTALL_MESSAGE);
        }

        $this->acquireLock();

        $previousMaintenanceMode = null;

        try {
            $previousMaintenanceMode = $this->beginMaintenanceMode();

            $state = [
                'token' => $token,
                'scope' => $pending['scope'],
                'plugin_slug' => $pending['plugin_slug'],
                'plugin_name' => $pending['plugin_name'],
                'theme_slug' => $pending['theme_slug'],
                'theme_name' => $pending['theme_name'],
                // Backups always capture the whole core tree, so they're labelled with the core version even for a plugin or theme update.
                'backup_version' => $this->installedVersion(),
                'from_version' => $pending['from_version'],
                'to_version' => $pending['to_version'],
                'root_prefix' => $pending['root_prefix'],
                'source' => $pending['source'],
                'performed_by_user_id' => $performedByUserId,
                'previous_maintenance_mode' => $previousMaintenanceMode,
                'stage' => 'backup_files',
                'files_backup_path' => null,
                'database_backup_path' => null,
                'database_table_index' => 0,
                'database_row_offset' => 0,
                'effective_core_paths' => null,
            ];

            $this->fireBeforeUpdateHook($state);
            $this->writeInstallState($state);
            $this->progress?->stage('backup_files');

            return [
                'token' => $token,
                'stage' => 'backup_files',
                'from_version' => $pending['from_version'],
                'to_version' => $pending['to_version'],
            ];
        } catch (Throwable $exception) {
            $this->endMaintenanceMode($previousMaintenanceMode);
            $this->releaseLock();

            throw $exception;
        }
    }

    /**
     * Advances one stage of an install() pipeline started by
     * beginInstall() — see that method's docblock. Call repeatedly until
     * the returned `done` is true.
     *
     * @return array{
     *     done: bool,
     *     stage?: string,
     *     status?: UpdateStatus,
     *     message?: string,
     *     from_version: string,
     *     to_version: string,
     *     database_progress?: array{table_index: int, row_offset: int},
     * }
     */
    public function continueInstall(string $token): array
    {
        $this->validateToken($token);
        $state = $this->readInstallState($token);

        // Refuse a stale token (old bookmark or open tab) rather than replaying an old attempt's stages over a newer install.
        if ($this->isSupersededCoreInstall((string) ($state['scope'] ?? 'core'), (string) $state['to_version'])) {
            $this->deleteInstallState($token);

            throw new RuntimeException('This update was replaced by a later one and can no longer be resumed.');
        }

        $stagingPath = $this->stagingPathFor($token);
        $scope = (string) ($state['scope'] ?? 'core');
        $componentSlug = match ($scope) {
            'plugin' => (string) $state['plugin_slug'],
            'theme' => (string) $state['theme_slug'],
            default => null,
        };
        $backupVersion = (string) ($state['backup_version'] ?? $state['from_version']);

        try {
            switch ($state['stage']) {
                case 'backup_files':
                    $state['files_backup_path'] = $this->backups->backupFiles($backupVersion);
                    $state['stage'] = 'backup_database';
                    $this->progress?->stage('backup_database');

                    break;

                case 'backup_database':
                    $result = $this->backups->backupDatabaseBatch(
                        $backupVersion,
                        $state['database_backup_path'],
                        $state['database_table_index'],
                        $state['database_row_offset'],
                    );
                    $state['database_backup_path'] = $result['path'];
                    $state['database_table_index'] = $result['tableIndex'];
                    $state['database_row_offset'] = $result['rowOffset'];

                    if ($result['done']) {
                        $state['stage'] = 'apply_files';
                        $this->progress?->stage('apply_files');
                    }

                    break;

                case 'apply_files':
                    if ($componentSlug !== null) {
                        $state['effective_core_paths'] = $this->applyComponentFilesStage($stagingPath, $state['root_prefix'], $scope, $componentSlug);
                        // A plugin or theme package carries no migrations — its schema ships with core, which is what Requires at least guards.
                        $state['stage'] = 'clear_cache';
                        $this->progress?->stage('clear_cache');
                    } else {
                        $state['effective_core_paths'] = $this->applyFilesStage($stagingPath, $state['root_prefix']);
                        $state['skipped_components'] = $this->skippedBundledPaths;
                        $state['stage'] = 'migrate';
                        $this->progress?->stage('migrate');
                    }

                    break;

                case 'migrate':
                    $this->migrateStage();
                    $state['stage'] = 'clear_cache';
                    $this->progress?->stage('clear_cache');

                    break;

                case 'clear_cache':
                    if ($componentSlug !== null) {
                        $this->clearCacheAndVerifyComponentStage($scope, $componentSlug, $state['to_version']);
                    } else {
                        $this->clearCacheAndVerifyStage($state['to_version']);
                    }

                    $state['stage'] = 'cleanup';
                    $this->progress?->stage('cleanup');

                    break;

                case 'cleanup':
                    if ($componentSlug !== null) {
                        $this->cleanupComponentStage($scope, $componentSlug, $state['to_version'], $stagingPath);
                    } else {
                        $this->cleanupStage($state['effective_core_paths'] ?? [], $stagingPath);
                    }

                    $componentName = $scope === 'theme' ? ($state['theme_name'] ?? null) : ($state['plugin_name'] ?? null);
                    // A restore has no installed version to update from, so "0.0.0" would read as nonsense.
                    $componentMessage = $state['from_version'] === '0.0.0'
                        ? "Successfully restored {$componentName} {$state['to_version']}."
                        : "Successfully updated {$componentName} from {$state['from_version']} to {$state['to_version']}.";
                    $message = $componentSlug !== null
                        ? $componentMessage
                        : "Successfully updated from {$state['from_version']} to {$state['to_version']}." . $this->skippedComponentsNote($state['skipped_components'] ?? []);
                    $this->logAttempt($state['from_version'], $state['to_version'], $state['source'], UpdateStatus::Success, $message, $state['files_backup_path'], $state['database_backup_path'], $state['performed_by_user_id']);
                    $this->fireAfterUpdateHook($state, UpdateStatus::Success);
                    $this->progress?->complete(true, $message);
                    $this->endMaintenanceMode($state['previous_maintenance_mode']);
                    $this->releaseLock();
                    $this->deleteInstallState($token);

                    return [
                        'done' => true,
                        'status' => UpdateStatus::Success,
                        'message' => $message,
                        'from_version' => $state['from_version'],
                        'to_version' => $state['to_version'],
                    ];
            }
        } catch (Throwable $exception) {
            ['status' => $status, 'message' => $message] = $this->rollbackAndFail($exception, $state['files_backup_path'], $state['database_backup_path']);

            $this->removeDirectory($stagingPath);
            $this->logAttempt($state['from_version'], $state['to_version'], $state['source'], $status, $message, $state['files_backup_path'], $state['database_backup_path'], $state['performed_by_user_id']);
            $this->fireAfterUpdateHook($state, $status);
            $this->progress?->complete(false, $message);
            $this->endMaintenanceMode($state['previous_maintenance_mode']);
            $this->releaseLock();
            $this->deleteInstallState($token);

            return [
                'done' => true,
                'status' => $status,
                'message' => $message,
                'from_version' => $state['from_version'],
                'to_version' => $state['to_version'],
            ];
        }

        $this->writeInstallState($state);

        return [
            'done' => false,
            'stage' => $state['stage'],
            'from_version' => $state['from_version'],
            'to_version' => $state['to_version'],
            'database_progress' => [
                'table_index' => $state['database_table_index'],
                'row_offset' => $state['database_row_offset'],
            ],
        ];
    }

    /**
     * Same staged shape as beginInstall()/continueInstall(), for the
     * on-demand "Backup Now" button — two stages, no maintenance-mode change.
     *
     * @return array{token: string, stage: string}
     */
    public function beginBackupNow(): array
    {
        $this->acquireLock();

        try {
            $state = [
                'token' => bin2hex(random_bytes(16)),
                'version' => $this->installedVersion(),
                'stage' => 'backup_files',
                'files_backup_path' => null,
                'database_backup_path' => null,
                'database_table_index' => 0,
                'database_row_offset' => 0,
            ];

            $this->writeBackupNowState($state);

            return ['token' => $state['token'], 'stage' => $state['stage']];
        } catch (Throwable $exception) {
            $this->releaseLock();

            throw $exception;
        }
    }

    /**
     * @return array{
     *     done: bool,
     *     stage?: string,
     *     files_path?: string,
     *     database_path?: string,
     *     database_progress?: array{table_index: int, row_offset: int},
     * }
     */
    public function continueBackupNow(string $token): array
    {
        $this->validateToken($token);
        $state = $this->readBackupNowState($token);

        try {
            if ($state['stage'] === 'backup_files') {
                $state['files_backup_path'] = $this->backups->backupFiles($state['version']);
                $state['stage'] = 'backup_database';
            } else {
                $result = $this->backups->backupDatabaseBatch(
                    $state['version'],
                    $state['database_backup_path'],
                    $state['database_table_index'],
                    $state['database_row_offset'],
                );
                $state['database_backup_path'] = $result['path'];
                $state['database_table_index'] = $result['tableIndex'];
                $state['database_row_offset'] = $result['rowOffset'];

                if ($result['done']) {
                    $this->releaseLock();
                    $this->deleteBackupNowState($token);

                    return [
                        'done' => true,
                        'files_path' => $state['files_backup_path'],
                        'database_path' => $state['database_backup_path'],
                    ];
                }
            }
        } catch (Throwable $exception) {
            $this->releaseLock();
            $this->deleteBackupNowState($token);

            throw $exception;
        }

        $this->writeBackupNowState($state);

        return [
            'done' => false,
            'stage' => $state['stage'],
            'database_progress' => [
                'table_index' => $state['database_table_index'],
                'row_offset' => $state['database_row_offset'],
            ],
        ];
    }

    /**
     * Read-only peek at an in-progress beginInstall()/continueInstall()
     * pipeline's current stage — for the admin view's GET render between
     * continueInstall() calls. Never advances anything.
     *
     * @return array{stage: string, from_version: string, to_version: string, scope: string, plugin_slug: ?string, plugin_name: ?string, theme_slug: ?string, theme_name: ?string}
     */
    public function installProgress(string $token): array
    {
        $this->validateToken($token);
        $state = $this->readInstallState($token);
        $isPlugin = ($state['scope'] ?? 'core') === 'plugin';
        $isTheme = ($state['scope'] ?? 'core') === 'theme';

        return [
            'stage' => (string) $state['stage'],
            'from_version' => (string) $state['from_version'],
            'to_version' => (string) $state['to_version'],
            'scope' => $isPlugin ? 'plugin' : ($isTheme ? 'theme' : 'core'),
            'plugin_slug' => $isPlugin ? (string) $state['plugin_slug'] : null,
            'plugin_name' => $isPlugin ? (string) $state['plugin_name'] : null,
            'theme_slug' => $isTheme ? (string) $state['theme_slug'] : null,
            'theme_name' => $isTheme ? (string) $state['theme_name'] : null,
        ];
    }

    /**
     * The most recently touched staged install that never reached a final
     * result — normally the one running right now, or one abandoned when a
     * browser tab closed or a request timed out partway through.
     *
     * @return array{token: string, stage: string, from_version: string, to_version: string, scope: string, plugin_slug: ?string, plugin_name: ?string, theme_slug: ?string, theme_name: ?string, updated_at: int}|null
     */
    public function unfinishedInstall(): ?array
    {
        $newest = null;

        foreach (glob(dirname($this->lockFilePath) . '/install-state-*.json') ?: [] as $path) {
            if (preg_match('/install-state-([a-f0-9]{32})\.json$/', $path, $matches) !== 1) {
                continue;
            }

            $updatedAt = (int) filemtime($path);

            if ($newest !== null && $updatedAt <= $newest['updated_at']) {
                continue;
            }

            try {
                $progress = $this->installProgress($matches[1]);
            } catch (RuntimeException) {
                continue;
            }

            // A core attempt targeting a version older than the one now installed was
            // superseded by a later successful update, so resuming it would only
            // reapply stale files. Drop the leftover instead of nagging forever.
            if ($this->isSupersededCoreInstall($progress['scope'], $progress['to_version'])) {
                $this->deleteStateFile($path);

                continue;
            }

            $newest = ['token' => $matches[1], ...$progress, 'updated_at' => $updatedAt];
        }

        return $newest;
    }

    private function isSupersededCoreInstall(string $scope, string $toVersion): bool
    {
        return $scope === 'core' && version_compare($toVersion, $this->installedVersion(), '<');
    }

    /**
     * @return array<int, string>
     */
    public function unfinishedInstallProblems(): array
    {
        return $this->unfinishedInstall() !== null ? [self::UNFINISHED_INSTALL_MESSAGE] : [];
    }

    /**
     * Closes out an unfinished staged install for good. If its files may
     * already be live, the attempt's own backups are restored, the same
     * rollback a failed stage gets; otherwise nothing was changed yet and
     * only its leftovers are removed.
     *
     * @return array{status: UpdateStatus, message: string, clean: bool} `clean` is false only when the rollback itself failed.
     */
    public function discardUnfinishedInstall(string $token, ?int $performedByUserId): array
    {
        $this->validateToken($token);
        $state = $this->readInstallState($token);

        if (time() - (int) filemtime($this->installStatePath($token)) < self::UNFINISHED_INSTALL_GRACE_SECONDS) {
            throw new RuntimeException('This update was still making progress a moment ago. If it is running in another browser tab, let it finish; otherwise wait a minute and try again.');
        }

        $clean = true;

        if (in_array($state['stage'], self::FILES_APPLIED_STAGES, true)) {
            ['status' => $status, 'message' => $message] = $this->rollbackAndFail(
                new RuntimeException('An unfinished update was discarded.'),
                $state['files_backup_path'],
                $state['database_backup_path'],
            );

            if ($status === UpdateStatus::RolledBack) {
                $message = 'The unfinished update was discarded and the previous version was restored.';
            } else {
                $clean = false;
            }
        } else {
            // A half-written database dump must never show up as a restorable backup.
            if ($state['stage'] === 'backup_database' && is_string($state['database_backup_path']) && is_file($state['database_backup_path'])) {
                unlink($state['database_backup_path']);
                $state['database_backup_path'] = null;
            }

            $status = UpdateStatus::Failed;
            $message = 'The unfinished update was discarded before it had changed anything.';
        }

        $this->removeDirectory($this->stagingPathFor($token));
        $this->logAttempt($state['from_version'], $state['to_version'], $state['source'], $status, $message, $state['files_backup_path'], $state['database_backup_path'], $performedByUserId);
        $this->fireAfterUpdateHook($state, $status);
        $this->endMaintenanceMode($state['previous_maintenance_mode']);
        $this->releaseLock();
        $this->deleteInstallState($token);

        return ['status' => $status, 'message' => $message, 'clean' => $clean];
    }

    /**
     * Plugin and theme updates get their own hooks: firing the core ones with
     * a component's version numbers would mislead every listener expecting core versions.
     *
     * @param array<string, mixed> $state
     */
    private function fireBeforeUpdateHook(array $state): void
    {
        if (($state['scope'] ?? 'core') === 'plugin') {
            $this->hooks->doAction('lumora_press_before_plugin_update', $state['plugin_slug'], $state['from_version'], $state['to_version']);

            return;
        }

        if (($state['scope'] ?? 'core') === 'theme') {
            $this->hooks->doAction('lumora_press_before_theme_update', $state['theme_slug'], $state['from_version'], $state['to_version']);

            return;
        }

        $this->hooks->doAction('lumora_press_before_update', $state['from_version'], $state['to_version']);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function fireAfterUpdateHook(array $state, UpdateStatus $status): void
    {
        if (($state['scope'] ?? 'core') === 'plugin') {
            $this->hooks->doAction('lumora_press_after_plugin_update', $state['plugin_slug'], $state['from_version'], $state['to_version'], $status);

            return;
        }

        if (($state['scope'] ?? 'core') === 'theme') {
            $this->hooks->doAction('lumora_press_after_theme_update', $state['theme_slug'], $state['from_version'], $state['to_version'], $status);

            return;
        }

        $this->hooks->doAction('lumora_press_after_update', $state['from_version'], $state['to_version'], $status);
    }

    /**
     * Same read-only peek as installProgress(), for an in-progress
     * beginBackupNow()/continueBackupNow() run.
     *
     * @return array{stage: string}
     */
    public function backupNowProgress(string $token): array
    {
        $this->validateToken($token);
        $state = $this->readBackupNowState($token);

        return ['stage' => (string) $state['stage']];
    }

    /**
     * Shared rollback logic for install()'s and continueInstall()'s catch
     * blocks — restores whatever backups exist and reports the resulting
     * status/message, but doesn't touch the lock, maintenance mode,
     * staging directory, logging, or hooks; the two callers close those
     * out differently.
     *
     * @return array{status: UpdateStatus, message: string}
     */
    private function rollbackAndFail(Throwable $exception, ?string $filesBackupPath, ?string $databaseBackupPath): array
    {
        error_log('[updates] Update failed: ' . $exception->getMessage());

        $status = UpdateStatus::Failed;
        $message = 'The update failed and no changes were made.';

        if ($filesBackupPath !== null) {
            try {
                $this->backups->restoreFiles($filesBackupPath);

                if ($databaseBackupPath !== null) {
                    $this->backups->restoreDatabase($databaseBackupPath);
                }

                $status = UpdateStatus::RolledBack;
                $message = 'The update failed and was automatically rolled back to the previous version.';
            } catch (Throwable $restoreException) {
                error_log('[updates] Rollback failed: ' . $restoreException->getMessage());
                $message = 'The update failed and automatic rollback also failed. Restore manually from storage/backups/ immediately.';
            }
        }

        return ['status' => $status, 'message' => $message];
    }

    /**
     * @return array<int, string> the effective core paths just overlaid —
     *     cleanupStage() needs the same set to know what's now obsolete.
     */
    /**
     * @param array<int, string> $paths
     */
    private function skippedComponentsNote(array $paths): string
    {
        if ($paths === []) {
            return '';
        }

        $names = array_map(
            static fn (string $path): string => ucwords(str_replace(['-', '_'], ' ', basename($path))),
            $paths,
        );

        return ' Not reinstalled because you removed them: ' . implode(', ', $names) . '.';
    }

    /**
     * @return array<int, string>
     */
    private function applyFilesStage(string $stagingPath, string $rootPrefix): array
    {
        $effectiveRoot = rtrim($stagingPath . '/' . $rootPrefix, '/');
        $effectiveCorePaths = $this->resolveEffectiveCorePaths($effectiveRoot);
        $this->skippedBundledPaths = $this->removedBundledPaths();

        foreach ($effectiveCorePaths as $corePath) {
            // Kept in the returned list so the manifest still records what the release ships.
            if (in_array($corePath, $this->skippedBundledPaths, true)) {
                continue;
            }

            $this->overlayPath($effectiveRoot . '/' . $corePath, rtrim($this->installRoot, '/') . '/' . $corePath);
        }

        return $effectiveCorePaths;
    }

    /**
     * Replaces one bundled plugin's or theme's directory wholesale, the same
     * way applyFilesStage() replaces each corePath.
     *
     * @return array<int, string> the single path overlaid
     */
    private function applyComponentFilesStage(string $stagingPath, string $rootPrefix, string $scope, string $slug): array
    {
        $source = rtrim($stagingPath . '/' . $rootPrefix, '/');
        $mainFileName = $scope === 'theme' ? 'style.css' : $slug . '.php';

        if (!is_file($source . '/' . $mainFileName)) {
            throw new RuntimeException("The staged {$scope} package is missing its main file.");
        }

        $relativePath = $this->componentRelativePath($scope, $slug);
        $this->overlayPath($source, rtrim($this->installRoot, '/') . '/' . $relativePath);

        return [$relativePath];
    }

    private function clearCacheAndVerifyComponentStage(string $scope, string $slug, string $toVersion): void
    {
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }

        $this->clearCache();

        $mainFile = $this->componentMainFile($scope, $slug);
        $installed = $scope === 'theme' ? ThemeRegistry::parseHeader($mainFile)['version'] : PluginRegistry::parseHeader($mainFile)['version'];

        if ($installed !== $toVersion) {
            throw new RuntimeException("The installed {$scope} version did not match the update package after applying it.");
        }
    }

    /**
     * Refreshes only this component's slice of the checksum baseline — the
     * rest of core wasn't touched, so its recorded checksums stay valid.
     */
    private function cleanupComponentStage(string $scope, string $slug, string $toVersion, string $stagingPath): void
    {
        $relativePath = $this->componentRelativePath($scope, $slug);

        if ($this->checksums !== null) {
            $prefix = $relativePath . '/';
            $kept = array_filter(
                $this->checksums->read(),
                static fn (string $path): bool => !str_starts_with($path, $prefix),
                ARRAY_FILTER_USE_KEY,
            );

            $this->checksums->write(array_merge($kept, $this->checksums->computeForCorePaths([$relativePath])));
        }

        ($scope === 'theme' ? $this->themeVersions : $this->pluginVersions)?->record($slug, $toVersion);

        $this->removeDirectory($stagingPath);
    }

    private function componentRelativePath(string $scope, string $slug): string
    {
        return ($scope === 'theme' ? self::THEMES_PATH_PREFIX : self::PLUGINS_PATH_PREFIX) . $slug;
    }

    private function componentMainFile(string $scope, string $slug): string
    {
        return rtrim($this->installRoot, '/') . '/' . $this->componentRelativePath($scope, $slug) . '/' . ($scope === 'theme' ? 'style.css' : $slug . '.php');
    }

    private function migrateStage(): void
    {
        (new Migrator($this->database, $this->migrationsPath, $this->tablePrefix))->migrate();

        $this->cleanupObsoleteSessionFiles();
    }

    /**
     * Sessions moved from files to the database by default (LP-173) — once that's active
     * (session_path unset, the default), storage/sessions/ should never hold anything, so
     * any file already there is permanently orphaned: nothing will ever read it again. Runs
     * every update, not just the one that introduced this, since it's a no-op once the
     * directory is already empty and self-heals it if an admin ever switches back to the
     * database after a period on the file-path override. Leaves the current request's own
     * session file alone — this request is still running the pre-update code until it ends,
     * so that file is still genuinely in use for the rest of it.
     */
    private function cleanupObsoleteSessionFiles(): void
    {
        if ($this->config === null || trim((string) $this->config->get('session_path', '')) !== '') {
            return;
        }

        $sessionsPath = rtrim($this->installRoot, '/') . '/storage/sessions';

        if (!is_dir($sessionsPath)) {
            return;
        }

        $currentSessionFile = session_status() === PHP_SESSION_ACTIVE
            ? $sessionsPath . '/sess_' . session_id()
            : null;

        foreach (glob($sessionsPath . '/sess_*') ?: [] as $sessionFile) {
            if ($sessionFile !== $currentSessionFile) {
                // A file owned by another user can't be removed; that's expected, not an error.
                QuietCall::run(static fn (): bool => unlink($sessionFile));
            }
        }
    }

    private function clearCacheAndVerifyStage(string $toVersion): void
    {
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }

        $this->clearCache();

        $installedVersion = $this->installedVersion();

        if ($installedVersion !== $toVersion) {
            throw new RuntimeException('The installed version did not match the update package after applying it.');
        }
    }

    /**
     * @param array<int, string> $effectiveCorePaths
     */
    private function cleanupStage(array $effectiveCorePaths, string $stagingPath): void
    {
        // install/ is a corePath, so a release package that ships it just re-extracted it — remove it again here.
        (new InstallerCleanup())->remove(rtrim($this->installRoot, '/') . '/install');

        $this->removeObsoleteCorePaths($effectiveCorePaths);
        $this->checksums?->write($this->checksums->computeForCorePaths($effectiveCorePaths));

        // A core release can carry newer bundled plugins and themes too, so their recorded versions must follow.
        $this->installedPluginVersions();
        $this->installedThemeVersions();

        $this->removeDirectory($stagingPath);
    }

    private function installStatePath(string $token): string
    {
        return dirname($this->lockFilePath) . '/install-state-' . $token . '.json';
    }

    private function backupNowStatePath(string $token): string
    {
        return dirname($this->lockFilePath) . '/backup-now-state-' . $token . '.json';
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeInstallState(array $state): void
    {
        $this->writeStateFile($this->installStatePath((string) $state['token']), $state);
    }

    /**
     * @return array<string, mixed>
     */
    private function readInstallState(string $token): array
    {
        return $this->readStateFile($this->installStatePath($token), 'No in-progress update was found for this token. Please start the update again.');
    }

    private function deleteInstallState(string $token): void
    {
        $this->deleteStateFile($this->installStatePath($token));
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeBackupNowState(array $state): void
    {
        $this->writeStateFile($this->backupNowStatePath((string) $state['token']), $state);
    }

    /**
     * @return array<string, mixed>
     */
    private function readBackupNowState(string $token): array
    {
        return $this->readStateFile($this->backupNowStatePath($token), 'No in-progress backup was found for this token. Please start the backup again.');
    }

    private function deleteBackupNowState(string $token): void
    {
        $this->deleteStateFile($this->backupNowStatePath($token));
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeStateFile(string $path, array $state): void
    {
        $parent = dirname($path);

        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException('Unable to prepare the update state directory.');
        }

        // Atomic write (tmp file + rename()) — a crash mid-write must never leave a torn state file.
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($state, JSON_THROW_ON_ERROR));
        rename($tmp, $path);
    }

    /**
     * @return array<string, mixed>
     */
    private function readStateFile(string $path, string $missingMessage): array
    {
        if (!is_file($path)) {
            throw new RuntimeException($missingMessage);
        }

        $contents = file_get_contents($path);
        $state = $contents !== false ? json_decode($contents, true) : null;

        if (!is_array($state)) {
            throw new RuntimeException('The saved progress record is corrupt. Please start again.');
        }

        return $state;
    }

    private function deleteStateFile(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * Auto-enables maintenance mode for the duration of install() (/admin/*
     * stays exempt regardless), returning the prior value so
     * endMaintenanceMode() can restore it exactly. No-op when $config wasn't provided.
     */
    private function beginMaintenanceMode(): ?string
    {
        if ($this->config === null) {
            return null;
        }

        $previous = (string) $this->config->option('maintenance_mode_enabled', '0');
        $this->config->setOption('maintenance_mode_enabled', '1');

        return $previous;
    }

    private function endMaintenanceMode(?string $previous): void
    {
        if ($this->config === null || $previous === null) {
            return;
        }

        $this->config->setOption('maintenance_mode_enabled', $previous);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recentLog(int $limit = 10): array
    {
        $limit = max(1, $limit);

        return $this->database->fetchAll(
            'SELECT * FROM ' . $this->tablePrefix . "update_log ORDER BY created_at DESC LIMIT {$limit}",
        );
    }

    /**
     * @return array<int, array{
     *     version: string,
     *     created_at: int,
     *     files_filename: ?string,
     *     files_size: ?int,
     *     database_filename: ?string,
     *     database_size: ?int,
     * }>
     */
    public function listBackups(): array
    {
        return $this->backups->listBackups();
    }

    /**
     * Restores a backup pair, taking the same update lock install() does
     * so a restore can never run concurrently with an in-progress update.
     * $filesFilename/$databaseFilename are basenames only, never full
     * paths an admin form could tamper with.
     */
    public function restoreBackup(string $filesFilename, ?string $databaseFilename): void
    {
        $this->acquireLock();

        try {
            $this->backups->restoreFilesByFilename($filesFilename);

            if ($databaseFilename !== null) {
                $this->backups->restoreDatabaseByFilename($databaseFilename);
            }

            if (function_exists('opcache_reset')) {
                opcache_reset();
            }

            $this->clearCache();
        } finally {
            $this->releaseLock();
        }
    }

    /**
     * Deletes a backup pair from disk (no lock needed — unlike restore,
     * this touches nothing the running application depends on).
     */
    public function deleteBackup(?string $filesFilename, ?string $databaseFilename): void
    {
        $this->backups->deleteBackup($filesFilename, $databaseFilename);
    }

    /**
     * Resolves a backup filename to its on-disk path for download. Same
     * filename-only safety as restoreBackup()/deleteBackup().
     */
    public function backupFilePath(string $filename): string
    {
        return $this->backups->backupFilePath($filename);
    }

    /**
     * On-demand backup, independent of the update pipeline. Takes the
     * same lock install()/restoreBackup() do, since a database dump
     * mid-migration would be inconsistent.
     *
     * @return array{files_path: string, database_path: string}
     */
    public function createBackupNow(): array
    {
        $this->acquireLock();

        try {
            $version = $this->installedVersion();

            return [
                'files_path' => $this->backups->backupFiles($version),
                'database_path' => $this->backups->backupDatabase($version),
            ];
        } finally {
            $this->releaseLock();
        }
    }

    /**
     * @return array{applied: int, total: int, up_to_date: bool}
     */
    public function migrationStatus(): array
    {
        return (new Migrator($this->database, $this->migrationsPath, $this->tablePrefix))->status();
    }

    /**
     * Runtime environment checks shown on the Updates page — distinct
     * from UpdatePackageValidator's compatibility checks, which run
     * against a specific uploaded/downloaded package rather than the
     * server's general readiness to apply *some* future update.
     *
     * @return array<int, array{label: string, ok: bool, detail: string}>
     */
    public function systemStatus(): array
    {
        $installRoot = $this->installRoot;
        $diskFree = QuietCall::run(static fn (): float|false => disk_free_space($installRoot));
        $hasZip = class_exists('ZipArchive');
        $hasCurl = function_exists('curl_init');
        $installRootWritable = is_writable($this->installRoot);
        $stagingParent = is_dir($this->stagingRoot) ? $this->stagingRoot : dirname($this->stagingRoot);
        $stagingWritable = is_writable($stagingParent);
        $diskOk = $diskFree === false || $diskFree > 100 * 1024 * 1024;

        return [
            [
                'label' => 'PHP version',
                'ok' => version_compare(PHP_VERSION, RequirementsCheck::MINIMUM_PHP_VERSION, '>='),
                'detail' => 'Running PHP ' . PHP_VERSION . ' (minimum ' . RequirementsCheck::MINIMUM_PHP_VERSION . ').',
            ],
            [
                'label' => 'ZIP extension',
                'ok' => $hasZip,
                'detail' => $hasZip ? 'The PHP zip extension is loaded.' : 'The PHP zip extension is required but not loaded.',
            ],
            [
                'label' => 'cURL availability',
                'ok' => $hasCurl,
                'detail' => $hasCurl
                    ? 'The cURL extension is loaded.'
                    : 'cURL is not available — GitHub requests fall back to allow_url_fopen if enabled.',
            ],
            [
                'label' => 'File permissions',
                'ok' => $installRootWritable,
                'detail' => $installRootWritable
                    ? 'The installation directory is writable.'
                    : 'The installation directory is not writable by the web server.',
            ],
            [
                'label' => 'Available disk space',
                'ok' => $diskOk,
                'detail' => $diskFree !== false
                    ? number_format($diskFree / 1024 / 1024 / 1024, 2) . ' GB free.'
                    : 'Unable to determine free disk space.',
            ],
            [
                'label' => 'Temporary directory',
                'ok' => $stagingWritable,
                'detail' => $stagingWritable
                    ? 'The update staging directory is writable.'
                    : 'The update staging directory is not writable.',
            ],
        ];
    }

    public function installedVersion(): string
    {
        // An update rewrites this file moments after PHP last loaded it; opcache would otherwise keep
        // serving the old version for its revalidation interval and fail the post-update check.
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->versionFilePath, true);
        }

        $manifest = require $this->versionFilePath;

        return is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : '0.0.0';
    }

    /**
     * Empties storage/cache/ after a successful update so nothing served
     * from before the update lingers alongside the new version's code.
     */
    private function clearCache(): void
    {
        $cachePath = rtrim($this->installRoot, '/') . '/storage/cache';

        if (!is_dir($cachePath)) {
            return;
        }

        foreach (array_diff(scandir($cachePath) ?: [], ['.', '..']) as $item) {
            $this->removeDirectory($cachePath . '/' . $item);
        }
    }

    /**
     * Removes top-level `corePaths` entries that were part of a previous
     * install/restore but aren't part of the effective set just
     * installed. A missing/never-written manifest reads back as [], so
     * the first run after this exists is always a safe no-op.
     *
     * @param array<int, string> $corePaths
     */
    private function removeObsoleteCorePaths(array $corePaths): void
    {
        $obsolete = array_diff($this->manifest->read(), $corePaths);

        foreach ($obsolete as $relativePath) {
            $this->deletePath(rtrim($this->installRoot, '/') . '/' . $relativePath);
        }

        $this->manifest->write($corePaths);
    }

    /**
     * The corePaths list this install() run should overlay: the
     * currently-running code's own $this->corePaths, unioned with
     * whatever the staged package's own core-paths.php declares. A
     * package missing that file just falls back to $this->corePaths alone.
     *
     * @return array<int, string>
     */
    private function resolveEffectiveCorePaths(string $effectiveRoot): array
    {
        $declaredPathsFile = $effectiveRoot . '/core-paths.php';

        if (!is_file($declaredPathsFile)) {
            return $this->corePaths;
        }

        $declared = require $declaredPathsFile;

        if (!is_array($declared)) {
            return $this->corePaths;
        }

        $declared = array_values(array_filter($declared, 'is_string'));

        return array_values(array_unique([...$this->corePaths, ...$declared]));
    }

    private function deletePath(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }

        if (is_dir($path) && !is_link($path)) {
            $this->removeDirectory($path);
        } else {
            unlink($path);
        }
    }

    private function overlayPath(string $source, string $target): void
    {
        if (!file_exists($source)) {
            return;
        }

        $this->deletePath($target);

        $parent = dirname($target);

        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException("Unable to prepare the destination directory for {$target}.");
        }

        if (!rename($source, $target)) {
            $this->copyRecursive($source, $target);
            $this->removeDirectory($source);
        }
    }

    private function copyRecursive(string $source, string $target): void
    {
        if (is_dir($source)) {
            if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
                throw new RuntimeException("Unable to create directory {$target}.");
            }

            foreach (array_diff(scandir($source) ?: [], ['.', '..']) as $item) {
                $this->copyRecursive($source . '/' . $item, $target . '/' . $item);
            }

            return;
        }

        if (!copy($source, $target)) {
            throw new RuntimeException("Unable to copy {$source} to {$target}.");
        }
    }

    private function removeDirectory(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
            $this->removeDirectory($path . '/' . $item);
        }

        rmdir($path);
    }

    private function validateToken(string $token): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new RuntimeException('Invalid update token.');
        }
    }

    private function stagingPathFor(string $token): string
    {
        return rtrim($this->stagingRoot, '/') . '/' . $token;
    }

    /**
     * @return array{
     *     from_version: string,
     *     to_version: string,
     *     root_prefix: string,
     *     source: string,
     *     created_at: int,
     *     scope: string,
     *     plugin_slug: ?string,
     *     plugin_name: ?string,
     *     theme_slug: ?string,
     *     theme_name: ?string,
     * }
     */
    private function readPending(string $stagingPath): array
    {
        $pendingPath = rtrim($stagingPath, '/') . '/' . self::PENDING_FILE;

        if (!is_file($pendingPath)) {
            throw new RuntimeException('No pending update was found for this token. Please upload the package again.');
        }

        $contents = file_get_contents($pendingPath);
        $pending = $contents !== false ? json_decode($contents, true) : null;

        if (!is_array($pending) || !isset($pending['from_version'], $pending['to_version'], $pending['root_prefix'], $pending['created_at'])) {
            throw new RuntimeException('The pending update record is corrupt. Please upload the package again.');
        }

        if (time() - (int) $pending['created_at'] > self::PENDING_TTL_SECONDS) {
            $this->removeDirectory($stagingPath);

            throw new RuntimeException('This pending update has expired. Please upload the package again.');
        }

        $isPlugin = ($pending['scope'] ?? 'core') === 'plugin';
        $pluginSlug = $isPlugin && is_string($pending['plugin_slug'] ?? null) ? $pending['plugin_slug'] : null;

        $isTheme = ($pending['scope'] ?? 'core') === 'theme';
        $themeSlug = $isTheme && is_string($pending['theme_slug'] ?? null) ? $pending['theme_slug'] : null;

        // Re-checked here since the slug ends up in a filesystem path during apply_files.
        if ($isPlugin && ($pluginSlug === null || !$this->isBundledPlugin($pluginSlug))) {
            throw new RuntimeException('The pending update record is corrupt. Please start the update again.');
        }

        if ($isTheme && ($themeSlug === null || !$this->isBundledTheme($themeSlug))) {
            throw new RuntimeException('The pending update record is corrupt. Please start the update again.');
        }

        return [
            'from_version' => (string) $pending['from_version'],
            'to_version' => (string) $pending['to_version'],
            'root_prefix' => (string) $pending['root_prefix'],
            'source' => is_string($pending['source'] ?? null) ? $pending['source'] : 'manual',
            'created_at' => (int) $pending['created_at'],
            'scope' => $isPlugin ? 'plugin' : ($isTheme ? 'theme' : 'core'),
            'plugin_slug' => $pluginSlug,
            'plugin_name' => $isPlugin ? (string) ($pending['plugin_name'] ?? $pluginSlug) : null,
            'theme_slug' => $themeSlug,
            'theme_name' => $isTheme ? (string) ($pending['theme_name'] ?? $themeSlug) : null,
        ];
    }

    private function acquireLock(): void
    {
        if (is_file($this->lockFilePath)) {
            $lockedAt = (int) file_get_contents($this->lockFilePath);

            if (time() - $lockedAt < self::LOCK_STALE_SECONDS) {
                throw new RuntimeException('Another update is already in progress. Please wait for it to finish.');
            }
        }

        $parent = dirname($this->lockFilePath);

        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException('Unable to prepare the update lock directory.');
        }

        file_put_contents($this->lockFilePath, (string) time());
    }

    private function releaseLock(): void
    {
        if (is_file($this->lockFilePath)) {
            unlink($this->lockFilePath);
        }
    }

    private function logAttempt(
        string $fromVersion,
        string $toVersion,
        string $source,
        UpdateStatus $status,
        string $message,
        ?string $filesBackupPath,
        ?string $databaseBackupPath,
        ?int $performedByUserId,
    ): void {
        $this->database->execute(
            'INSERT INTO ' . $this->tablePrefix . 'update_log
                (from_version, to_version, source, status, message, backup_files_path, backup_database_path, performed_by, created_at)
             VALUES (:from_version, :to_version, :source, :status, :message, :backup_files_path, :backup_database_path, :performed_by, :created_at)',
            [
                'from_version' => $fromVersion,
                'to_version' => $toVersion,
                'source' => $source,
                'status' => $status->value,
                'message' => $message,
                'backup_files_path' => $filesBackupPath,
                'backup_database_path' => $databaseBackupPath,
                'performed_by' => $performedByUserId,
                'created_at' => date('Y-m-d H:i:s'),
            ],
        );
    }
}
