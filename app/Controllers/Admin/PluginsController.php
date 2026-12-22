<?php

/**
 * POST-handling logic for the admin Plugins screen.
 *
 * @package LumoraPress
 * @subpackage Controllers
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.15.0
 */

declare(strict_types=1);

namespace LumoraPress\Controllers\Admin;

use LumoraPress\Core\PluginManager;
use LumoraPress\Core\PressConfig;
use LumoraPress\Core\Plugin\PluginDependencies;
use LumoraPress\Core\Plugin\PluginInfo;
use LumoraPress\Core\Plugin\PluginRegistry;
use LumoraPress\Core\Recovery\ExtensionType;
use LumoraPress\Core\Recovery\FatalErrorReporter;
use LumoraPress\Core\Recovery\RecoveryStore;
use LumoraPress\Core\Security\Csrf;
use LumoraPress\Services\PluginInstaller;
use LumoraPress\Services\PluginUninstaller;
use Throwable;

/**
 * POST-handling logic for the admin Plugins screen, following the same
 * extract-to-controller pattern LP-082 established for Themes/Posts/
 * Pages/Categories (ThemesController et al.). The view stays a thin
 * wrapper: reads $_POST/$_FILES, calls a method here, and turns the
 * returned AdminActionResult into a redirect or an error.
 *
 * The Grid/List view-mode toggle (a pure fire-and-forget JSON sub-action,
 * no redirect/error shape) stays inline in the view, mirroring how
 * CategoriesController leaves the Category Image picker's own JSON query
 * inline — it carries none of the untested branching logic this
 * extraction closes.
 *
 * There is no `active_plugins` column/table — active state is a single
 * JSON-encoded option value, read fresh and rewritten whole by every
 * method that changes it (readActivePlugins()/writeActivePlugins()),
 * exactly like the pre-extraction view's own closures did. Unlike
 * PluginInfo::$isActive (a snapshot fixed when PluginRegistry was built),
 * this stays correct across an activate/deactivate loop within one
 * request — bulkPluginAction() reads once and mutates in memory rather
 * than re-reading per slug.
 */
final class PluginsController
{
    private readonly PluginDependencies $dependencies;

    public function __construct(
        private readonly PluginRegistry $plugins,
        private readonly PluginInstaller $pluginInstaller,
        private readonly PressConfig $config,
        private readonly ?PluginManager $loader = null,
        private readonly ?FatalErrorReporter $reporter = null,
        private readonly ?RecoveryStore $recovery = null,
        private readonly ?PluginUninstaller $uninstaller = null,
    ) {
        $this->dependencies = new PluginDependencies($plugins);
    }

    /**
     * @param array<string, mixed> $post
     */
    public function activatePlugin(array $post, ?string $csrfToken): AdminActionResult
    {
        $origin = is_string($post['origin'] ?? null) ? $post['origin'] : '';
        $slug = trim((string) ($post['slug'] ?? ''));

        if (!Csrf::verify('activate_plugin_' . $origin . '_' . $slug, $csrfToken)) {
            return $this->invalidRequest();
        }

        $target = $this->plugins->infoFor($slug);

        if ($target === null) {
            return AdminActionResult::error('That plugin could not be found.');
        }

        if ($target->isDisabled) {
            return AdminActionResult::error('This plugin cannot be activated: it requires a newer PHP version than this server has.');
        }

        $active = $this->readActivePlugins();

        if (!in_array($slug, $active, true)) {
            $unmet = $this->unmetMessage($target, $active);

            if ($unmet !== null) {
                return AdminActionResult::error($unmet);
            }

            $failure = $this->testLoad($slug);

            if ($failure !== null) {
                return AdminActionResult::error($this->activationFailedMessage($target->name, $failure));
            }

            $active[] = $slug;
            $this->writeActivePlugins($active);
        }

        return AdminActionResult::redirect(admin_url('plugins') . '?activated=1');
    }

