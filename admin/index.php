<?php

/**
 * The admin front controller: authenticates the request and dispatches to the matching admin view.
 *
 * @package LumoraPress
 * @subpackage Admin
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

use LumoraPress\Core\Database\Migrator;
use LumoraPress\Core\Security\Csrf;
use LumoraPress\Core\Security\FormHoneypot;
use LumoraPress\Core\Security\FormTiming;
use LumoraPress\Core\Security\SecurityLog;
use LumoraPress\Models\SidebarMode;
use LumoraPress\Models\ThemePreference;
use LumoraPress\Services\AdminSearchService;
use LumoraPress\Services\NotificationService;

/** @var \LumoraPress\Core\Kernel $kernel */
if (!isset($kernel)) {
    http_response_code(403);
    exit('Direct access is not permitted.');
}

// Buffered so a required view can still call header()/http_response_code()
// for its own redirect/403 handling after layout-header.php has echoed.
ob_start();

/*
 * Applied here rather than in bootstrap.php so the public-facing hot path
 * stays free of the extra queries — admin traffic is low-volume. Failures
 * are caught so a broken migration never takes down the whole admin area.
 */
try {
    (new Migrator(
        $kernel->database,
        LUMORA_ROOT . '/install/migrations',
        (string) $kernel->config->get('table_prefix', 'lp_'),
    ))->migrate();
} catch (\Throwable $exception) {
    error_log('[admin] Failed to apply pending migrations: ' . $exception->getMessage());
}

// Shared by every screen where a password is chosen, so the rule is the same on all of them.
$passwordPolicy = new \LumoraPress\Core\Security\PasswordPolicy($kernel->config);

$page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'dashboard';

if ($page === 'login') {
    if ($kernel->auth->check()) {
        header('Location: ' . admin_url());
        exit;
    }

    $rememberedUser = $kernel->rememberMe->attemptFromCookie();

    if ($rememberedUser !== null) {
        $kernel->auth->login($rememberedUser);
        header('Location: ' . admin_url());
        exit;
    }

    $error = null;
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $secondsLocked = $kernel->loginThrottle->secondsUntilUnlocked($clientIp);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $token = $_POST['csrf_token'] ?? null;

        if ($secondsLocked > 0) {
            $error = sprintf(
                'Too many failed login attempts. Please try again in %d minute%s.',
                (int) ceil($secondsLocked / 60),
                ceil($secondsLocked / 60) === 1.0 ? '' : 's',
            );
        } elseif (!Csrf::verify('admin_login', is_string($token) ? $token : null)) {
            $error = 'Your session expired. Please try again.';
        } else {
            $user = $kernel->auth->attempt($username, $password);

            if ($user === null) {
                $kernel->loginThrottle->recordFailure($clientIp, $username === '' ? null : $username);
                $secondsLocked = $kernel->loginThrottle->secondsUntilUnlocked($clientIp);

                // A locked IP can't submit further attempts, so this is
                // always the failure that triggered the lockout.
                if ($secondsLocked > 0) {
                    $kernel->securityLog->record(SecurityLog::EVENT_LOGIN_LOCKOUT, $clientIp, 'locked for ' . (int) ceil($secondsLocked / 60) . ' min');

                    // Only an account that really exists is emailed, and the
                    // visitor's own response is identical either way, so this
                    // can't be used to probe which usernames are valid.
                    $targetUser = $username !== '' ? $kernel->users->findByUsername($username) : null;

                    if ($targetUser !== null && $targetUser->email !== '') {
                        $kernel->mailer->send(
                            $targetUser->email,
                            'Failed login attempts on your Lumora Press account',
                            "There were repeated failed login attempts for your account from the IP address {$clientIp}, and that address has been temporarily blocked from logging in.\n\n"
                            . "If this was you, you can try again in " . (int) ceil($secondsLocked / 60) . " minutes, or use \"Forgot password\" to reset it. If it wasn't, no action is needed, but a strong, unique password is a good idea.",
                        );
                    }
                }

                $error = $secondsLocked > 0
                    ? sprintf(
                        'Too many failed login attempts. Please try again in %d minute%s.',
                        (int) ceil($secondsLocked / 60),
                        ceil($secondsLocked / 60) === 1.0 ? '' : 's',
                    )
                    : 'Invalid username or password.';
            } else {
                $kernel->loginThrottle->clear($clientIp);

                if (($_POST['remember'] ?? '') === '1') {
                    $kernel->rememberMe->rememberUser($user->id);
                }

                header('Location: ' . admin_url());
                exit;
            }
        }
    }

    require __DIR__ . '/views/login.php';

    return;
}

if ($page === 'register' || $page === 'confirm-registration') {
    // Both screens answer as if they don't exist while sign-ups are off, so a site that
    // doesn't offer registration gives a scanner nothing to probe.
    if (!$kernel->registration->isEnabled()) {
        http_response_code(404);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Not Found</title></head><body><h1>Not Found</h1></body></html>';

        return;
    }

    if ($kernel->auth->check()) {
        header('Location: ' . admin_url());
        exit;
    }
}

