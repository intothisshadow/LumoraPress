<?php

/**
 * Central application bootstrap: builds every service, wires hooks, sends the CSP header, and constructs the Kernel.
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

use LumoraPress\Controllers\Admin\ThemesController;
use LumoraPress\Controllers\CommentFormTokenController;
use LumoraPress\Controllers\CommentInteractionController;
use LumoraPress\Controllers\CommentSubscriptionController;
use LumoraPress\Controllers\SiteController;
use LumoraPress\Core\ActiveConfig;
use LumoraPress\Core\ActiveKernel;
use LumoraPress\Core\ActiveEditorPreference;
use LumoraPress\Core\Autoloader;
use LumoraPress\Core\Cache\CacheDriverInterface;
use LumoraPress\Core\Cache\CacheInvalidator;
use LumoraPress\Core\Cache\CacheManager;
use LumoraPress\Core\Cache\LiteSpeedCacheDriver;
use LumoraPress\Core\Cache\NullCacheDriver;
use LumoraPress\Core\Content\ActiveContentRenderer;
use LumoraPress\Core\Content\HtmlSanitizer;
use LumoraPress\Core\Content\MarkdownParser;
use LumoraPress\Core\Database\ActiveDatabase;
use LumoraPress\Core\Database\Database;
use LumoraPress\Core\Errors\ErrorHandler;
use LumoraPress\Core\Errors\ErrorLogReader;
use LumoraPress\Core\Hooks\HookManager;
use LumoraPress\Core\Hooks\Hooks;
use LumoraPress\Core\Http\BasePath;
use LumoraPress\Core\Http\CdnRewriter;
use LumoraPress\Core\Http\MaintenanceGate;
use LumoraPress\Core\Http\Router;
use LumoraPress\Core\Http\TrustedProxies;
use LumoraPress\Core\Mail\FailureReportingMailer;
use LumoraPress\Core\Mail\NativeMailer;
use LumoraPress\Core\Notifications\NotificationTypes;
use LumoraPress\Core\Http\SiteUrl;
use LumoraPress\Core\Kernel;
use LumoraPress\Core\Menus\MenuManager;
use LumoraPress\Core\Menus\Menus;
use LumoraPress\Core\Plugin\PluginRegistry;
use LumoraPress\Core\PluginManager;
use LumoraPress\Core\PressConfig;
use LumoraPress\Core\Recovery\ExtensionType;
use LumoraPress\Core\Recovery\FatalErrorReporter;
use LumoraPress\Core\Recovery\RecoverySession;
use LumoraPress\Core\Recovery\RecoveryStore;
use LumoraPress\Core\Security\Auth;
use LumoraPress\Core\Security\ContentSecurityPolicy;
use LumoraPress\Core\Security\SecurityHeaders;
use LumoraPress\Core\Security\CspNonce;
use LumoraPress\Core\Security\Csrf;
use LumoraPress\Core\Security\DatabaseSessionHandler;
use LumoraPress\Core\Security\FormHoneypot;
use LumoraPress\Core\Security\FormTiming;
use LumoraPress\Core\Security\LoginThrottle;
use LumoraPress\Core\Security\PasswordResetService;
use LumoraPress\Core\Security\PasswordResetThrottle;
use LumoraPress\Core\Security\RegistrationThrottle;
use LumoraPress\Core\Security\RememberMeService;
use LumoraPress\Core\Security\SecurityLog;
use LumoraPress\Core\Security\SessionManager;
use LumoraPress\Core\Security\TrustedImageOrigins;
use LumoraPress\Core\Shortcodes\ShortcodeManager;
use LumoraPress\Core\Shortcodes\Shortcodes;
use LumoraPress\Core\Theme\ActiveAuth;
use LumoraPress\Core\Theme\ActiveMaintenance;
use LumoraPress\Core\Theme\ActiveCategories;
use LumoraPress\Core\Theme\ActivePages;
use LumoraPress\Core\Theme\ActivePosts;
use LumoraPress\Core\Theme\ActiveTags;
use LumoraPress\Core\Theme\ActiveTheme;
use LumoraPress\Core\Theme\Authors;
use LumoraPress\Core\Theme\FeaturedImages;
use LumoraPress\Core\Theme\FontStylesheets;
use LumoraPress\Core\Theme\FooterAssets;
use LumoraPress\Core\Theme\ScriptQueue;
use LumoraPress\Core\Theme\SearchAssets;
use LumoraPress\Core\Theme\Permalinks;
use LumoraPress\Core\Theme\SiteBranding;
use LumoraPress\Core\Theme\ThemeOptions;
use LumoraPress\Core\Theme\HeaderImageRotation;
use LumoraPress\Core\Theme\ThemeOptionsBridge;
use LumoraPress\Core\Theme\ThemeBoot;
use LumoraPress\Core\Theme\ThemeCompatibility;
use LumoraPress\Core\Theme\ThemeRegistry;
use LumoraPress\Core\Theme\ThemeRenderer;
use LumoraPress\Core\Widgets\CoreWidgets;
use LumoraPress\Core\Widgets\WidgetManager;
use LumoraPress\Core\Widgets\Widgets;
use LumoraPress\Models\Category;
use LumoraPress\Models\Page;
use LumoraPress\Models\Post;
use LumoraPress\Models\Tag;
use LumoraPress\Services\AkismetClient;
use LumoraPress\Services\BlueskyResolverService;
use LumoraPress\Services\CategoryService;
use LumoraPress\Services\CommentModerationService;
use LumoraPress\Services\CommentNotificationService;
use LumoraPress\Services\CommentFollowupService;
use LumoraPress\Services\CommentReactionService;
use LumoraPress\Services\CommentReportService;
use LumoraPress\Services\CommentService;
use LumoraPress\Services\CommentSubscriptionService;
use LumoraPress\Services\ContentImportRegistry;
use LumoraPress\Services\ContentRenderer;
use LumoraPress\Services\EditorPreferenceService;
use LumoraPress\Services\EmbedService;
use LumoraPress\Services\FeedService;
use LumoraPress\Services\FolderGalleryShortcode;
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
use LumoraPress\Services\MediaPlayerShortcode;
use LumoraPress\Services\MediaService;
use LumoraPress\Services\MediaStatsService;
use LumoraPress\Services\MediaUsageChecker;
use LumoraPress\Services\PageService;
use LumoraPress\Services\NotificationEventService;
use LumoraPress\Services\NotificationService;
use LumoraPress\Services\PermalinkService;
use LumoraPress\Services\PluginInstaller;
use LumoraPress\Services\PluginVersionManifest;
use LumoraPress\Services\PostService;
use LumoraPress\Services\RedirectService;
use LumoraPress\Services\RegistrationService;
use LumoraPress\Services\RevisionService;
use LumoraPress\Services\Search\SearchIndex;
use LumoraPress\Services\Search\SearchResultCache;
use LumoraPress\Services\Search\SearchStatistics;
use LumoraPress\Services\Search\SearchVocabulary;
use LumoraPress\Services\SearchService;
use LumoraPress\Services\SettingsPortabilityService;
use LumoraPress\Services\TagService;
use LumoraPress\Services\ThemeFileEditor;
use LumoraPress\Services\ThemeInstaller;
use LumoraPress\Services\ThumbnailService;
use LumoraPress\Services\UpdateBackupService;
use LumoraPress\Services\UpdateChecksumManifest;
use LumoraPress\Services\UpdateManifest;
use LumoraPress\Services\UpdatePackageValidator;
use LumoraPress\Services\UpdateProgress;
use LumoraPress\Services\UpdateService;
use LumoraPress\Services\UserService;

// Returns the composed Kernel; callers are responsible for dispatching it.

if (!defined('LUMORA_ROOT')) {
    define('LUMORA_ROOT', dirname(__DIR__));
}

require LUMORA_ROOT . '/app/Core/Autoloader.php';

$autoloader = new Autoloader();
$autoloader->addNamespace('LumoraPress', LUMORA_ROOT . '/app');
$autoloader->register();

$config = new PressConfig(LUMORA_ROOT . '/config/config.php');
ActiveConfig::set($config);

FormTiming::setSecretKey((string) $config->get('secret_key', ''));
FormHoneypot::setSecretKey((string) $config->get('secret_key', ''));

$errorHandler = new ErrorHandler(LUMORA_ROOT . '/storage/logs', (bool) $config->get('debug', false));
$errorHandler->register();
$errorLogReader = new ErrorLogReader(LUMORA_ROOT . '/storage/logs');

$database = Database::connect(
    host: (string) $config->get('db_host', '127.0.0.1'),
    database: (string) $config->get('db_name', ''),
    username: (string) $config->get('db_user', ''),
    password: (string) $config->get('db_password', ''),
    charset: (string) $config->get('db_charset', 'utf8mb4'),
    port: (int) $config->get('db_port', 3306),
);

$config->bindDatabase($database);
ActiveDatabase::set($database);

$recoveryStore = new RecoveryStore($config);
$fatalErrors = new FatalErrorReporter(
    $recoveryStore,
    LUMORA_ROOT,
    // Built on demand and without the notification wrapper: this runs while the request is failing.
    static function (string $subject, string $body) use ($config): void {
        $to = trim((string) $config->option('admin_email', ''));

        if (filter_var($to, FILTER_VALIDATE_EMAIL) !== false) {
            (new NativeMailer($to))->send($to, $subject, $body);
        }
    },
    // Only the saved address is trusted: a detected one comes from the request's Host header.
    static function (string $token) use ($config): string {
        $siteUrl = rtrim((string) $config->option('site_url', ''), '/');

        return $siteUrl === '' ? '' : $siteUrl . '/admin/login?recovery=' . $token;
    },
);
$errorHandler->setInterceptor($fatalErrors->handleFatal(...));

// Must run before anything reads REMOTE_ADDR or HTTPS (site URL detection, secure
// cookies, throttling), so the rest of the codebase sees the real visitor.
$_SERVER = TrustedProxies::apply($_SERVER, TrustedProxies::parse((string) $config->option('trusted_proxies', '')));

// The "timezone" DB option is only readable after bindDatabase() above,
// so this must run after that call.
date_default_timezone_set((string) $config->option('timezone', $config->get('timezone', 'UTC')));

BasePath::set((string) $config->get('base_path', ''));

// Falls back to live detection for sites installed before the site_url
// option existed.
$detectedSiteUrl = SiteUrl::detect(
    isHttps: !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    host: (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'),
    basePath: BasePath::get(),
);
SiteUrl::set((string) $config->option('site_url', $detectedSiteUrl));

$secureCookies = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

// Read early (normally resolved further down, alongside the other services
// that need it) since DatabaseSessionHandler needs it before session_start().
$tablePrefix = (string) $config->get('table_prefix', 'lp_');

// Empty (the default) means sessions are stored in the database — see
// config.example.php's own comment. An install can request plain session
// files at a given absolute path instead (outside this directory, a
// tmpfs, etc.), the same as before this option meant "the database."
$configuredSessionPath = trim((string) $config->get('session_path', ''));

$sessions = new SessionManager(
    sessionPath: $configuredSessionPath,
    secureCookies: $secureCookies,
    handler: $configuredSessionPath === '' ? new DatabaseSessionHandler($database, $tablePrefix) : null,
    // 0 (the default) leaves the host's own idle timeout alone.
    maxLifetimeSeconds: ((int) $config->option('session_idle_minutes', '0')) > 0
        ? min(43200, max(5, (int) $config->option('session_idle_minutes', '0'))) * 60
        : null,
);
$sessions->start();

$recoverySession = new RecoverySession($recoveryStore);

if (is_string($_GET['recovery'] ?? null)) {
    $recoverySession->acceptLink($_GET['recovery']);
}

$recoveryPaused = $recoverySession->pausesExtensions();

require LUMORA_ROOT . '/include/helpers.php';

$hooks = new HookManager();
Hooks::set($hooks);
require LUMORA_ROOT . '/include/hooks.php';
$config->bindHooks($hooks);

// Set up early: include/theme.php's render_content() helper needs
// ActiveContentRenderer populated before any template can call it.
$content = new ContentRenderer(new MarkdownParser(), new HtmlSanitizer(), $hooks);
ActiveContentRenderer::set($content);

// ContentSecurityPolicy ships same-origin-only by design; any need to
// loosen a directive belongs in a filter here, not in that class.
// jsDelivr serves EasyMDE/TinyMCE/PhotoSwipe and Font Awesome's glyphs
// (script-src, style-src, font-src). style-src also carries a per-request
// nonce for the theme's inline <style> blocks (see CspNonce). Google
// Fonts and Gravatar are added unconditionally since both are always
// used regardless of settings.
$cspNonce = bin2hex(random_bytes(16));
CspNonce::set($cspNonce);

add_filter('csp_directives', static function (array $directives) use ($cspNonce): array {
    $directives['script-src'] .= ' https://cdn.jsdelivr.net';
    $directives['style-src'] .= " https://cdn.jsdelivr.net https://fonts.googleapis.com 'nonce-{$cspNonce}'";
    $directives['font-src'] .= ' https://cdn.jsdelivr.net https://fonts.gstatic.com';
    $directives['img-src'] .= ' https://www.gravatar.com';
    // Plyr fetches its icon sprite at runtime (an XHR, not a <script>/<link>
    // load), so it needs connect-src too — media-player.js points it at
    // this same jsdelivr copy instead of Plyr's own cdn.plyr.io default.
    $directives['connect-src'] = ($directives['connect-src'] ?? "'self'") . ' https://cdn.jsdelivr.net';

    return $directives;
});

// Lets content authors reference an external image host the admin
// explicitly trusts (Settings > Security > Trusted Image Sources) —
// img-src 'self' would otherwise silently block it.
add_filter('csp_directives', static function (array $directives) use ($config): array {
    $validOrigins = TrustedImageOrigins::parse((string) $config->option('trusted_image_origins', ''));

    if ($validOrigins !== []) {
        $directives['img-src'] .= ' ' . implode(' ', $validOrigins);
    }

    return $directives;
});

// A configured CDN serves theme and core scripts, styles, images and fonts, which the
// same-origin-only policy would otherwise block.
CdnRewriter::set((string) $config->option('cdn_url', ''));

if (CdnRewriter::origin() !== '') {
    add_filter('csp_directives', static function (array $directives): array {
        foreach (['script-src', 'style-src', 'img-src', 'font-src'] as $directive) {
            $directives[$directive] = ($directives[$directive] ?? "'self'") . ' ' . CdnRewriter::origin();
        }

        return $directives;
    });
}

// Set up before $plugins->loadActive() so a plugin's top-level file can
// call register_shortcode() directly at load time — unlike CoreWidgets,
// a shortcode needs no other services. A plugin needing database-backed
// choices instead hooks 'register_shortcodes', fired later once Kernel
// exists.
$shortcodes = new ShortcodeManager();
Shortcodes::set($shortcodes);
require LUMORA_ROOT . '/include/shortcodes.php';

$plugins = new PluginManager(LUMORA_ROOT . '/content/plugins', $hooks);
$activePlugins = $config->option('active_plugins', '[]');
$activePlugins = is_string($activePlugins) ? (json_decode($activePlugins, true) ?: []) : (array) $activePlugins;
$plugins->loadActive($activePlugins, $recoveryPaused ? $recoveryStore->failedSlugs(ExtensionType::Plugin) : []);

// A plugin that throws while loading is reported and skipped, so the rest of the site keeps working.
foreach ($plugins->failures() as $failedPlugin => $failure) {
    $errorHandler->logCaught($failure);
    $fatalErrors->report($failure, ['type' => ExtensionType::Plugin, 'slug' => (string) $failedPlugin]);
}

$pluginsPath = LUMORA_ROOT . '/content/plugins';
$pluginRegistry = new PluginRegistry($pluginsPath, BasePath::get() . '/content/plugins', $activePlugins);
$pluginInstaller = new PluginInstaller($pluginsPath, LUMORA_ROOT . '/storage/plugin-installs', $pluginRegistry);

$widgets = new WidgetManager();
Widgets::set($widgets);
require LUMORA_ROOT . '/include/widgets.php';

$menus = new MenuManager();
Menus::set($menus);
require LUMORA_ROOT . '/include/menus.php';

$themesPath = LUMORA_ROOT . '/content/themes';
$themesUrl = BasePath::get() . '/content/themes';
$activeThemeSlug = (string) $config->option('active_theme', 'lumora-classic');

$theme = new ThemeRenderer(
    themesPath: $themesPath,
    themesUrl: $themesUrl,
);

$themeCompatibility = new ThemeCompatibility($themesPath, (string) (require LUMORA_ROOT . '/version.php')['version']);

ActiveTheme::set($theme);
require LUMORA_ROOT . '/include/theme.php';

// Set by the Themes screen once an activation is authorized, so the new theme's
// functions.php is first run in place of the current one rather than beside it.
$pendingTheme = null;

if (isset($_GET['lp_activate_theme']) && is_string($_SESSION[ThemesController::PENDING_THEME_KEY] ?? null)) {
    $pendingTheme = $_SESSION[ThemesController::PENDING_THEME_KEY];
}

$themeBoot = (new ThemeBoot($theme, $themeCompatibility, $hooks, $fatalErrors))->boot(
    $activeThemeSlug,
    $recoveryPaused ? $recoveryStore->failedSlugs(ExtensionType::Theme) : [],
    $pendingTheme,
    BasePath::get() . '/admin/appearance/themes',
);
$activeThemeSlug = $themeBoot->activeSlug;

// Registered after loadFunctions() so a theme's functions.php can hook
// 'register_theme_options' to add fields of its own.
$themeOptions = new ThemeOptions($config, $activeThemeSlug);
$themeOptions->registerStandardOptions();
do_action('register_theme_options', $themeOptions);
ThemeOptionsBridge::set($themeOptions);

$themes = new ThemeRegistry($themesPath, $themesUrl, $activeThemeSlug);
$themeInstaller = new ThemeInstaller($themesPath, $themes, $themeCompatibility);
$themeFileEditor = new ThemeFileEditor($themesPath, LUMORA_ROOT . '/storage/theme-file-backups');

$users = new UserService($database, $tablePrefix, $hooks);
$auth = new Auth($users, $sessions);
$editorPreferences = new EditorPreferenceService($config, $users, $hooks);
ActiveEditorPreference::set($editorPreferences);

// Thresholds are configurable on Settings > Security; fallbacks apply
// to a site that hasn't saved a value yet.
$loginThrottle = new LoginThrottle(
    $database,
    $tablePrefix,
    maxAttempts: max(1, (int) $config->option('login_max_attempts', '5')),
    windowSeconds: max(60, (int) $config->option('login_window_seconds', '900')),
    lockoutSeconds: max(60, (int) $config->option('login_lockout_seconds', '900')),
);
$securityLog = new SecurityLog(
    LUMORA_ROOT . '/storage/logs',
    anonymizeIps: $config->option('comment_ip_anonymization_enabled', '0') === '1',
);
Csrf::setFailureListener(static function (string $action) use ($securityLog): void {
    $securityLog->record(SecurityLog::EVENT_CSRF_FAILURE, (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), $action);
});
$rememberMe = new RememberMeService(
    $database,
    $users,
    $tablePrefix,
    $secureCookies,
    min(365, max(1, (int) $config->option('remember_me_days', '30'))) * 24 * 60 * 60,
);

$passwordResets = new PasswordResetService($database, $tablePrefix);
$passwordResetThrottle = new PasswordResetThrottle($database, $tablePrefix);

// The "From" address for password-reset emails. admin_email is the only
// email address Lumora Press already knows about (set at install time,
// editable on Settings > General) — falls back to a noreply@ address on
// this site's own host when it's never been set.
$adminEmail = trim((string) $config->option('admin_email', ''));
$mailFromAddress = $adminEmail !== ''
    ? $adminEmail
    : 'noreply@' . ((string) (parse_url(home_url(), PHP_URL_HOST) ?: 'localhost'));
$notificationService = new NotificationService($database, $tablePrefix, $hooks);
$notificationEvents = new NotificationEventService($notificationService, $users, $config, static fn (): ?int => $auth->user()?->id);
NotificationTypes::registerCore();

// Every outgoing email goes through this one transport, so wrapping it covers password resets,
// comment alerts, contact forms and sign-up confirmations alike.
$mailer = new FailureReportingMailer(new NativeMailer($mailFromAddress), $notificationEvents->onMailFailed(...));

$media = new MediaService(
    database: $database,
    tablePrefix: $tablePrefix,
    uploadsPath: LUMORA_ROOT . '/content/uploads',
    uploadsUrl: BasePath::get() . '/content/uploads',
    hooks: $hooks,
);

// Themes have no route to PressConfig/MediaService of their own, hence
// the SiteBranding bridge.
$resolveMediaUrl = static function (mixed $optionValue) use ($media): ?string {
    $id = (int) $optionValue;

    if ($id <= 0) {
        return null;
    }

    $item = $media->find($id);

    return $item !== null ? $media->url($item) : null;
};

SiteBranding::set(
    siteName: (string) $config->option('site_name', 'Lumora Press'),
    logoUrl: $resolveMediaUrl($config->option('site_logo_media_id', '')),
    faviconUrl: $resolveMediaUrl($config->option('favicon_media_id', '')),
    customCss: (string) $config->option('custom_css', ''),
    tagline: (string) $config->option('site_tagline', ''),
    metaDescription: (string) $config->option('meta_description', ''),
    defaultOgImageUrl: $resolveMediaUrl($config->option('default_og_image_media_id', '')),
    dateFormat: (string) $config->option('date_format', 'F j, Y'),
    timeFormat: (string) $config->option('time_format', 'g:i a'),
    discourageSearchEngines: ((string) $config->option('discourage_search_engines', '0')) === '1',
);

// The header images live inside ThemeOptions' own per-theme values, not a
// plain PressConfig option, but still need $resolveMediaUrl above to become
// URLs; one is chosen for this page view. A deleted image resolves to null
// and is skipped.
$headerImageUrls = array_values(array_filter(
    array_map(static fn (int $mediaId): ?string => $resolveMediaUrl($mediaId), $themeOptions->headerImageMediaIds()),
    static fn (?string $url): bool => $url !== null,
));
ThemeOptionsBridge::setHeaderImageUrl(HeaderImageRotation::pick($headerImageUrls, $themeOptions->value('header_image_order'), $_SESSION));

$posts = new PostService($database, $tablePrefix, $hooks);
$pages = new PageService($database, $tablePrefix, $hooks);
$revisions = new RevisionService($database, $tablePrefix, $config);
$categories = new CategoryService($database, $tablePrefix, $hooks);
$defaultCategoryId = (int) $config->option('default_category_id', 0);
$categories->setDefaultCategoryId($defaultCategoryId > 0 ? $defaultCategoryId : null);
$tags = new TagService($database, $tablePrefix, $hooks);
$comments = new CommentService($database, $tablePrefix, $hooks);

// Shared bulk-content-creation layer used by both the WXR importer and
// the Dummy Content plugin, avoiding duplicated create() call shapes.
$contentImportRegistry = new ContentImportRegistry($database, $tablePrefix);
$postImporter = new PostImporter($posts, $categories, $tags, $contentImportRegistry);
$pageImporter = new PageImporter($pages, $contentImportRegistry);
$userImporter = new UserImporter($users, $contentImportRegistry);
$mediaImporter = new MediaImporter($media, LUMORA_ROOT . '/content/uploads', $contentImportRegistry);
$commentImporter = new CommentImporter($comments, $contentImportRegistry);
$menuImporter = new MenuImporter($menus, $contentImportRegistry);
$widgetImporter = new WidgetImporter($widgets, $contentImportRegistry);

$redirects = new RedirectService($database, $tablePrefix);
$permalinks = new PermalinkService($config, $categories, $users);

// Auto-embed, registered as a plain add_filter() call here rather than
// the service registering its own hooks in its constructor.
$blueskyResolver = new BlueskyResolverService($database, $tablePrefix);
$embeds = new EmbedService($config, $hooks, $blueskyResolver);
add_filter('content_html', [$embeds, 'render']);
add_filter('csp_directives', [$embeds, 'filterCsp']);

// Bluesky's embed needs an AT-URI/CID that can't be derived from a
// pasted URL by regex, so resolveContent() makes the one deliberate
// outbound request auto-embed otherwise avoids, run once per save
// rather than from render(). Gated on the provider's own toggle.
add_action('post_saved', static function (\LumoraPress\Models\Post $post) use ($blueskyResolver, $embeds): void {
    if ($embeds->providerEnabled('bluesky')) {
        $blueskyResolver->resolveContent($post->content);
    }
});
add_action('page_saved', static function (\LumoraPress\Models\Page $page) use ($blueskyResolver, $embeds): void {
    if ($embeds->providerEnabled('bluesky')) {
        $blueskyResolver->resolveContent($page->content);
    }
});

// Core widget types need the services just constructed above, hence
// registered here rather than alongside widgets.php earlier.
CoreWidgets::register($widgets, $posts, $pages, $categories, $tags, $comments, $users, $content, $media);

// Persisted widget assignments — one JSON option keyed by sidebar id.
$widgetsConfig = json_decode((string) $config->option('widgets_config', '{}'), true);
$widgetsConfig = is_array($widgetsConfig) ? $widgetsConfig : [];
$widgetsConfigDirty = false;

$registeredSidebarIds = [...array_keys($widgets->sidebars()), WidgetManager::INACTIVE_SIDEBAR_ID];

// A sidebar id saved from a previous theme that the active theme no
// longer registers (switched themes, or a theme dropped a sidebar) has
// its widgets moved into the Inactive Widgets bucket rather than
// silently going unloaded and unreachable — the classic-WordPress
// "widgets survive a theme switch, waiting to be reassigned" behavior.
foreach (array_diff(array_keys($widgetsConfig), $registeredSidebarIds) as $orphanedSidebarId) {
    if (is_array($widgetsConfig[$orphanedSidebarId] ?? null)) {
        $widgetsConfig[WidgetManager::INACTIVE_SIDEBAR_ID] ??= [];
        array_push($widgetsConfig[WidgetManager::INACTIVE_SIDEBAR_ID], ...$widgetsConfig[$orphanedSidebarId]);
    }

    unset($widgetsConfig[$orphanedSidebarId]);
    $widgetsConfigDirty = true;
}

// INACTIVE_SIDEBAR_ID is a reserved bucket, not a theme-registered
// sidebar, so it's loaded explicitly alongside the real ones.
foreach ($registeredSidebarIds as $sidebarId) {
    if (isset($widgetsConfig[$sidebarId]) && is_array($widgetsConfig[$sidebarId])) {
        $widgets->setWidgets($sidebarId, $widgetsConfig[$sidebarId]);

        // setWidgets() generates an id in memory for any entry missing
        // one; write it back or the admin Widgets form's embedded id
        // would no longer match on the next request.
        foreach ($widgetsConfig[$sidebarId] as $widget) {
            if (!isset($widget['id'])) {
                $widgetsConfigDirty = true;

                break;
            }
        }

        $widgetsConfig[$sidebarId] = $widgets->widgetsFor($sidebarId);
    }
}

if ($widgetsConfigDirty) {
    $config->setOption('widgets_config', json_encode($widgetsConfig));
}

// Persisted navigation menus, same JSON-option pattern as
// widgets_config: "nav_menus" holds each menu (id => {name, items}),
// "nav_menu_locations" maps location slug to assigned menu id. Loaded
// after register_nav_menu() so every location is already known.
$navMenusConfig = json_decode((string) $config->option('nav_menus', '{}'), true);
$navMenusConfig = is_array($navMenusConfig) ? $navMenusConfig : [];

foreach ($navMenusConfig as $menuId => $menuData) {
    if (!is_array($menuData)) {
        continue;
    }

    $menuId = $menus->createMenu((string) ($menuData['name'] ?? ''), (string) $menuId);
    $menus->setMenuItems($menuId, is_array($menuData['items'] ?? null) ? $menuData['items'] : []);
}

$navMenuLocationsConfig = json_decode((string) $config->option('nav_menu_locations', '{}'), true);
$navMenuLocationsConfig = is_array($navMenuLocationsConfig) ? $navMenuLocationsConfig : [];

foreach ($navMenuLocationsConfig as $locationSlug => $menuId) {
    if (is_string($locationSlug) && is_string($menuId) && array_key_exists($locationSlug, $menus->locations())) {
        $menus->assignMenuToLocation($locationSlug, $menuId);
    }
}

$searchVocabulary = new SearchVocabulary($database, $tablePrefix, $config);
$searchResultCache = new SearchResultCache(LUMORA_ROOT . '/storage/cache/search', $config);
$searchIndex = new SearchIndex($database, $tablePrefix, $config, $searchVocabulary, $searchResultCache, LUMORA_ROOT . '/storage/cache/search-index.lock');
$search = new SearchService(
    $database,
    $tablePrefix,
    $config,
    $content,
    $users,
    $hooks,
    $searchVocabulary,
    new SearchStatistics($database, $tablePrefix, $config),
    $searchIndex,
    $searchResultCache,
);

// Saved search results are only valid until the content or a search
// setting changes; the index's own bookkeeping options don't count.
foreach (['post_saved', 'post_deleted', 'page_saved', 'page_deleted', 'category_saved', 'category_deleted', 'tag_saved', 'tag_deleted'] as $searchCacheAction) {
    add_action($searchCacheAction, static fn () => $searchResultCache->clear());
}
add_action('option_changed', static function (mixed $key = null) use ($searchResultCache): void {
    if (is_string($key) && str_starts_with($key, 'search_') && !str_starts_with($key, 'search_index_')) {
        $searchResultCache->clear();
    }
});

// The scheduled index refresh runs only after a public page has gone out,
// so a visitor never waits on it.
register_shutdown_function(static function () use ($searchIndex): void {
    if (
        PHP_SAPI === 'cli'
        || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
        || !SearchIndex::backgroundRunSupported()
        || !$searchIndex->isDue()
    ) {
        return;
    }

    ignore_user_abort(true);

    while (ob_get_level() > 0) {
        ob_end_flush();
    }

    flush();
    function_exists('fastcgi_finish_request') ? fastcgi_finish_request() : litespeed_finish_request();

    $searchIndex->runIfDue();
});

// Keep the search word list current as public titles and names change;
// words that stop being used are only dropped by a rebuild.
add_action('post_saved', static function (Post $post) use ($searchVocabulary): void {
    if ($post->isPubliclyVisible()) {
        $searchVocabulary->addText($post->title);
    }
});
add_action('page_saved', static function (Page $page) use ($searchVocabulary): void {
    if ($page->isPubliclyVisible()) {
        $searchVocabulary->addText($page->title);
    }
});
add_action('category_saved', static fn (Category $category) => $searchVocabulary->addText($category->name));
add_action('tag_saved', static fn (Tag $tag) => $searchVocabulary->addText($tag->name));
add_action('footer_assets', [new SearchAssets($search, $auth), 'render']);
$akismet = new AkismetClient($config, home_url());
$commentModeration = new CommentModerationService($config, $comments, $users);
$registrationThrottle = new RegistrationThrottle($database, $tablePrefix, $config);
$registration = new RegistrationService($database, $tablePrefix, $config, $users, $mailer, $notificationService, $securityLog, $hooks, $akismet);
$commentNotifications = new CommentNotificationService($config, $mailer, $users);
$folders = new FolderService($database, $tablePrefix);
$mediaUsage = new MediaUsageChecker($posts, $pages, $config, $hooks);
$mediaStats = new MediaStatsService($database, $tablePrefix);
$thumbnails = new ThumbnailService(
    database: $database,
    tablePrefix: $tablePrefix,
    uploadsPath: LUMORA_ROOT . '/content/uploads',
    uploadsUrl: BasePath::get() . '/content/uploads',
    config: $config,
    hooks: $hooks,
    media: $media,
    logDirectory: LUMORA_ROOT . '/storage/logs',
);

// [lumora_folder_gallery] — inserted via the content editor's "Insert
// Folder" button, alongside Insert Image.
$folderGallery = new FolderGalleryShortcode($folders, $media, $thumbnails);
add_filter('content_html', [$folderGallery, 'render']);

// [lumora_audio]/[lumora_video] — inserted via the content editor's
// "Insert Audio"/"Insert Video" buttons, alongside Insert Folder.
$mediaPlayer = new MediaPlayerShortcode($media);
add_filter('content_html', [$mediaPlayer, 'render']);

$feeds = new FeedService($posts, $users, $config, $hooks, $media, $thumbnails, $content, $comments, $pages, $categories, $tags);
$mediaImport = new MediaImportService(
    database: $database,
    tablePrefix: $tablePrefix,
    uploadsPath: LUMORA_ROOT . '/content/uploads',
    media: $media,
    thumbnails: $thumbnails,
    folders: $folders,
);

// Themes have no route of their own to MediaService/ThumbnailService/
// PressConfig, hence the FeaturedImages bridge.
FeaturedImages::set($media, $thumbnails, $config);
require LUMORA_ROOT . '/include/media-functions.php';

// FooterAssets registered on 'footer_assets', same pattern as the Font
// Awesome plugin's 'head_assets' hook.
add_action('footer_assets', [FooterAssets::class, 'render']);

// Enqueued scripts print after core's own, on the same two hooks.
ScriptQueue::configure(
    deferByDefault: $config->option('perf_defer_js', '1') !== '0',
    footerByDefault: $config->option('perf_scripts_in_footer', '1') !== '0',
);
add_action('head_assets', [ScriptQueue::class, 'renderHead']);
add_action('footer_assets', [ScriptQueue::class, 'renderFooter']);

$localFonts = new LocalFontService(
    config: $config,
    fontsPath: LUMORA_ROOT . '/content/uploads/fonts',
    fontsUrl: BasePath::get() . '/content/uploads/fonts',
);
FontStylesheets::configure(
    fonts: $localFonts,
    useLocal: $config->option('perf_font_local', '0') === '1',
    preload: $config->option('perf_font_preload', '1') !== '0',
    display: (string) $config->option('perf_font_display', 'swap'),
);

// Same bridge shape as FeaturedImages above, for the same reason
// (themes have no route to UserService of their own).
Authors::set($users);
require LUMORA_ROOT . '/include/author-functions.php';

// Same bridge shape as Authors/FeaturedImages above. ActivePages backs
// privacy_policy_url(); ActiveCategories backs post_categories();
// ActiveAuth backs edit_post_link()/edit_page_link()'s login check.
Permalinks::set($permalinks);
ActivePages::set($pages);
ActiveCategories::set($categories);
ActiveAuth::set($auth);
require LUMORA_ROOT . '/include/permalink-functions.php';

// A post's own tags, and posts related to it by shared tags — same
// bridge shape as ActiveCategories above, for the same reason (themes
// have no route to TagService/PostService of their own).
ActiveTags::set($tags);
ActivePosts::set($posts);
require LUMORA_ROOT . '/include/taxonomy-functions.php';

// the_content()/the_excerpt() and friends need no bridge of their own —
// pure orchestration over helpers already required above.
require LUMORA_ROOT . '/include/content-display-functions.php';

// Same shape as content-display-functions.php above: pure orchestration
// over Csrf/FormTiming, with values passed in by the theme's comments.php.
require LUMORA_ROOT . '/include/comment-functions.php';

// Search filter form and empty-state template tags — same shape: they
// render from the bundle SiteController::search() hands search.php.
require LUMORA_ROOT . '/include/search-functions.php';

// See core-paths.php's own docblock for what this list is.
//
// Defensive fallback: this file can go missing mid-update, and an
// unconditional `require` would take the whole site down with an opaque
// 500. The hardcoded list below is kept in sync by hand — acceptable
// since it only runs when the real file is already missing.
$corePathsFile = LUMORA_ROOT . '/core-paths.php';
$updateCorePaths = is_file($corePathsFile) ? require $corePathsFile : [
    'app', 'admin', 'assets', 'include', 'install',
    'content/themes/lumora-classic', 'content/plugins/font-awesome', 'content/plugins/dummy-content',
    'content/plugins/wordpress-importer', 'content/plugins/downloads', 'content/plugins/contact-forms',
    'content/plugins/lumora-shield', 'content/plugins/visitor-stats', 'content/plugins/lumora-gallery-shortcodes',
    'content/plugins/emoji-picker', 'content/plugins/lumora-sweep', 'content/plugins/link-directory',
    'content/plugins/site-analytics', 'content/plugins/crossposter', 'content/plugins/page-cache',
    'index.php', 'version.php', '.htaccess', 'README.md', 'LICENSE.md', 'docs', 'core-paths.php',
];

$updateValidator = new UpdatePackageValidator(
    installRoot: LUMORA_ROOT,
    stagingRoot: LUMORA_ROOT . '/storage/updates/staging',
    corePaths: $updateCorePaths,
);

$updateManifest = new UpdateManifest(LUMORA_ROOT);
$updateChecksums = new UpdateChecksumManifest(LUMORA_ROOT);

$updateBackups = new UpdateBackupService(
    database: $database,
    tablePrefix: $tablePrefix,
    installRoot: LUMORA_ROOT,
    backupsPath: LUMORA_ROOT . '/storage/backups',
    corePaths: $updateCorePaths,
    manifest: $updateManifest,
    checksums: $updateChecksums,
);

$updateProgress = new UpdateProgress(LUMORA_ROOT);

$updates = new UpdateService(
    database: $database,
    tablePrefix: $tablePrefix,
    hooks: $hooks,
    validator: $updateValidator,
    backups: $updateBackups,
    installRoot: LUMORA_ROOT,
    migrationsPath: LUMORA_ROOT . '/install/migrations',
    versionFilePath: LUMORA_ROOT . '/version.php',
    stagingRoot: LUMORA_ROOT . '/storage/updates/staging',
    lockFilePath: LUMORA_ROOT . '/storage/updates/update.lock',
    corePaths: $updateCorePaths,
    manifest: $updateManifest,
    configFilePath: LUMORA_ROOT . '/config/config.php',
    config: $config,
    users: $users,
    checksums: $updateChecksums,
    progress: $updateProgress,
    pluginVersions: new PluginVersionManifest(LUMORA_ROOT),
    themeVersions: new PluginVersionManifest(LUMORA_ROOT, 'theme-versions.json'),
);

$githubUpdates = new GitHubReleaseProvider($config, null, null, $hooks);

// Announced from the update check itself, since there is no cron: whichever screen runs the check
// (Dashboard, Updates, Plugins, Themes) tells administrators once per new version.
add_action('update_check_completed', static function (array $release) use ($notificationEvents, $updates): void {
    $notificationEvents->announceUpdates(
        $release,
        $updates->installedVersion(),
        $updates->installedPluginVersions(),
        $updates->installedThemeVersions(),
    );
});
add_action('post_saved', [$notificationEvents, 'onPostSaved']);
add_action('page_saved', [$notificationEvents, 'onPageSaved']);

// Deliberately independent of $githubUpdates above (see
// InstallPingService's docblock) — its own endpoint, its own option
// keys, off by default until an administrator opts in on Settings >
// Privacy.
$appVersion = require LUMORA_ROOT . '/version.php';
$installPing = new InstallPingService($config, (string) $appVersion['version']);

// Staging directory mirrors PluginInstaller's own storage/plugin-installs
// convention above.
$settingsPortability = new SettingsPortabilityService($config, LUMORA_ROOT . '/storage/settings-imports', (string) $appVersion['version']);

// Built-in drivers plus any a plugin registers through the 'cache_drivers'
// filter (plugins are already loaded at this point). The filter result is
// sanitized so a careless plugin can't break the cache screen or drop a
// built-in driver.
$builtInCacheDrivers = ['litespeed' => new LiteSpeedCacheDriver(), 'null' => new NullCacheDriver()];
$cacheDrivers = $builtInCacheDrivers;

foreach ((array) apply_filters('cache_drivers', []) as $driverSlug => $pluginCacheDriver) {
    if ($pluginCacheDriver instanceof CacheDriverInterface && is_string($driverSlug) && preg_match('/^[a-z0-9_-]+$/', $driverSlug) === 1 && !isset($builtInCacheDrivers[$driverSlug])) {
        $cacheDrivers[$driverSlug] = $pluginCacheDriver;
    }
}

// Automatic detection prefers LiteSpeed, then the first plugin driver that
// reports itself available, and otherwise falls back to the inert Null
// driver. Settings > Performance > Cache can force a specific one where detection guesses
// wrong; a forced driver that no longer exists (its plugin was deactivated)
// also falls back to Null rather than breaking the site.
$cacheDriverOverride = (string) $config->option('cache_driver', 'auto');
$cacheDriver = $cacheDrivers[$cacheDriverOverride] ?? (static function () use ($cacheDrivers, $builtInCacheDrivers, $cacheDriverOverride): CacheDriverInterface {
    if ($cacheDriverOverride !== 'auto') {
        return $builtInCacheDrivers['null'];
    }

    foreach ($cacheDrivers as $candidate) {
        if ($candidate->name() !== 'null' && $candidate->isAvailable()) {
            return $candidate;
        }
    }

    return $builtInCacheDrivers['null'];
})();
$cache = new CacheManager($config, $cacheDriver, LUMORA_ROOT, $cacheDrivers);

// Automatic invalidation. Post, page and comment changes go through
// CacheInvalidator, which skips changes no visitor can see. Everything
// else (and every option write) purges the whole cache, since widgets,
// menus and bylines repeat that data on every page.
$cacheInvalidator = new CacheInvalidator($cache, $config);
$hooks->addAction('post_saved', [$cacheInvalidator, 'postSaved']);
$hooks->addAction('page_saved', [$cacheInvalidator, 'pageSaved']);
$hooks->addAction('comment_posted', [$cacheInvalidator, 'commentPosted']);
$hooks->addAction('comment_status_changed', [$cacheInvalidator, 'commentStatusChanged']);

foreach ([
    'post_deleted', 'page_deleted',
    'category_saved', 'category_deleted',
    'tag_saved', 'tag_deleted',
    'comment_deleted',
    'media_saved', 'media_deleted',
    'user_saved', 'user_deleted',
] as $cachePurgeAction) {
    $hooks->addAction($cachePurgeAction, static function () use ($cache): void {
        $cache->purgeAll();
    });
}

$hooks->addAction('option_changed', static function (mixed $key = null) use ($cache): void {
    if (!is_string($key) || !CacheManager::isBookkeepingOption($key)) {
        $cache->purgeAll();
    }
});

// UpdateService::install() empties storage/cache/ itself, but an
// external edge cache (LiteSpeed, via $cacheDriver) also needs purging
// once new code is live — reuses the existing update hook.
$hooks->addAction('lumora_press_after_update', static function (string $fromVersion, string $toVersion, \LumoraPress\Models\UpdateStatus $status) use ($cache): void {
    if ($status === \LumoraPress\Models\UpdateStatus::Success) {
        $cache->purgeAll();
    }
});

$hooks->addAction('lumora_press_after_plugin_update', static function (string $slug, string $fromVersion, string $toVersion, \LumoraPress\Models\UpdateStatus $status) use ($cache): void {
    if ($status === \LumoraPress\Models\UpdateStatus::Success) {
        $cache->purgeAll();
    }
});

$router = new Router();
$maintenance = new MaintenanceGate($config, $auth, $theme, $hooks, $media, $content);
ActiveMaintenance::set($maintenance);

$kernel = new Kernel(
    config: $config,
    database: $database,
    errors: $errorHandler,
    errorLog: $errorLogReader,
    hooks: $hooks,
    plugins: $plugins,
    recoveryStore: $recoveryStore,
    recoverySession: $recoverySession,
    fatalErrors: $fatalErrors,
    themeBoot: $themeBoot,
    theme: $theme,
    widgets: $widgets,
    menus: $menus,
    sessions: $sessions,
    users: $users,
    auth: $auth,
    loginThrottle: $loginThrottle,
    securityLog: $securityLog,
    rememberMe: $rememberMe,
    media: $media,
    posts: $posts,
    pages: $pages,
    categories: $categories,
    tags: $tags,
    comments: $comments,
    feeds: $feeds,
    search: $search,
    updates: $updates,
    updateProgress: $updateProgress,
    githubUpdates: $githubUpdates,
    router: $router,
    maintenance: $maintenance,
    themes: $themes,
    themeInstaller: $themeInstaller,
    themeCompatibility: $themeCompatibility,
    folders: $folders,
    mediaUsage: $mediaUsage,
    thumbnails: $thumbnails,
    mediaImport: $mediaImport,
    content: $content,
    pluginRegistry: $pluginRegistry,
    pluginInstaller: $pluginInstaller,
    revisions: $revisions,
    themeFileEditor: $themeFileEditor,
    mediaStats: $mediaStats,
    cache: $cache,
    redirects: $redirects,
    akismet: $akismet,
    passwordResets: $passwordResets,
    passwordResetThrottle: $passwordResetThrottle,
    mailer: $mailer,
    themeOptions: $themeOptions,
    embeds: $embeds,
    editorPreferences: $editorPreferences,
    commentModeration: $commentModeration,
    permalinks: $permalinks,
    contentImportRegistry: $contentImportRegistry,
    postImporter: $postImporter,
    pageImporter: $pageImporter,
    userImporter: $userImporter,
    mediaImporter: $mediaImporter,
    commentImporter: $commentImporter,
    menuImporter: $menuImporter,
    widgetImporter: $widgetImporter,
    installPing: $installPing,
    shortcodes: $shortcodes,
    settingsPortability: $settingsPortability,
    localFonts: $localFonts,
    registration: $registration,
    registrationThrottle: $registrationThrottle,
);

// See ActiveKernel's own docblock for why this exists — plugin code that
// needs more than one Kernel-wired service from inside a hook callback,
// which only ever runs once a real request is underway, well after this
// line.
ActiveKernel::set($kernel);

$site = new SiteController($theme, $posts, $pages, $categories, $tags, $comments, $auth, $config, $feeds, $search, $media, $mediaStats, $cache, $redirects, $akismet, $users, $commentModeration, $commentNotifications, $permalinks, $securityLog, $thumbnails);

// Thread subscriptions and in-app notifications. Hooked here rather than
// inside SiteController so moderator approvals from the admin, which only
// fire comment_status_changed, are covered by the same code path.
$commentSubscriptions = new CommentSubscriptionService($database, $tablePrefix);
$commentFollowups = new CommentFollowupService($config, $mailer, $comments, $posts, $pages, $users, $commentSubscriptions, $notificationService);
$commentSubscriptionController = new CommentSubscriptionController($commentSubscriptions, $commentFollowups, $posts, $pages, $auth, $site, $commentModeration);

// Subscribing must happen before onCommentPosted() so an immediately
// approved guest comment sends its confirmation email in the same request.
add_action('comment_posted', static function (\LumoraPress\Models\Comment $comment) use ($commentFollowups, $auth): void {
    if (($_POST['comment_subscribe'] ?? '') === '1') {
        $user = $auth->user();
        $subscription = $commentFollowups->subscribeCommenter($comment, $user);

        if ($user === null && $subscription !== null && $subscription['status'] === CommentSubscriptionService::STATUS_PENDING) {
            CommentSubscriptionController::flashSubscribed(
                $comment->pageId !== null ? 'page' : 'post',
                (int) ($comment->pageId ?? $comment->postId),
                $comment->status === \LumoraPress\Models\CommentStatus::Approved,
            );
        }
    }

    $commentFollowups->onCommentPosted($comment);
});
add_action('comment_status_changed', [$commentFollowups, 'onStatusChanged']);

add_filter('comment_form_fields_after', static function (string $html, \LumoraPress\Models\Post|\LumoraPress\Models\Page $content, ?\LumoraPress\Models\User $user, ?int $parentId, string $formId) use ($commentFollowups, $commentSubscriptions): string {
    static $watching = [];

    if (!$commentFollowups->subscriptionsEnabled()) {
        return $html;
    }

    // A signed-in user already watching the thread has nothing to opt into.
    if ($user !== null) {
        $key = ($content instanceof \LumoraPress\Models\Page ? 'page' : 'post') . ':' . $content->id;
        $watching[$key] ??= ($commentSubscriptions->findFor($content instanceof \LumoraPress\Models\Page ? 'page' : 'post', $content->id, $user->email)['status'] ?? null) === CommentSubscriptionService::STATUS_ACTIVE;

        if ($watching[$key]) {
            return $html;
        }
    }

    return $html . comment_subscription_checkbox($formId, $user === null);
});

// Reactions and reporting. comment_list() reaches them through the
// CommentExtras bridge, since theme templates have no route to services.
$commentReactions = new CommentReactionService($database, $tablePrefix, $config, $hooks);
$commentReports = new CommentReportService($database, $tablePrefix, $config);
$commentFormTokenController = new CommentFormTokenController();
$commentInteractionController = new CommentInteractionController($comments, $posts, $pages, $commentReactions, $commentReports, $commentFollowups, $auth, $site);
\LumoraPress\Core\Theme\CommentExtras::set($commentReactions, $commentReports, $commentInteractionController->currentVoterKey(...));

add_action('comment_deleted', static function (int $commentId) use ($commentReactions, $commentReports): void {
    $commentReactions->deleteForComment($commentId);
    $commentReports->dismiss($commentId);
});
// Deleting a post or page removes its comments in bulk, bypassing
// comment_deleted. Both hooks also fire on trash, so these sweeps only
// touch data whose comment or content row is actually gone.
$sweepDeletedContentData = static function () use ($comments, $commentSubscriptions): void {
    $comments->deleteOrphanedCommentData();
    $commentSubscriptions->deleteOrphaned();
};
add_action('post_deleted', $sweepDeletedContentData);
add_action('page_deleted', $sweepDeletedContentData);

add_action('comments_template', static function (array $vars = []) use ($commentSubscriptionController, $cache): void {
    $content = $vars['post'] ?? $vars['page'] ?? null;

    if (!$content instanceof \LumoraPress\Models\Post && !$content instanceof \LumoraPress\Models\Page) {
        return;
    }

    $currentUser = $vars['current_user'] ?? null;
    $state = $commentSubscriptionController->panelState($content, $currentUser instanceof \LumoraPress\Models\User ? $currentUser : null);

    if ($state === null) {
        return;
    }

    // Visitor-specific notices and forms must never be served from a shared page cache.
    if ($state['notice'] !== null || $state['manage'] !== null) {
        $cache->disableCaching();
    }

    comment_subscription_panel($state);
});

// Patterns are derived from PermalinkService, not hardcoded, so a
// configured permalink_structure/category_base/tag_base option changes
// what Router actually matches, not just what the *_permalink()
// functions generate.
$postRoutePattern = $permalinks->postRoutePattern();

$router->get('/', fn (array $params) => $site->home($params));
// Registered ahead of the post route: a custom structure such as
// /%category%/%postname%/ would otherwise claim this two-segment URL.
$router->get('/comment-subscription/{token}', fn (array $params) => $commentSubscriptionController->open($params));
$router->post('/comment-subscription', fn (array $params) => $commentSubscriptionController->update($params));
$router->post('/comment-tokens', fn () => $commentFormTokenController->issue());
$router->post('/comment/{id}/react', fn (array $params) => $commentInteractionController->react($params));
$router->post('/comment/{id}/report', fn (array $params) => $commentInteractionController->report($params));
$router->get($postRoutePattern, fn (array $params) => $site->singlePost($params));
$router->post($postRoutePattern . '/comment', fn (array $params) => $site->submitComment($params));
$router->get($postRoutePattern . '/comments/feed/{format}', fn (array $params) => $site->postCommentsFeed($params));
$router->get($postRoutePattern . '/comments/feed', fn (array $params) => $site->postCommentsFeed($params));
$router->post('/maintenance-preview', static function () use ($maintenance): void {
    $maintenance->handlePreviewRequest($_POST);
});
$router->get('/preview/{id}', fn (array $params) => $site->previewPost($params));
$router->get('/preview-page/{id}', fn (array $params) => $site->previewPage($params));
$router->get('/author/{slug}/feed/{format}', fn (array $params) => $site->authorFeed($params));
$router->get('/author/{slug}/feed', fn (array $params) => $site->authorFeed($params));
$router->get('/author/{slug}', fn (array $params) => $site->author($params));
// categoryRoutePattern() is a greedy "{path*}" match (hierarchical category
// URLs) — the two feed routes below are more specific (both require a
// trailing "/feed" or "/feed/{format}" segment) and so must be registered
// first, or the bare category route would swallow a feed URL itself. See
// PermalinkService::categoryRoutePattern()'s own docblock.
$router->get($permalinks->categoryFeedFormatRoutePattern(), fn (array $params) => $site->categoryFeed($params));
$router->get($permalinks->categoryFeedRoutePattern(), fn (array $params) => $site->categoryFeed($params));
$router->get($permalinks->categoryRoutePattern(), fn (array $params) => $site->category($params));
$router->get($permalinks->tagFeedFormatRoutePattern(), fn (array $params) => $site->tagFeed($params));
$router->get($permalinks->tagFeedRoutePattern(), fn (array $params) => $site->tagFeed($params));
$router->get($permalinks->tagRoutePattern(), fn (array $params) => $site->tag($params));
$router->get('/archive', fn (array $params) => $site->archive($params));
$router->get('/archive/{year}/{month}', fn (array $params) => $site->archiveByMonth($params));
$router->get('/search', fn (array $params) => $site->search($params));
$router->get('/search/suggestions', fn (array $params) => $site->searchSuggestions($params));
$router->get('/search/live', fn (array $params) => $site->searchLive($params));
$router->get('/search/panel', fn (array $params) => $site->searchPanel($params));
$router->post('/search/history/clear', fn (array $params) => $site->clearSearchHistory($params));
/*
 * "/page/{slug}" is now a legacy URL, permanently redirected to the
 * page's real hierarchical URL — see the route table's closing block
 * below, where "/{path*}" (the actual hierarchical Page route) is
 * registered last, after every other route.
 */