    /**
     * @param array<string, mixed> $post
     */
    public function deactivatePlugin(array $post, ?string $csrfToken): AdminActionResult
    {
        $origin = is_string($post['origin'] ?? null) ? $post['origin'] : '';
        $slug = trim((string) ($post['slug'] ?? ''));

        if (!Csrf::verify('deactivate_plugin_' . $origin . '_' . $slug, $csrfToken)) {
            return $this->invalidRequest();
        }

        $active = $this->readActivePlugins();
        $dependents = $this->dependencies->dependents($slug, $active);

        if (in_array($slug, $active, true) && $dependents !== []) {
            return AdminActionResult::error(sprintf(
                '"%s" was not deactivated because %s %s on it. Deactivate %s first.',
                $this->plugins->infoFor($slug)->name ?? $slug,
                $this->dependencies->labels($dependents, $active),
                count($dependents) === 1 ? 'depends' : 'depend',
                count($dependents) === 1 ? 'that plugin' : 'those plugins',
            ));
        }

        $active = array_values(array_filter($active, static fn (string $s): bool => $s !== $slug));
        $this->writeActivePlugins($active);
        $this->recovery?->clear(ExtensionType::Plugin, $slug);

        return AdminActionResult::redirect(admin_url('plugins') . '?deactivated=1');
    }

    /**
     * @param array<string, mixed> $post
     */
    public function deletePlugin(array $post, ?string $csrfToken): AdminActionResult
    {
        $origin = is_string($post['origin'] ?? null) ? $post['origin'] : '';
        $slug = trim((string) ($post['slug'] ?? ''));

        if (!Csrf::verify('delete_plugin_' . $origin . '_' . $slug, $csrfToken)) {
            return $this->invalidRequest();
        }

        $target = $this->plugins->infoFor($slug);

        if ($target === null) {
            return AdminActionResult::error('That plugin could not be found.');
        }

        if ($target->isActive) {
            return AdminActionResult::error('The plugin must be deactivated before it can be deleted.');
        }

        if ($this->uninstaller?->hasRoutine($slug) === true) {
            return $this->askAboutData([$slug]);
        }

        try {
            $this->pluginInstaller->delete($slug);
        } catch (Throwable $exception) {
            return AdminActionResult::error($exception->getMessage());
        }

        $this->recovery?->clear(ExtensionType::Plugin, $slug);

        return AdminActionResult::redirect(admin_url('plugins') . '?deleted=1');
    }

    /**
     * @param array<string, mixed> $post
     */
    public function bulkPluginAction(array $post, ?string $csrfToken): AdminActionResult
    {
        if (!Csrf::verify('bulk_plugin_action', $csrfToken)) {
            return $this->invalidRequest();
        }

        $bulkAction = is_string($post['bulk_action'] ?? null) ? $post['bulk_action'] : '';
        $slugs = array_values(array_unique(array_map('strval', (array) ($post['plugin_slugs'] ?? []))));

        if (!in_array($bulkAction, ['activate', 'deactivate', 'delete'], true)) {
            return AdminActionResult::error('Choose a bulk action to apply.');
        }

        if ($slugs === []) {
            return AdminActionResult::error('Select at least one plugin.');
        }

        return match ($bulkAction) {
            'activate' => $this->bulkActivate($slugs),
            'deactivate' => $this->bulkDeactivate($slugs),
            default => $this->bulkDelete($slugs),
        };
    }

    /**
     * @param array<string, mixed> $files
     */
    public function installPlugin(array $files, ?string $csrfToken): AdminActionResult
    {
        if (!Csrf::verify('install_plugin', $csrfToken)) {
            return $this->invalidRequest();
        }

        if (!isset($files['plugin_zip']) || $files['plugin_zip']['error'] === UPLOAD_ERR_NO_FILE) {
            return AdminActionResult::error('Please choose a ZIP file to upload.');
        }

        if ($files['plugin_zip']['error'] !== UPLOAD_ERR_OK) {
            return AdminActionResult::error('The file upload failed. Please try again.');
        }

        try {
            $token = $this->pluginInstaller->stage($files['plugin_zip']['tmp_name']);
        } catch (Throwable $exception) {
            return AdminActionResult::error($exception->getMessage());
        }

        return AdminActionResult::redirect(admin_url('plugins') . '?pending=' . urlencode($token));
    }