if ($page === 'register') {
    $registerErrors = [];
    $registerSent = false;
    $registerNotice = null;
    $registerValues = ['username' => '', 'email' => '', 'display_name' => ''];
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $secondsPaused = $kernel->registrationThrottle->secondsPaused();
    $secondsLocked = $kernel->registrationThrottle->secondsUntilIpUnlocked($clientIp);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $token = $_POST['csrf_token'] ?? null;
        $registerValues = [
            'username' => mb_substr(trim((string) ($_POST['username'] ?? '')), 0, 60),
            'email' => mb_substr(trim((string) ($_POST['email'] ?? '')), 0, 191),
            'display_name' => mb_substr(trim((string) ($_POST['display_name'] ?? '')), 0, 100),
        ];

        if (!Csrf::verify('registration', is_string($token) ? $token : null)) {
            $registerErrors[] = 'Your session expired. Please try again.';
        } elseif ($secondsPaused > 0) {
            $registerNotice = 'Sign-ups are paused for a short while. Please try again later.';
        } elseif ($secondsLocked > 0) {
            $kernel->securityLog->record(SecurityLog::EVENT_REGISTRATION_RATE_LIMITED, $clientIp);
            $registerNotice = sprintf('Too many sign-up attempts. Please try again in %d minute%s.', (int) ceil($secondsLocked / 60), ceil($secondsLocked / 60) === 1.0 ? '' : 's');
        } else {
            // Counted before anything else is checked, so probing with bad input costs a
            // bot its allowance just as a real sign-up does.
            $kernel->registrationThrottle->recordAttempt($clientIp, $registerValues['email'] === '' ? null : strtolower($registerValues['email']));

            if ($kernel->registrationThrottle->tripIfFlooded()) {
                $kernel->registration->announcePause($clientIp);
            }

            if ($kernel->registrationThrottle->secondsPaused() > 0) {
                $registerNotice = 'Sign-ups are paused for a short while. Please try again later.';
            } elseif (FormHoneypot::isTripped($_POST)) {
                $kernel->securityLog->record(SecurityLog::EVENT_HONEYPOT, $clientIp, 'sign-up form');
                $registerSent = true;
            } elseif (!FormTiming::verify(is_string($_POST['form_time'] ?? null) ? $_POST['form_time'] : null, is_string($_POST['form_time_hmac'] ?? null) ? $_POST['form_time_hmac'] : null)) {
                $kernel->securityLog->record(SecurityLog::EVENT_TOO_FAST, $clientIp, 'sign-up form');
                $registerSent = true;
            } else {
                $result = $kernel->registration->register(
                    [
                        'username' => $registerValues['username'],
                        'email' => $registerValues['email'],
                        'display_name' => $registerValues['display_name'],
                        'password' => (string) ($_POST['password'] ?? ''),
                        'password_confirm' => (string) ($_POST['password_confirm'] ?? ''),
                        'answer' => (string) ($_POST['registration_answer'] ?? ''),
                    ],
                    $clientIp,
                    (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
                );

                $registerErrors = $result['errors'];
                $registerSent = $result['status'] === \LumoraPress\Services\RegistrationService::RESULT_SENT;
            }
        }
    } elseif ($secondsPaused > 0) {
        $registerNotice = 'Sign-ups are paused for a short while. Please try again later.';
    }

    $registerQuestion = $kernel->registration->question();

    require __DIR__ . '/views/register.php';

    return;
}

