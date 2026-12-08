<?php

declare(strict_types=1);

/**
 * MU WordPress.
 * @wordpress-muplugin
 * Plugin Name: WP Multi Network Plugins
 * Description: Plugin lists for global multisite networks.
 * Version: 0.2.0
 * Requires PHP: 8.4
 * Author: Austin Passy
 * Author URI: https://github.com/thefrosty
 */

use Symfony\Component\HttpFoundation\Request;
use TheFrosty\WpMultiNetworkPlugins\Plugins;

add_action('muplugins_loaded', static function (): void {
    if (!is_multisite()) {
        return;
    }

    // Clear the cache wherever plugins or sites change (admin, WP-CLI, cron, REST), not only in the network admin.
    Plugins::addCacheInvalidationHooks();

    if (is_network_admin()) {
        new Plugins(Request::createFromGlobals())->addHooks();
    }
}, 20);