    /**
     * Stages a ZIP meant to update one installed plugin, then hands off to the same review
     * screen as Add Plugin, which shows both versions before anything is changed.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     */
    public function updatePlugin(array $post, array $files, ?string $csrfToken): AdminActionResult
    {
        $slug = trim((string) ($post['slug'] ?? ''));

        if (!Csrf::verify('update_plugin_' . $slug, $csrfToken)) {
            return $this->invalidRequest();
        }

        if ($this->plugins->infoFor($slug) === null) {
            return AdminActionResult::error('That plugin could not be found.');
        }

        if (!isset($files['plugin_zip']) || $files['plugin_zip']['error'] === UPLOAD_ERR_NO_FILE) {
            return AdminActionResult::error('Please choose a ZIP file to upload.');
        }

        if ($files['plugin_zip']['error'] !== UPLOAD_ERR_OK) {
            return AdminActionResult::error('The file upload failed. Please try again.');
        }

        try {
            $token = $this->pluginInstaller->stageUpdate($files['plugin_zip']['tmp_name'], $slug);
        } catch (Throwable $exception) {
            return AdminActionResult::error($exception->getMessage());
        }

        return AdminActionResult::redirect(admin_url('plugins') . '?pending=' . urlencode($token) . '&update=' . urlencode($slug));
    }

    /**
     * @param array<string, mixed> $post
     */
    public function confirmInstallPlugin(array $post, ?string $csrfToken): AdminActionResult
    {
        if (!Csrf::verify('confirm_install_plugin', $csrfToken)) {
            return $this->invalidRequest();
        }

        $token = (string) ($post['token'] ?? '');
        $replace = ($post['replace'] ?? '') === '1';
        $updateSlug = is_string($post['update_slug'] ?? null) && $post['update_slug'] !== '' ? $post['update_slug'] : null;

        try {
            $installed = $this->pluginInstaller->finalize($token, $replace, $updateSlug);
        } catch (Throwable $exception) {
            return AdminActionResult::error($exception->getMessage());
        }

        if ($updateSlug !== null) {
            return AdminActionResult::redirect(admin_url('plugins') . '?zip_updated=' . urlencode($installed->name));
        }

        if (($post['activate_now'] ?? '') === '1' && !$installed->isDisabled) {
            $active = $this->readActivePlugins();

            if (!in_array($installed->slug, $active, true)) {
                $unmet = $this->unmetMessage($installed, $active);

                if ($unmet !== null) {
                    return AdminActionResult::error('The plugin was installed. ' . $unmet);
                }

                $failure = $this->testLoad($installed->slug);

                if ($failure !== null) {
                    return AdminActionResult::error('The plugin was installed. ' . $this->activationFailedMessage($installed->name, $failure));
                }

                $active[] = $installed->slug;
                $this->writeActivePlugins($active);
            }
        }

        return AdminActionResult::redirect(admin_url('plugins') . '?installed=' . urlencode($installed->name));
    }

    /**
     * @param array<string, mixed> $post
     */
    public function cancelInstallPlugin(array $post, ?string $csrfToken): AdminActionResult
    {
        if (!Csrf::verify('cancel_install_plugin', $csrfToken)) {
            return $this->invalidRequest();
        }

        $token = (string) ($post['token'] ?? '');
        $this->pluginInstaller->discardStaged($token);

        return AdminActionResult::redirect(admin_url('plugins'));
    }

    /**
     * The delete confirmation for plugins that can also remove their data. Data
     * goes only for the plugins ticked in delete_data.
     *
     * @param array<string, mixed> $post
     */
    public function confirmDeletePlugins(array $post, ?string $csrfToken): AdminActionResult
    {
        if (!Csrf::verify('confirm_delete_plugins', $csrfToken)) {
            return $this->invalidRequest();
        }

        $slugs = array_values(array_unique(array_map('strval', (array) ($post['slugs'] ?? []))));
        $withData = array_map('strval', (array) ($post['delete_data'] ?? []));
        $deletedCount = 0;
        $errors = [];

        foreach ($slugs as $slug) {
            $target = $this->plugins->infoFor($slug);

            if ($target === null || in_array($slug, $this->readActivePlugins(), true)) {
                $errors[] = sprintf('"%s" was not deleted: it is active or no longer installed.', $slug);

                continue;
            }

            // The files stay if the data can't be removed, so it can be tried again.
            if (in_array($slug, $withData, true) && $this->uninstaller?->run($slug) !== true) {
                $errors[] = sprintf('The data for "%s" could not be removed, so the plugin was kept. Details are in the error log.', $target->name);

                continue;
            }

            try {
                $this->pluginInstaller->delete($slug);
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();

                continue;
            }

            $this->recovery?->clear(ExtensionType::Plugin, $slug);
            $deletedCount++;
        }

        if ($errors !== []) {
            return AdminActionResult::error(implode(' ', $errors));
        }

        return AdminActionResult::redirect(admin_url('plugins') . ($deletedCount === 1 ? '?deleted=1' : '?bulk_deleted=' . $deletedCount . '&bulk_skipped=0'));
    }