if ($page === 'confirm-registration') {
    $confirmToken = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
    $confirmState = $kernel->registration->peek($confirmToken) !== null ? 'ready' : 'invalid';

    if ($confirmState === 'ready' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        // Confirming is a button press, not the act of opening the link, so a mail scanner that
        // follows the link can't confirm the account on someone's behalf.
        if (Csrf::verify('registration_confirm', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
            $outcome = $kernel->registration->confirm($confirmToken);
            $confirmState = $outcome['status'] === \LumoraPress\Services\RegistrationService::CONFIRM_CREATED
                ? 'created'
                : ($outcome['status'] === \LumoraPress\Services\RegistrationService::CONFIRM_AWAITING_APPROVAL ? 'awaiting' : 'invalid');
        }
    }

    require __DIR__ . '/views/confirm-registration.php';

    return;
}

if ($page === 'logout') {
    $kernel->auth->logout();
    $kernel->rememberMe->forgetCurrentCookie();
    header('Location: ' . admin_url('login'));
    exit;
}

if ($page === 'forgot-password') {
    if ($kernel->auth->check()) {
        header('Location: ' . admin_url());
        exit;
    }

    $sent = false;
    $error = null;
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $secondsLocked = $kernel->passwordResetThrottle->secondsUntilUnlocked($clientIp);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $token = $_POST['csrf_token'] ?? null;

        if ($secondsLocked > 0) {
            $error = sprintf(
                'Too many requests. Please try again in %d minute%s.',
                (int) ceil($secondsLocked / 60),
                ceil($secondsLocked / 60) === 1.0 ? '' : 's',
            );
        } elseif (!Csrf::verify('password_reset_request', is_string($token) ? $token : null)) {
            $error = 'Your session expired. Please try again.';
        } else {
            $email = trim((string) ($_POST['email'] ?? ''));

            // Counted regardless of outcome so an attacker can't dodge the
            // IP-wide quota by probing addresses expected not to exist.
            $kernel->passwordResetThrottle->recordAttempt($clientIp, $email === '' ? null : $email);

            // A bot signal here still produces the same generic "sent"
            // response as a real success — never reveal via any signal
            // whether an email is actually registered.
            $isHoneypotFilled = trim((string) ($_POST['reset_website'] ?? '')) !== '';
            $formTime = is_string($_POST['form_time'] ?? null) ? $_POST['form_time'] : null;
            $formTimeHmac = is_string($_POST['form_time_hmac'] ?? null) ? $_POST['form_time_hmac'] : null;

            if (!$isHoneypotFilled && FormTiming::verify($formTime, $formTimeHmac)) {
                if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    $user = $kernel->users->findByEmail($email);

                    if ($user !== null) {
                        // A found account does strictly more work here (DB
                        // insert + mail()) than a not-found one — a known,
                        // accepted timing side-channel.
                        $resetToken = $kernel->passwordResets->issueToken($user->id);

                        if ($resetToken !== null) {
                            // home_url(), not admin_url(): this goes into an
                            // email, with no "current page" to resolve against.
                            $resetUrl = home_url('admin/reset-password') . '?token=' . urlencode($resetToken);
                            $body = "Someone requested a password reset for your Lumora Press account.\n\n"
                                . "Reset your password: {$resetUrl}\n\n"
                                . "This link expires in 1 hour. If you didn't request this, you can safely ignore this email.";

                            $kernel->mailer->send($user->email, 'Reset your Lumora Press password', $body);
                        }
                    }
                }
            }

            $sent = true;
        }
    }

    require __DIR__ . '/views/forgot-password.php';

    return;
}

if ($page === 'reset-password') {
    if ($kernel->auth->check()) {
        header('Location: ' . admin_url());
        exit;
    }

    $token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
    $tokenUserId = $token !== '' ? $kernel->passwordResets->findValidToken($token) : null;
    $error = null;

    if ($tokenUserId !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $csrfToken = $_POST['csrf_token'] ?? null;
        $password = (string) ($_POST['password'] ?? '');
        $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');

        if (!Csrf::verify('password_reset_confirm', is_string($csrfToken) ? $csrfToken : null)) {
            $error = 'Your session expired. Please try again.';
        } elseif ($passwordPolicy->violation($password) !== null) {
            $error = $passwordPolicy->violation($password);
        } elseif ($password !== $passwordConfirm) {
            $error = 'Passwords do not match.';
        } else {
            $confirmedUserId = $kernel->passwordResets->consume($token);

            if ($confirmedUserId === null) {
                $tokenUserId = null;
                $error = 'This link has expired or was already used. Please request a new one.';
            } else {
                $kernel->users->changePassword($confirmedUserId, $password);
                $kernel->passwordResets->invalidateForUser($confirmedUserId);
                // A password change ends other persistent "Remember Me"
                // sessions too, not just the current one.
                $kernel->rememberMe->forgetUserTokens($confirmedUserId);

                header('Location: ' . admin_url('login') . '?reset=success');
                exit;
            }
        }
    }

    require __DIR__ . '/views/reset-password.php';

    return;
}

if (!$kernel->auth->check()) {
    $rememberedUser = $kernel->rememberMe->attemptFromCookie();

    if ($rememberedUser !== null) {
        $kernel->auth->login($rememberedUser);
    } else {
        header('Location: ' . admin_url('login'));
        exit;
    }
}

$currentUser = $kernel->auth->user();

$kernel->recoverySession->signedIn($currentUser->can('manage_options'));

if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && ($_POST['form'] ?? null) === 'exit_recovery_mode'
    && Csrf::verify('exit_recovery_mode', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)
) {
    $kernel->recoverySession->end();
    header('Location: ' . admin_url('dashboard'));
    exit;
}

// Handled before routing so the toggle works identically from every admin
// screen. Redirects back to REQUEST_URI, still unrouted at this point.
if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && ($_POST['form'] ?? null) === 'quick_theme_toggle'
    && Csrf::verify('quick_theme_toggle', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)
) {
    $requestedThemePreference = ThemePreference::tryFrom((string) ($_POST['theme_preference'] ?? ''));

    if ($requestedThemePreference !== null) {
        $kernel->users->updateThemePreference($currentUser->id, $requestedThemePreference);
    }

    header('Location: ' . ($_SERVER['REQUEST_URI'] ?? admin_url('dashboard')));
    exit;
}

