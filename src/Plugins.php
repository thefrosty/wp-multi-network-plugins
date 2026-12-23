<?php

declare(strict_types=1);

namespace TheFrosty\WpMultiNetworkPlugins;

use Symfony\Component\HttpFoundation\Request;
use function __;
use function _n;
use function _x;
use function add_action;
use function add_filter;
use function apply_filters;
use function constant;
use function count;
use function defined;
use function delete_site_transient;
use function esc_attr;
use function esc_html;
use function esc_html__;
use function esc_url;
use function filter_var;
use function get_admin_url;
use function get_blog_option;
use function get_site_transient;
use function get_sites;
use function in_array;
use function is_array;
use function is_network_admin;
use function is_plugin_active_for_network;
use function is_string;
use function md5;
use function printf;
use function sanitize_html_class;
use function sanitize_key;
use function set_site_transient;
use function sprintf;
use function wp_add_inline_script;
use function wp_enqueue_script;
use function wp_kses;
use function wp_register_script;
use const FILTER_VALIDATE_BOOLEAN;
use const WEEK_IN_SECONDS;

/**
 * Class Plugins
 * @package TheFrosty\WpMultiNetworkPlugins
 */
class Plugins
{
    public const string PLUGIN_STATUS_ALL = 'all';
    public const array ALLOWED_PLUGIN_STATUS = [self::PLUGIN_STATUS_ALL, 'active', 'inactive'];
    public const string COLUMN = 'active_sites';
    public const string HANDLE = 'wp-multi-network-plugins';
    public const string QUERY_PLUGIN_STATUS = 'plugin_status';
    public const string SITES_LIST_ID_PREFIX = 'siteslist_';
    public const string TRANSIENT = 'blogs_plugins';
    public const array WP_KSES_ALLOWED_HTML = [
        'br' => [],
        'button' => [
            'aria-controls' => [],
            'aria-expanded' => [],
            'class' => [],
            'data-toggle-id' => [],
            'type' => [],
        ],
        'span' => [
            'aria-hidden' => [],
            'class' => [],
            'style' => [],
        ],
        'ul' => [
            'class' => [],
            'id' => [],
            'style' => [],
        ],
        'li' => [
            'class' => [],
            'title' => [],
        ],
        'a' => [
            'href' => [],
            'title' => [],
        ],
    ];

    /**
     * Hooks that change which plugins are active on which sites, or the sites themselves, and so clear the cache.
     */
    public const array CACHE_INVALIDATION_HOOKS = [
        'update_option_active_plugins',
        'update_option_blogname',
        'wp_initialize_site',
        'wp_uninitialize_site',
        'archive_blog',
        'unarchive_blog',
        'make_delete_blog',
        'make_undelete_blog',
    ];

    /**
     * Value to get sites in the Network.
     * @var int $sites_limit
     */
    private int $sites_limit = 10000;

    /**
     * Member variable to store data about active plugins for each blog.
     * @var array<int, array{blogname: string, archived: bool, deleted: bool, active_plugins: string[]}> $blogs_plugins
     */
    private array $blogs_plugins = [];

    /**
     * Plugins constructor.
     * @param Request $request
     */
    public function __construct(protected readonly Request $request)
    {
        $this->sites_limit = (int)apply_filters('wp_multi_network_sites_limit', $this->sites_limit);
    }

    /**
     * Clears the site transient.
     */
    public static function deleteSiteTransient(): void
    {
        delete_site_transient(self::TRANSIENT);
    }

    /**
     * Clear the cache whenever a site's active plugins change, or a site is added, removed, archived or deleted.
     * Registered in every context (front end, admin, WP-CLI, cron, REST), not only in the network admin.
     */
    public static function addCacheInvalidationHooks(): void
    {
        foreach (self::CACHE_INVALIDATION_HOOKS as $hook) {
            add_action($hook, [self::class, 'deleteSiteTransient'], 10, 0);
        }
    }