$router->get('/page/{slug}', fn (array $params) => $site->legacyPageRedirect($params));
$router->post('/page/{slug}/comment', fn (array $params) => $site->submitPageComment($params));
$router->get('/feed', fn (array $params) => $site->feed($params));
$router->get('/feed/{format}', fn (array $params) => $site->feed($params));
$router->get('/pages/feed', fn (array $params) => $site->pagesFeed($params));
$router->get('/pages/feed/{format}', fn (array $params) => $site->pagesFeed($params));
$router->get('/comments/feed', fn (array $params) => $site->commentsFeed($params));
$router->get('/comments/feed/{format}', fn (array $params) => $site->commentsFeed($params));
// Plugin-registered feed types ('feed_types' filter) — see
// SiteController::customTypeFeed()'s own docblock for the registration shape.
$router->get('/feed/x/{type}', fn (array $params) => $site->customTypeFeed($params));
$router->get('/feed/x/{type}/{format}', fn (array $params) => $site->customTypeFeed($params));
$router->get('/robots.txt', fn (array $params) => $site->robotsTxt($params));
$router->get('/sitemap.xml', fn (array $params) => $site->sitemap($params));
$router->get('/media/{id}/download', fn (array $params) => $site->mediaDownload($params));
$router->get('/media/{id}/view', fn (array $params) => $site->mediaView($params));