// The sidebar toggle saves in the background, so this answers JSON (with a
// fresh single-use token for the next click) instead of redirecting.
if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && ($_POST['form'] ?? null) === 'sidebar_mode_toggle'
) {
    header('Content-Type: application/json; charset=utf-8');

    $requestedSidebarMode = SidebarMode::tryFrom((string) ($_POST['sidebar_mode'] ?? ''));

    if (!Csrf::verify('sidebar_mode_toggle', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'csrf_token' => Csrf::token('sidebar_mode_toggle')]);
        exit;
    }

    if ($requestedSidebarMode === null) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'csrf_token' => Csrf::token('sidebar_mode_toggle')]);
        exit;
    }

    $kernel->users->updateSidebarMode($currentUser->id, $requestedSidebarMode);

    echo json_encode(['ok' => true, 'csrf_token' => Csrf::token('sidebar_mode_toggle')]);
    exit;
}

// Coarse "recently active" signal, stamped once per page load since there's
// no DB-backed session table to derive it from.
$kernel->users->touchLastActive($currentUser->id);

// For plugins that do small, cached housekeeping on admin page loads, since there is no cron.
do_action('admin_loaded', $currentUser);

// maybeSendPing() returns immediately unless enabled and due; wrapped
// defensively so a future change there can't break the admin panel.
try {
    $kernel->installPing->maybeSendPing();
} catch (\Throwable) {
    // Never let this affect the admin page render.
}

$subpage = is_string($_GET['subpage'] ?? null) ? $_GET['subpage'] : null;

// Settings and Maintenance are two-level menus — each has 'children' keyed
// the same way as top-level entries. Everything else stays flat.
// Icons are purely decorative (see layout-header.php's aria-hidden
// treatment), so plain emoji with no icon font/SVG dependency.
// What actually loaded, not what is saved as active: a missing, failed or paused
// plugin must not leave screens behind that need its classes.
$activePlugins = $kernel->plugins->loaded();
// Font Awesome's settings page only appears under Appearance while active,
// avoiding a dead menu entry pointing at an unloaded plugin class.
$fontAwesomeActive = in_array('font-awesome', $activePlugins, true);
// Dummy Content has no menu entry of its own — it's a gated section on the
// always-present Maintenance > Tools screen, computed here for that view's
// require-scope.
$dummyContentActive = in_array('dummy-content', $activePlugins, true);
// Lumora Sweep has no menu entry of its own — it's a gated "Sweep" tab on
// the always-present Maintenance > Tools screen, computed here for that
// view's require-scope, the same as Dummy Content's own gated section above.
$sweepActive = in_array('lumora-sweep', $activePlugins, true);
// WordPress Importer gates only the content of maintenance/import.php; the
// menu entry stays so an admin can find it to activate the plugin.
$wordPressImporterActive = in_array('wordpress-importer', $activePlugins, true);
// Downloads/Contact Forms/Visitor Stats/Gallery Shortcodes each get a real
// top-level menu entry — their admin screens are their entire reason to
// exist, so the whole entry hides while inactive. Lumora Shield has no
// top-level entry of its own (LP-153): its Settings/Logs screens live
// under Settings > Security and Maintenance > Logs instead.
$downloadsActive = in_array('downloads', $activePlugins, true);
$contactFormsActive = in_array('contact-forms', $activePlugins, true);
$visitorStatsActive = in_array('visitor-stats', $activePlugins, true);
$galleryShortcodesActive = in_array('lumora-gallery-shortcodes', $activePlugins, true);
$linkDirectoryActive = in_array('link-directory', $activePlugins, true);
// Settings > Writing is a core screen; this flag only gates the Emoji Picker
// panel on it.
$emojiPickerActive = in_array('emoji-picker', $activePlugins, true);
// Site Analytics adds a gated Analytics child to the core Settings menu.
$siteAnalyticsActive = in_array('site-analytics', $activePlugins, true);
$crosspostActive = in_array('crossposter', $activePlugins, true);

$notifications = new NotificationService($kernel->database, (string) $kernel->config->get('table_prefix', 'lp_'), $kernel->hooks);

