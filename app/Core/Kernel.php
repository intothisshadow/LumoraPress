<?php

/**
 * The composition root: a single readonly object carrying every request-scoped service, built once in bootstrap.php.
 *
 * @package LumoraPress
 * @subpackage Core
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

namespace LumoraPress\Core;

use LumoraPress\Core\Recovery\FatalErrorReporter;
use LumoraPress\Core\Recovery\RecoverySession;
use LumoraPress\Core\Recovery\RecoveryStore;
use LumoraPress\Core\Theme\ThemeBootResult;
use LumoraPress\Core\Cache\CacheManager;
use LumoraPress\Core\Database\Database;
use LumoraPress\Core\Errors\ErrorHandler;
use LumoraPress\Core\Errors\ErrorLogReader;
use LumoraPress\Core\Hooks\HookManager;
use LumoraPress\Core\Http\MaintenanceGate;
use LumoraPress\Core\Http\Router;
use LumoraPress\Core\Mail\Mailer;
use LumoraPress\Core\Menus\MenuManager;
use LumoraPress\Core\Plugin\PluginRegistry;
use LumoraPress\Core\Security\Auth;
use LumoraPress\Core\Security\LoginThrottle;
use LumoraPress\Core\Security\PasswordResetService;
use LumoraPress\Core\Security\PasswordResetThrottle;
use LumoraPress\Core\Security\RememberMeService;
use LumoraPress\Core\Security\RegistrationThrottle;
use LumoraPress\Core\Security\SecurityLog;
use LumoraPress\Core\Security\SessionManager;
use LumoraPress\Core\Shortcodes\ShortcodeManager;
use LumoraPress\Core\Theme\ThemeOptions;
use LumoraPress\Core\Theme\ThemeCompatibility;
use LumoraPress\Core\Theme\ThemeRegistry;
use LumoraPress\Core\Theme\ThemeRenderer;
use LumoraPress\Core\Widgets\WidgetManager;
use LumoraPress\Services\AkismetClient;
use LumoraPress\Services\CategoryService;
use LumoraPress\Services\CommentModerationService;
use LumoraPress\Services\CommentService;
use LumoraPress\Services\ContentImportRegistry;
use LumoraPress\Services\ContentRenderer;
use LumoraPress\Services\EditorPreferenceService;
use LumoraPress\Services\EmbedService;
use LumoraPress\Services\FeedService;
use LumoraPress\Services\FolderService;
use LumoraPress\Services\GitHubReleaseProvider;
use LumoraPress\Services\Import\CommentImporter;
use LumoraPress\Services\Import\MediaImporter;
use LumoraPress\Services\Import\MenuImporter;
use LumoraPress\Services\Import\PageImporter;
use LumoraPress\Services\Import\PostImporter;
use LumoraPress\Services\Import\UserImporter;
use LumoraPress\Services\Import\WidgetImporter;
use LumoraPress\Services\InstallPingService;
use LumoraPress\Services\LocalFontService;
use LumoraPress\Services\MediaImportService;
use LumoraPress\Services\MediaService;
use LumoraPress\Services\MediaStatsService;
use LumoraPress\Services\MediaUsageChecker;
use LumoraPress\Services\PageService;
use LumoraPress\Services\PermalinkService;
use LumoraPress\Services\PluginInstaller;
use LumoraPress\Services\PostService;
use LumoraPress\Services\RedirectService;
use LumoraPress\Services\RegistrationService;
use LumoraPress\Services\RevisionService;
use LumoraPress\Services\SearchService;
use LumoraPress\Services\SettingsPortabilityService;
use LumoraPress\Services\TagService;
use LumoraPress\Services\ThemeFileEditor;
use LumoraPress\Services\ThemeInstaller;
use LumoraPress\Services\ThumbnailService;
use LumoraPress\Services\UpdateProgress;
use LumoraPress\Services\UpdateService;
use LumoraPress\Services\UserService;

/**
 * The composition root. One Kernel instance is built during bootstrap and
 * passed explicitly to entry scripts (index.php, admin/index.php) instead
 * of relying on global state.
 */
final class Kernel
{
    public function __construct(
        public readonly PressConfig $config,
        public readonly Database $database,
        public readonly ErrorHandler $errors,
        public readonly ErrorLogReader $errorLog,
        public readonly HookManager $hooks,
        public readonly PluginManager $plugins,
        public readonly RecoveryStore $recoveryStore,
        public readonly RecoverySession $recoverySession,
        public readonly FatalErrorReporter $fatalErrors,
        public readonly ThemeBootResult $themeBoot,
        public readonly ThemeRenderer $theme,
        public readonly WidgetManager $widgets,
        public readonly MenuManager $menus,
        public readonly SessionManager $sessions,
        public readonly UserService $users,
        public readonly Auth $auth,
        public readonly LoginThrottle $loginThrottle,
        public readonly SecurityLog $securityLog,
        public readonly RememberMeService $rememberMe,
        public readonly MediaService $media,
        public readonly PostService $posts,
        public readonly PageService $pages,
        public readonly CategoryService $categories,
        public readonly TagService $tags,
        public readonly CommentService $comments,
        public readonly FeedService $feeds,
        public readonly SearchService $search,
        public readonly UpdateService $updates,
        public readonly UpdateProgress $updateProgress,
        public readonly GitHubReleaseProvider $githubUpdates,
        public readonly Router $router,
        public readonly MaintenanceGate $maintenance,
        public readonly ThemeRegistry $themes,
        public readonly ThemeInstaller $themeInstaller,
        public readonly ThemeCompatibility $themeCompatibility,
        public readonly FolderService $folders,
        public readonly MediaUsageChecker $mediaUsage,
        public readonly ThumbnailService $thumbnails,
        public readonly MediaImportService $mediaImport,
        public readonly ContentRenderer $content,
        public readonly PluginRegistry $pluginRegistry,
        public readonly PluginInstaller $pluginInstaller,
        public readonly RevisionService $revisions,
        public readonly ThemeFileEditor $themeFileEditor,
        public readonly MediaStatsService $mediaStats,
        public readonly CacheManager $cache,
        public readonly RedirectService $redirects,
        public readonly AkismetClient $akismet,
        public readonly PasswordResetService $passwordResets,
        public readonly PasswordResetThrottle $passwordResetThrottle,
        public readonly Mailer $mailer,
        public readonly ThemeOptions $themeOptions,
        public readonly EmbedService $embeds,
        public readonly EditorPreferenceService $editorPreferences,
        public readonly CommentModerationService $commentModeration,
        public readonly PermalinkService $permalinks,
        public readonly ContentImportRegistry $contentImportRegistry,
        public readonly PostImporter $postImporter,
        public readonly PageImporter $pageImporter,
        public readonly UserImporter $userImporter,
        public readonly MediaImporter $mediaImporter,
        public readonly CommentImporter $commentImporter,
        public readonly MenuImporter $menuImporter,
        public readonly WidgetImporter $widgetImporter,
        public readonly InstallPingService $installPing,
        public readonly ShortcodeManager $shortcodes,
        public readonly SettingsPortabilityService $settingsPortability,
        public readonly LocalFontService $localFonts,
        public readonly RegistrationService $registration,
        public readonly RegistrationThrottle $registrationThrottle,
    ) {
    }
}