// Dedicated submission route, gated on the plugin being active: theme
// templates echo directly rather than buffering, so the shortcode's own
// content_html filter can't safely redirect() a POST from inside
// itself — same reasoning as comment submission's own route above.
if (in_array('contact-forms', $plugins->loaded(), true)) {
    $router->post('/contact-form/{id}/submit', fn (array $params) => (new \LumoraPress\Plugins\ContactForms\ContactFormSubmissionHandler(
        $kernel->database,
        $tablePrefix,
        $kernel->mailer,
        $kernel->akismet,
        $kernel->config,
        new \LumoraPress\Plugins\ContactForms\ContactMessageNotifier(
            new \LumoraPress\Plugins\ContactForms\ContactSubmissionService($kernel->database, $tablePrefix),
            $notificationService,
            $kernel->users,
        ),
    ))->handle($params));
}

$adminHandler = static function (array $params) use ($kernel): void {
    if (isset($params['page'])) {
        $_GET['page'] = $params['page'];
    }

    if (isset($params['subpage'])) {
        $_GET['subpage'] = $params['subpage'];
    }

    require LUMORA_ROOT . '/admin/index.php';
};

$router->get('/admin', $adminHandler);
$router->get('/admin/{page}', $adminHandler);
// Settings/Maintenance are two-level menus (e.g. /admin/settings/general),
// registered as their own pattern rather than teaching Router about
// optional segments — it only matches a fixed number of path parts per
// pattern.
$router->get('/admin/{page}/{subpage}', $adminHandler);
$router->post('/admin', $adminHandler);
$router->post('/admin/{page}', $adminHandler);
$router->post('/admin/{page}/{subpage}', $adminHandler);

// Plugins add their own public endpoints here, ahead of the catch-all page route below.
do_action('register_routes', $router);

// "/{path*}" greedily matches any remaining path, so it must be the
// very last route registered or it would shadow every route above it.
$router->get('/{path*}', fn (array $params) => $site->pageByPath($params));
$router->post('/{path*}/comment', fn (array $params) => $site->submitPageComment($params));

$router->setNotFoundHandler(static fn () => $site->notFound());

// Sent last, after plugins and the theme's functions.php have loaded,
// so any add_filter('csp_directives', ...) they registered is honoured.
SecurityHeaders::send(apply_filters(
    'security_headers',
    SecurityHeaders::headers($secureCookies, ((string) $config->option('hsts_enabled', '0')) === '1'),
));

if ((bool) $config->get('csp_enabled', true)) {
    $cspDirectives = apply_filters('csp_directives', ContentSecurityPolicy::defaultDirectives());
    (new ContentSecurityPolicy($cspDirectives))->send();
}

// Fired after $kernel is fully built so a shortcode field needing
// database-backed choices has services to query — see
// include/shortcodes.php's own docblock.
do_action('register_shortcodes', $shortcodes, $kernel);

do_action('lumora_press_loaded');

return $kernel;