$menu = [
    // With Visitor Stats active the Dashboard becomes a section; /dashboard is
    // still the Overview, so every existing link and form post keeps working.
    'dashboard' => $visitorStatsActive ? [
        'label' => 'Dashboard',
        'icon' => '📊',
        'capability' => null,
        'default_child' => 'overview',
        'index_child' => 'overview',
        'children' => [
            'overview' => ['label' => 'Overview', 'icon' => '📊', 'capability' => null, 'view' => 'dashboard.php'],
            'visitor-stats' => ['label' => 'Visitor Stats', 'icon' => '📈', 'capability' => 'manage_options', 'route' => 'visitor-stats/stats'],
        ],
    ] : ['label' => 'Dashboard', 'icon' => '📊', 'capability' => null],
    // Every signed-in role has an inbox; 'count' is shown beside the label.
    'notifications' => ['label' => 'Notifications', 'icon' => '📣', 'capability' => null, 'count' => $notifications->unreadCount($currentUser->id)],
    // Results page for the header search box. Not named 'search' so it can't be mistaken for Settings > Search.
    'admin-search' => ['label' => 'Admin Search', 'icon' => '🔍', 'capability' => null, 'hidden' => true],
    'posts' => [
        'label' => 'Posts',
        'icon' => '📝',
        'capability' => 'edit_posts',
        'default_child' => 'all-posts',
        'children' => [
            'all-posts' => ['label' => 'All Posts', 'icon' => '📋', 'capability' => 'edit_posts'],
            'new' => ['label' => 'New Post', 'icon' => '🆕', 'capability' => 'edit_posts'],
            'categories' => ['label' => 'Categories', 'icon' => '📁', 'capability' => 'edit_posts'],
            'tags' => ['label' => 'Tags', 'icon' => '🏷️', 'capability' => 'edit_posts'],
            'shortcodes' => ['label' => 'Shortcodes', 'icon' => '📖', 'capability' => 'edit_posts'],
        ],
    ],
    'pages' => [
        'label' => 'Pages',
        'icon' => '📄',
        'capability' => 'edit_posts',
        'default_child' => 'all-pages',
        'children' => [
            'all-pages' => ['label' => 'All Pages', 'icon' => '📋', 'capability' => 'edit_posts'],
            'new' => ['label' => 'New Page', 'icon' => '🆕', 'capability' => 'edit_posts'],
        ],
    ],
    'media' => [
        'label' => 'Media Manager',
        'icon' => '🖼️',
        'capability' => 'upload_files',
        'default_child' => 'media',
        'children' => [
            'media' => ['label' => 'Media', 'icon' => '🖼️', 'capability' => 'upload_files', 'tabs' => ['media' => 'Library', 'upload' => 'Upload', 'import' => 'Import from Server']],
            'upload' => ['label' => 'Upload', 'icon' => '⬆️', 'capability' => 'upload_files', 'hidden' => true, 'tab_parent' => 'media'],
            'import' => ['label' => 'Import from Server', 'icon' => '📥', 'capability' => 'upload_files', 'hidden' => true, 'tab_parent' => 'media'],
            'thumbnails' => ['label' => 'Thumbnails', 'icon' => '🔲', 'capability' => 'upload_files'],
        ],
    ],
    // One sidebar section for the three content plugins. It has no routes of
    // its own: each child links to a screen the plugin already serves.
    ...(($downloadsActive || $linkDirectoryActive || $contactFormsActive) ? [
        'content-tools' => [
            'label' => 'Content Tools',
            'icon' => '🗃️',
            'capability' => null,
            'sidebar_only' => true,
            'children' => [
                ...($downloadsActive ? [
                    'downloads-all' => ['label' => 'All Downloads', 'icon' => '📋', 'capability' => 'upload_files', 'route' => 'downloads/all-downloads', 'group' => 'Downloads'],
                    'downloads-add' => ['label' => 'Add New', 'icon' => '🆕', 'capability' => 'upload_files', 'route' => 'downloads/add-new', 'group' => 'Downloads'],
                    'downloads-github' => ['label' => 'Import from GitHub', 'icon' => '🐙', 'capability' => 'upload_files', 'route' => 'downloads/import-github', 'group' => 'Downloads'],
                    'downloads-categories' => ['label' => 'Categories', 'icon' => '📁', 'capability' => 'upload_files', 'route' => 'downloads/categories', 'group' => 'Downloads'],
                    'downloads-export-import' => ['label' => 'Export / Import', 'icon' => '📤', 'capability' => 'manage_options', 'route' => 'downloads/export-import', 'group' => 'Downloads'],
                ] : []),
                ...($linkDirectoryActive ? [
                    'links-all' => ['label' => 'All Links', 'icon' => '📋', 'capability' => 'upload_files', 'route' => 'link-directory/all-links', 'group' => 'Link Directory'],
                    'links-add' => ['label' => 'Add New', 'icon' => '🆕', 'capability' => 'upload_files', 'route' => 'link-directory/add-new', 'group' => 'Link Directory'],
                    'links-categories' => ['label' => 'Categories', 'icon' => '📁', 'capability' => 'upload_files', 'route' => 'link-directory/categories', 'group' => 'Link Directory'],
                    'links-export-import' => ['label' => 'Export / Import', 'icon' => '📤', 'capability' => 'upload_files', 'route' => 'link-directory/export-import', 'group' => 'Link Directory'],
                ] : []),
                ...($contactFormsActive ? [
                    'forms-all' => ['label' => 'All Forms', 'icon' => '📋', 'capability' => 'manage_options', 'route' => 'contact-forms/all-forms', 'group' => 'Contact Forms'],
                    'forms-add' => ['label' => 'Add New', 'icon' => '🆕', 'capability' => 'manage_options', 'route' => 'contact-forms/add-new', 'group' => 'Contact Forms'],
                    'forms-submissions' => ['label' => 'Submissions', 'icon' => '📬', 'capability' => 'manage_options', 'route' => 'contact-forms/submissions', 'group' => 'Contact Forms'],
                    'forms-settings' => ['label' => 'Settings', 'icon' => '⚙️', 'capability' => 'manage_options', 'route' => 'contact-forms/settings', 'group' => 'Contact Forms'],
                ] : []),
            ],
        ],
    ] : []),
    ...($downloadsActive ? [
        'downloads' => [
            'label' => 'Downloads',
            'hidden' => true,
            'icon' => '⬇️',
            'capability' => 'upload_files',
            'default_child' => 'all-downloads',
            'children' => [
                'all-downloads' => ['label' => 'All Downloads', 'icon' => '📋', 'capability' => 'upload_files'],
                'add-new' => ['label' => 'Add New', 'icon' => '🆕', 'capability' => 'upload_files'],
                'import-github' => ['label' => 'Import from GitHub', 'icon' => '🐙', 'capability' => 'upload_files'],
                'categories' => ['label' => 'Categories', 'icon' => '📁', 'capability' => 'upload_files'],
                // An export holds every download, including trashed ones, so it needs an administrator.
                'export-import' => ['label' => 'Export / Import', 'icon' => '📤', 'capability' => 'manage_options'],
            ],
        ],
    ] : []),
    ...($linkDirectoryActive ? [
        'link-directory' => [
            'label' => 'Link Directory',
            'hidden' => true,
            'icon' => '🔗',
            'capability' => 'upload_files',
            'default_child' => 'all-links',
            'children' => [
                'all-links' => ['label' => 'All Links', 'icon' => '📋', 'capability' => 'upload_files'],
                'add-new' => ['label' => 'Add New', 'icon' => '🆕', 'capability' => 'upload_files'],
                'categories' => ['label' => 'Categories', 'icon' => '📁', 'capability' => 'upload_files'],
                'export-import' => ['label' => 'Export / Import', 'icon' => '📤', 'capability' => 'upload_files'],
            ],
        ],
    ] : []),
    ...($contactFormsActive ? [
        'contact-forms' => [
            'label' => 'Contact Forms',
            'hidden' => true,
            'icon' => '✉️',
            'capability' => 'manage_options',
            'default_child' => 'all-forms',
            'children' => [
                'all-forms' => ['label' => 'All Forms', 'icon' => '📋', 'capability' => 'manage_options'],
                'add-new' => ['label' => 'Add New', 'icon' => '🆕', 'capability' => 'manage_options'],
                'submissions' => ['label' => 'Submissions', 'icon' => '📬', 'capability' => 'manage_options'],
                'settings' => ['label' => 'Settings', 'icon' => '⚙️', 'capability' => 'manage_options'],
            ],
        ],
    ] : []),
    ...($visitorStatsActive ? [
        'visitor-stats' => [
            'label' => 'Visitor Stats',
            'hidden' => true,
            'icon' => '📈',
            'capability' => 'manage_options',
            'default_child' => 'stats',
            'children' => [
                'stats' => ['label' => 'Stats', 'icon' => '📈', 'capability' => 'manage_options', 'tabs' => ['stats' => 'Stats', 'settings' => 'Settings']],
                'settings' => ['label' => 'Settings', 'icon' => '⚙️', 'capability' => 'manage_options', 'hidden' => true, 'tab_parent' => 'stats'],
            ],
        ],
    ] : []),
    'comments' => ['label' => 'Comments', 'icon' => '💬', 'capability' => 'moderate_comments'],
    'appearance' => [
        'label' => 'Appearance',
        'icon' => '🎨',
        'capability' => 'manage_themes',
        'default_child' => 'themes',
        'children' => [
            'themes' => ['label' => 'Themes', 'icon' => '🖌️', 'capability' => 'manage_themes'],
            'customize' => ['label' => 'Customize', 'icon' => '🎛️', 'capability' => 'manage_themes'],
            'widgets' => ['label' => 'Widgets', 'icon' => '🧩', 'capability' => 'manage_themes'],
            'menus' => ['label' => 'Menus', 'icon' => '🧭', 'capability' => 'manage_themes'],
            'custom-css' => ['label' => 'Code', 'icon' => '💻', 'capability' => 'manage_themes', 'tabs' => ['custom-css' => 'Custom CSS', 'editor' => 'Theme Editor']],
            'editor' => ['label' => 'Theme Editor', 'icon' => '💻', 'capability' => 'manage_themes', 'hidden' => true, 'tab_parent' => 'custom-css'],
            // Reached from a button on Customize rather than the sidebar.
            'reset' => ['label' => 'Reset Theme Options', 'icon' => '♻️', 'capability' => 'manage_themes', 'hidden' => true, 'tab_parent' => 'customize'],
            ...($fontAwesomeActive ? ['font-awesome' => ['label' => 'Font Awesome', 'icon' => '🅰️', 'capability' => 'manage_themes']] : []),
        ],
    ],
    // LP-154: 🔌 read as small/washed-out next to colorful neighbors like
    // Appearance's 🎨 or Comments' 💬 in the collapsed/icon sidebar (the
    // only place a top-level item's icon is actually shown — see LP-056's
    // note on .lp-admin__nav-icon in admin.css) — 📦 is more visually
    // distinct there and still isn't reused by any other top-level or
    // child entry in this array.
    'plugins' => [
        'label' => 'Plugins',
        'icon' => '📦',
        'capability' => 'manage_plugins',
        'default_child' => 'installed',
        // Served at /plugins itself so every existing link and form POST to
        // that address keeps working instead of being redirected.
        'index_child' => 'installed',
        'children' => [
            'installed' => ['label' => 'Installed Plugins', 'icon' => '📦', 'capability' => 'manage_plugins', 'view' => 'plugins.php'],
            ...($galleryShortcodesActive ? ['lumora-gallery' => ['label' => 'Lumora Gallery', 'icon' => '🖼️', 'capability' => 'manage_options']] : []),
        ],
    ],
    'settings' => [
        'label' => 'Settings',
        // LP-154: no U+FE0F variation selector, unlike every other ⚙️ in
        // this array (still used verbatim for child "Settings" pages
        // elsewhere — this change is this one top-level entry only).
        // U+2699 GEAR defaults to plain-text presentation without it, so
        // it inherits .lp-admin__nav-icon's ordinary text `color` instead
        // of rendering as a fixed-tone color-emoji bitmap immune to CSS —
        // admin.css's collapsed-sidebar override lightens that color for
        // this one icon specifically, since the default muted grey every
        // other icon uses still read as too easy to miss here.
        'icon' => '⚙',
        'capability' => 'manage_options',
        'default_child' => 'general',
        'children' => [
            'general' => ['label' => 'General', 'icon' => '🔧', 'capability' => 'manage_options', 'group' => 'Site'],
            'reading' => ['label' => 'Reading', 'icon' => '📖', 'capability' => 'manage_options', 'group' => 'Site'],
            'writing' => ['label' => 'Writing', 'icon' => '✍️', 'capability' => 'manage_options', 'group' => 'Site'],
            'media' => ['label' => 'Media', 'icon' => '🗂️', 'capability' => 'manage_options', 'group' => 'Site'],
            'embeds' => ['label' => 'Embeds', 'icon' => '▶️', 'capability' => 'manage_options', 'group' => 'Site'],
            'permalinks' => ['label' => 'Permalinks', 'icon' => '🔗', 'capability' => 'manage_options', 'group' => 'Content & URLs'],
            'redirects' => ['label' => 'Redirects', 'icon' => '↪️', 'capability' => 'manage_options', 'group' => 'Content & URLs'],
            'search' => ['label' => 'Search', 'icon' => '🔍', 'capability' => 'manage_options', 'group' => 'Content & URLs'],
            'discussion' => ['label' => 'Discussion', 'icon' => '💬', 'capability' => 'manage_options', 'group' => 'Content & URLs'],
            ...($crosspostActive ? ['crossposter' => ['label' => 'Crossposter', 'icon' => '📣', 'capability' => 'manage_options', 'group' => 'Content & URLs']] : []),
            'registration' => ['label' => 'Registration', 'icon' => '🪪', 'capability' => 'manage_options', 'group' => 'People & Privacy'],
            'privacy' => ['label' => 'Privacy', 'icon' => '🔏', 'capability' => 'manage_options', 'group' => 'People & Privacy'],
            'security' => ['label' => 'Security', 'icon' => '🔒', 'capability' => 'manage_options', 'group' => 'People & Privacy'],
            'performance' => ['label' => 'Performance', 'icon' => '🚀', 'capability' => 'manage_options', 'group' => 'Performance & Traffic'],
            ...($siteAnalyticsActive ? ['analytics' => ['label' => 'Analytics', 'icon' => '📈', 'capability' => 'manage_options', 'group' => 'Performance & Traffic']] : []),
        ],
    ],
    'maintenance' => [
        'label' => 'Maintenance',
        'icon' => '🧰',
        'capability' => 'manage_options',
        'default_child' => 'updates',
        'children' => [
            'updates' => ['label' => 'Updates', 'icon' => '🔔', 'capability' => 'manage_options'],
            'import' => ['label' => 'Import / Export', 'icon' => '📥', 'capability' => 'manage_options', 'tabs' => ['import' => 'Import', 'export' => 'Export']],
            'export' => ['label' => 'Export', 'icon' => '📤', 'capability' => 'manage_options', 'hidden' => true, 'tab_parent' => 'import'],
            'tools' => ['label' => 'Tools', 'icon' => '🪛', 'capability' => 'manage_options'],
            'maintenance-mode' => ['label' => 'Maintenance Mode', 'icon' => '🚧', 'capability' => 'manage_options'],
            'system-information' => ['label' => 'System Information', 'icon' => '🖥️', 'capability' => 'manage_options'],
            'logs' => ['label' => 'Logs', 'icon' => '📋', 'capability' => 'manage_options'],
        ],
    ],
    // The section itself is open to every signed-in role because My Profile
    // is; the user list below it still needs manage_users.
    'users' => [
        'label' => 'Users',
        'icon' => '👥',
        'capability' => null,
        'default_child' => 'all-users',
        'index_child' => 'all-users',
        'children' => [
            'all-users' => ['label' => 'All Users', 'icon' => '👥', 'capability' => 'manage_users', 'view' => 'users.php'],
            'profile' => ['label' => 'My Profile', 'icon' => '🙍', 'capability' => null, 'view' => 'profile.php'],
        ],
    ],
];