    /**
     * @param array<int, string> $slugs
     */
    private function askAboutData(array $slugs): AdminActionResult
    {
        return AdminActionResult::redirect(admin_url('plugins') . '?confirm_delete=' . urlencode(implode(',', $slugs)));
    }

    /**
     * Forgets a recorded failure so recovery mode stops pausing the plugin.
     *
     * @param array<string, mixed> $post
     */
    public function resumePlugin(array $post, ?string $csrfToken): AdminActionResult
    {
        $slug = trim((string) ($post['slug'] ?? ''));

        if (!Csrf::verify('resume_plugin_' . $slug, $csrfToken)) {
            return $this->invalidRequest();
        }

        $this->recovery?->clear(ExtensionType::Plugin, $slug);

        return AdminActionResult::redirect(admin_url('plugins') . '?resumed=1');
    }

    /**
     * Deactivates active plugins whose main file no longer exists and returns
     * their slugs. Only ever called for an administrator on the Plugins screen,
     * so a passing filesystem problem during a visit changes nothing.
     *
     * @return array<int, string>
     */
    public function deactivateMissingPlugins(): array
    {
        if ($this->loader === null) {
            return [];
        }

        $active = $this->readActivePlugins();
        $missing = array_values(array_filter($active, $this->loader->isMissing(...)));

        if ($missing !== []) {
            $this->writeActivePlugins(array_values(array_diff($active, $missing)));

            foreach ($missing as $slug) {
                $this->recovery?->clear(ExtensionType::Plugin, $slug);
            }
        }

        return $missing;
    }

    /**
     * Loads a plugin before it is saved as active. A catchable error is returned;
     * one PHP can't recover from ends the request with the plugin still inactive.
     */
    private function testLoad(string $slug): ?string
    {
        if ($this->loader === null) {
            return null;
        }

        $this->reporter?->beginActivation(admin_url('plugins'));

        try {
            $loaded = $this->loader->load($slug);
        } finally {
            $this->reporter?->endActivation();
        }

        if ($loaded) {
            $this->recovery?->clear(ExtensionType::Plugin, $slug);

            return null;
        }

        $failure = $this->loader->failures()[$slug] ?? null;

        if ($failure === null) {
            return 'Its main file is missing.';
        }

        return $this->reporter?->describe($failure) ?? $failure->getMessage();
    }

    private function activationFailedMessage(string $name, string $reason): string
    {
        return sprintf('"%s" was not activated because it caused a fatal error: %s', $name, $reason);
    }

    /**
     * @param array<int, string> $active
     */
    private function unmetMessage(PluginInfo $plugin, array $active): ?string
    {
        $unmet = $this->dependencies->unmet($plugin, $active);

        if ($unmet === []) {
            return null;
        }

        $anyMissing = array_filter($unmet, fn (string $slug): bool => $this->plugins->infoFor($slug) === null) !== [];

        return sprintf(
            '"%s" was not activated because it needs %s. %s %s first.',
            $plugin->name,
            $this->dependencies->labels($unmet, $active),
            $anyMissing ? 'Install and activate' : 'Activate',
            count($unmet) === 1 ? 'that plugin' : 'those plugins',
        );
    }