    /**
     * Initialize the class.
     */
    public function addHooks(): void
    {
        add_action('load-plugins.php', function (): void {
            if (!$this->isDebug()) {
                return;
            }

            self::deleteSiteTransient();
            add_action('network_admin_notices', [$this, 'noticeAboutClearCache']);
        });
        add_filter('manage_plugins-network_columns', [$this, 'addPluginsColumn']);
        add_action('manage_plugins_custom_column', [$this, 'managePluginsCustomColumn'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'adminEnqueueScripts']);
    }

    /**
     * Print Network Admin Notices to inform, that the transient are deleted.
     */
    public function noticeAboutClearCache(): void
    {
        printf(
            '<div class="notice notice-info is-dismissible"><p>%s</p></div>',
            esc_html__(
                'WP Multi Network: plugin usage information is not cached while WP_DEBUG is true.',
                'wp-multi-network-plugins'
            )
        );
    }

    /**
     * Add in a column header.
     * @param array<string, string> $columns An array of displayed site columns.
     * @return array<string, string>
     */
    public function addPluginsColumn(array $columns): array
    {
        $status = $this->request->query->all()[self::QUERY_PLUGIN_STATUS] ?? self::PLUGIN_STATUS_ALL;
        if (!is_string($status) || !in_array(sanitize_key($status), self::ALLOWED_PLUGIN_STATUS, true)) {
            return $columns;
        }

        $columns[self::COLUMN] = _x('Usage', 'column name', 'wp-multi-network-plugins');

        return $columns;
    }

    /**
     * Get data for each row on each plugin.
     * @param string $column_name Name of the column.
     * @param string $plugin_file Path to the plugin file.
     */
    public function managePluginsCustomColumn(string $column_name, string $plugin_file): void
    {
        if ($column_name !== self::COLUMN) {
            return;
        }

        if (is_plugin_active_for_network($plugin_file)) {
            echo wp_kses($this->noWrap(__('Network Active', 'wp-multi-network-plugins')), self::WP_KSES_ALLOWED_HTML);
            return;
        }

        // Is this plugin active on any sites in this network.
        $active_on_blogs = $this->isPluginActiveOnSites($plugin_file);
        if ($active_on_blogs === []) {
            echo wp_kses($this->noWrap(__('Not Active', 'wp-multi-network-plugins')), self::WP_KSES_ALLOWED_HTML);
            return;
        }

        $active_count = count($active_on_blogs);
        $list_id = self::SITES_LIST_ID_PREFIX . md5($plugin_file);

        $output = sprintf(
            '<button type="button" class="button-link" data-toggle-id="%2$s"' .
            ' aria-controls="%2$s" aria-expanded="false">' .
            '<span class="dashicons dashicons-arrow-right" aria-hidden="true"></span>%1$s</button>',
            esc_html(
                sprintf(
                    // Translators: The placeholder will be replaced by the count of sites there use that plugin.
                    _n('Active on %d site', 'Active on %d sites', $active_count, 'wp-multi-network-plugins'),
                    $active_count
                )
            ),
            esc_attr($list_id)
        );
        $output .= sprintf('<ul id="%s" class="siteslist" style="display:none">', esc_attr($list_id));
        foreach ($active_on_blogs as $site_id => $site) {
            $class = '';
            $hint = '';
            if ($site['archived']) {
                $class = 'site-archived';
                $hint = ', ' . __('Archived', 'wp-multi-network-plugins');
            }
            if ($site['deleted']) {
                $class = 'site-deleted';
                $hint = ', ' . __('Deleted', 'wp-multi-network-plugins');
            }
            $output .= sprintf(
                '<li class="%1$s" title="Blog ID: %2$s"><a href="%3$s">%4$s%5$s</a></li>',
                sanitize_html_class($class),
                esc_attr((string)$site_id),
                esc_url(get_admin_url($site_id, 'plugins.php')),
                esc_html($site['name']),
                esc_html($hint)
            );
        }
        $output .= '</ul>';

        echo wp_kses($output, self::WP_KSES_ALLOWED_HTML);
    }