/**
 * Lets a plugin make a screen it adds findable from the admin search box. Each entry:
 * ['label' => string, 'route' => 'page/subpage', 'capability' => string|null, 'parent' => string, 'keywords' => string].
 *
 * @var array<int, array<string, mixed>> $adminSearchExtraEntries
 */
$adminSearchExtraEntries = apply_filters('admin_search_entries', [], $currentUser);
$adminSearch = new AdminSearchService($menu, is_array($adminSearchExtraEntries) ? $adminSearchExtraEntries : []);

// Preserves bookmarked/linked URLs from before these were children of
// Maintenance/Posts, when each was a complete page on its own.
$legacyRedirects = [
    'updates' => 'maintenance/updates',
    'tools' => 'maintenance/tools',
    'categories' => 'posts/categories',
    'tags' => 'posts/tags',
    'profile' => 'users/profile',
];

if ($subpage === null && isset($legacyRedirects[$page])) {
    header('Location: ' . admin_url($legacyRedirects[$page]));
    exit;
}

// Preserves bookmarked/linked URLs from before Lumora Shield's own
// top-level menu entry was folded into Settings > Security and
// Maintenance > Logs (LP-153) — unlike $legacyRedirects above, these are
// full page/subpage pairs rather than a bare top-level page rename.
$legacyRouteRedirects = [
    'lumora-shield/settings' => 'settings/security?tab=lumora-shield',
    'lumora-shield/logs' => 'maintenance/logs#enumeration-attempts',
    'settings/cache' => 'settings/performance?tab=cache',
    'settings/maintenance-mode' => 'maintenance/maintenance-mode',
    'lumora-gallery-shortcodes/settings' => 'plugins/lumora-gallery',
    'lumora-gallery-shortcodes/shortcodes' => 'posts/shortcodes?tab=lumora-gallery',
    'media/shortcodes' => 'posts/shortcodes?tab=media',
    'downloads/shortcodes' => 'posts/shortcodes?tab=downloads',
    'link-directory/shortcodes' => 'posts/shortcodes?tab=link-directory',
];