    /**
     * Repeats passes over the selection so a plugin and the plugin it requires
     * can be activated together, whatever order they were ticked in.
     *
     * @param array<int, string> $slugs
     */
    private function bulkActivate(array $slugs): AdminActionResult
    {
        $active = $this->readActivePlugins();
        $activatedCount = 0;
        $skippedCount = 0;
        $waiting = $slugs;

        do {
            $progress = false;

            foreach ($waiting as $index => $slug) {
                $target = $this->plugins->infoFor($slug);

                if ($target !== null && !$target->isDisabled && !in_array($slug, $active, true) && $this->dependencies->unmet($target, $active) !== []) {
                    continue;
                }

                unset($waiting[$index]);
                $progress = true;

                if ($target === null || $target->isDisabled || in_array($slug, $active, true) || $this->testLoad($slug) !== null) {
                    $skippedCount++;

                    continue;
                }

                // Saved one at a time, so a later plugin that ends the request can't undo these.
                $active[] = $slug;
                $this->writeActivePlugins($active);
                $activatedCount++;
            }
        } while ($progress && $waiting !== []);

        $skippedCount += count($waiting);

        return AdminActionResult::redirect(admin_url('plugins') . '?bulk_activated=' . $activatedCount . '&bulk_activate_skipped=' . $skippedCount);
    }

    /**
     * A plugin is deactivated only if every active plugin that depends on it is
     * being deactivated in the same action.
     *
     * @param array<int, string> $slugs
     */
    private function bulkDeactivate(array $slugs): AdminActionResult
    {
        $active = $this->readActivePlugins();
        $selected = array_values(array_intersect($slugs, $active));
        $skippedCount = count($slugs) - count($selected);

        do {
            $kept = array_values(array_filter(
                $selected,
                fn (string $slug): bool => array_diff($this->dependencies->dependents($slug, $active), $selected) === [],
            ));
            $changed = count($kept) !== count($selected);
            $selected = $kept;
        } while ($changed);

        $skippedCount += count(array_intersect($slugs, $active)) - count($selected);
        $deactivatedCount = count($selected);

        foreach ($selected as $slug) {
            $this->recovery?->clear(ExtensionType::Plugin, $slug);
        }

        $active = array_values(array_diff($active, $selected));
        $this->writeActivePlugins($active);

        return AdminActionResult::redirect(admin_url('plugins') . '?bulk_deactivated=' . $deactivatedCount . '&bulk_deactivate_skipped=' . $skippedCount);
    }

    /**
     * @param array<int, string> $slugs
     */
    private function bulkDelete(array $slugs): AdminActionResult
    {
        $deletable = array_values(array_filter($slugs, function (string $slug): bool {
            $target = $this->plugins->infoFor($slug);

            return $target !== null && !$target->isActive;
        }));

        foreach ($deletable as $slug) {
            if ($this->uninstaller?->hasRoutine($slug) === true) {
                return $this->askAboutData($deletable);
            }
        }

        $deletedCount = 0;
        $skippedCount = 0;

        foreach ($slugs as $slug) {
            $target = $this->plugins->infoFor($slug);

            if ($target === null || $target->isActive) {
                $skippedCount++;

                continue;
            }

            try {
                $this->pluginInstaller->delete($slug);
                $this->recovery?->clear(ExtensionType::Plugin, $slug);
                $deletedCount++;
            } catch (Throwable) {
                $skippedCount++;
            }
        }

        return AdminActionResult::redirect(admin_url('plugins') . '?bulk_deleted=' . $deletedCount . '&bulk_skipped=' . $skippedCount);
    }

    /**
     * @return array<int, string>
     */
    private function readActivePlugins(): array
    {
        $value = $this->config->option('active_plugins', '[]');
        $decoded = is_string($value) ? (json_decode($value, true) ?: []) : (array) $value;

        return array_values(array_map('strval', $decoded));
    }

    /**
     * @param array<int, string> $slugs
     */
    private function writeActivePlugins(array $slugs): void
    {
        $before = $this->readActivePlugins();

        $this->config->setOption('active_plugins', json_encode(array_values($slugs)));

        // A plugin being activated isn't loaded yet, so only deactivation reaches its own listener.
        foreach (array_diff($before, $slugs) as $slug) {
            do_action('plugin_deactivated', $slug);
        }

        foreach (array_diff($slugs, $before) as $slug) {
            do_action('plugin_activated', $slug);
        }
    }

    /**
     * A failed CSRF check gets an actual error message rather than
     * silently falling through to a normal re-render — the one behavior
     * change from the pre-extraction view, matching ThemesController's
     * own precedent (see its docblock).
     */
    private function invalidRequest(): AdminActionResult
    {
        return AdminActionResult::error('Your session expired or the request could not be verified. Please try again.');
    }
}
