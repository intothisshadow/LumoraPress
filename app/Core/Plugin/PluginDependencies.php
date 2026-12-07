<?php

/**
 * Checks plugins' "Requires Plugins:" headers against the set of active plugins.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.4.1
 */

declare(strict_types=1);

namespace LumoraPress\Core\Plugin;

/**
 * Takes the active list as an argument rather than reading PluginInfo::$isActive,
 * which is fixed when the registry is built and goes stale during a bulk action.
 */
final class PluginDependencies
{
    public function __construct(private readonly PluginRegistry $registry)
    {
    }

    /**
     * @param array<int, string> $active
     * @return array<int, string> Required plugin slugs that are not active.
     */
    public function unmet(PluginInfo $plugin, array $active): array
    {
        return array_values(array_diff($plugin->requiresPlugins, $active));
    }

    /**
     * @param array<int, string> $active
     * @return array<int, string> Slugs of active plugins that require $slug.
     */
    public function dependents(string $slug, array $active): array
    {
        $dependents = [];

        foreach ($active as $activeSlug) {
            if ($activeSlug === $slug) {
                continue;
            }

            $info = $this->registry->infoFor($activeSlug);

            if ($info !== null && in_array($slug, $info->requiresPlugins, true)) {
                $dependents[] = $activeSlug;
            }
        }

        return $dependents;
    }

    /**
     * A plugin's name where it is installed, so messages read naturally; the bare
     * slug otherwise, since that is all the header gives.
     *
     * @param array<int, string> $active
     */
    public function label(string $slug, array $active): string
    {
        $info = $this->registry->infoFor($slug);

        if ($info === null) {
            return $slug . ' (not installed)';
        }

        return in_array($slug, $active, true) ? $info->name : $info->name . ' (inactive)';
    }

    /**
     * @param array<int, string> $slugs
     * @param array<int, string> $active
     */
    public function labels(array $slugs, array $active): string
    {
        return implode(', ', array_map(fn (string $slug): string => $this->label($slug, $active), $slugs));
    }
}