    /**
     * Enqueue our script(s).
     * @param string $hook_suffix The current admin page.
     */
    public function adminEnqueueScripts(string $hook_suffix): void
    {
        if ($hook_suffix !== 'plugins.php' || !is_network_admin()) {
            return;
        }

        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
        wp_register_script(self::HANDLE, '', args: ['in_footer' => true]);
        wp_enqueue_script(self::HANDLE);
        $script = <<<'SCRIPT'
document.addEventListener('click', function (event) {
  const toggle = event.target.closest('[data-toggle-id]');
  if (!toggle) return;
  const list = document.getElementById(toggle.getAttribute('data-toggle-id'));
  const icon = toggle.firstElementChild;
  if (!list || !icon) return;
  const open = list.style.display === 'none';
  list.style.display = open ? 'block' : 'none';
  toggle.setAttribute('aria-expanded', String(open));
  icon.classList.toggle('dashicons-arrow-right', !open);
  icon.classList.toggle('dashicons-arrow-down', open);
});
SCRIPT;
        wp_add_inline_script(self::HANDLE, $script);
    }

    /**
     * Is plugin active in site(s).
     * @param string $plugin_file The plugin file.
     * @return array<int, array{name: string, archived: bool, deleted: bool}>
     */
    protected function isPluginActiveOnSites(string $plugin_file): array
    {
        $active_in_plugins = [];
        foreach ($this->getSitesPlugins() as $blog_id => $data) {
            if (!in_array($plugin_file, $data['active_plugins'], true)) {
                continue;
            }
            $active_in_plugins[$blog_id] = [
                'name' => $data['blogname'],
                'archived' => $data['archived'],
                'deleted' => $data['deleted'],
            ];
        }

        return $active_in_plugins;
    }

    /**
     * Gets an array of site data including active plugins: from memory, then the site transient, then the database.
     * @param bool $force Skip both caches and rebuild from the database.
     * @return array<int, array{blogname: string, archived: bool, deleted: bool, active_plugins: string[]}>
     */
    protected function getSitesPlugins(bool $force = false): array
    {
        if (!$force && $this->blogs_plugins !== []) {
            return $this->blogs_plugins;
        }

        $cached = $force ? false : get_site_transient(self::TRANSIENT);
        if (is_array($cached)) {
            $this->blogs_plugins = $cached;
            return $this->blogs_plugins;
        }

        $blogs_plugins = [];
        /** @var \WP_Site $blog */
        foreach (get_sites(['number' => $this->sites_limit]) as $blog) {
            $blog_id = (int)$blog->blog_id;
            $plugins = get_blog_option($blog_id, 'active_plugins');
            $blogs_plugins[$blog_id] = [
                'blogname' => (string)$blog->blogname,
                'archived' => (bool)$blog->archived,
                'deleted' => (bool)$blog->deleted,
                'active_plugins' => is_array($plugins) ? $plugins : [],
            ];
        }

        if (!$this->isDebug()) {
            set_site_transient(self::TRANSIENT, $blogs_plugins, WEEK_IN_SECONDS);
        }
        $this->blogs_plugins = $blogs_plugins;

        return $this->blogs_plugins;
    }

    /**
     * Wrap text so it doesn't break across lines.
     * @param string $text The text to wrap.
     */
    private function noWrap(string $text): string
    {
        return sprintf('<span style="white-space:nowrap">%s</span>', esc_html($text));
    }

    /**
     * Is WP_DEBUG enabled or are we filtering debug?
     */
    private function isDebug(): bool
    {
        $debug = (
            defined('WP_DEBUG') &&
            filter_var(constant('WP_DEBUG'), FILTER_VALIDATE_BOOLEAN) === true
        );
        return apply_filters('wp_multi_network_debug', $debug) === true;
    }
}