if (isset($legacyRouteRedirects["{$page}/{$subpage}"])) {
    header('Location: ' . admin_url($legacyRouteRedirects["{$page}/{$subpage}"]));
    exit;
}

if (!array_key_exists($page, $menu)) {
    $page = 'dashboard';
}

$menuEntry = $menu[$page];
$breadcrumbs = [['label' => 'Dashboard', 'url' => admin_url('dashboard')]];

// A sidebar-only section has no screen of its own; send the visitor to the
// first screen they are allowed to open.
if (!empty($menuEntry['sidebar_only'])) {
    foreach ($menuEntry['children'] as $sectionChild) {
        if ($sectionChild['capability'] === null || $currentUser->can($sectionChild['capability'])) {
            header('Location: ' . admin_url($sectionChild['route']));
            exit;
        }
    }

    $page = 'dashboard';
    $menuEntry = $menu['dashboard'];
}

if (isset($menuEntry['children'])) {
    if ($subpage === null && isset($menuEntry['index_child'])) {
        $subpage = $menuEntry['index_child'];
    }

    if ($subpage === null || !array_key_exists($subpage, $menuEntry['children'])) {
        header('Location: ' . admin_url("{$page}/{$menuEntry['default_child']}"));
        exit;
    }

    $activeEntry = $menuEntry['children'][$subpage];
    $viewFile = __DIR__ . '/views/' . ($activeEntry['view'] ?? "{$page}/{$subpage}.php");

    // The Dashboard section's Overview is the Dashboard itself, so it needs no extra crumbs.
    if (($activeEntry['view'] ?? null) !== 'dashboard.php') {
        $breadcrumbs[] = ['label' => $menuEntry['label'], 'url' => admin_url("{$page}/{$menuEntry['default_child']}")];
        $breadcrumbs[] = ['label' => $activeEntry['label'], 'url' => null];
    }
} else {
    $activeEntry = $menuEntry;
    $viewFile = __DIR__ . "/views/{$page}.php";

    if ($page !== 'dashboard') {
        $breadcrumbs[] = ['label' => $activeEntry['label'], 'url' => null];
    }
}

$requiredCapability = $activeEntry['capability'];

if ($requiredCapability !== null && !$currentUser->can($requiredCapability)) {
    http_response_code(403);
    require __DIR__ . '/views/forbidden.php';

    return;
}

require __DIR__ . '/views/layout-header.php';

require is_file($viewFile) ? $viewFile : __DIR__ . '/views/placeholder.php';

require __DIR__ . '/views/layout-footer.php';
