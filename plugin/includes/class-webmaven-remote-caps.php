<?php
/**
 * What a call from WPMaven's service may do on the site: a capability limit
 * for the length of the call, a second wall behind the account's role.
 *
 * The signed webhook runs as WPMaven's own account (WebMaven_Service_Account),
 * whose role lists what it may do. While a call runs, WordPress also refuses
 * the account every capability below, whatever its role says and whatever
 * the code path: the site's settings (manage_options),
 * unfiltered HTML, installing, activating, updating, deleting or editing
 * plugins and themes, updating WordPress or its translations, editing files,
 * every user capability, files of any type, import and export, and a
 * network's administration. In WPMaven from WordPress.org, the store's
 * settings too (manage_woocommerce, DROP_WPORG): there a change of them
 * answers REQUIRES_AGENT (check_store_settings), and the owner or WPMaven
 * Agent makes it. map_meta_cap answers do_not_allow, which also
 * holds for a network's super administrators, and user_has_cap drops the
 * primitive capabilities. The limit goes on before the account is set
 * (wp_set_current_user), since WordPress reads the account's capabilities as
 * soon as it is set, and it holds for every action and command of the call,
 * to the end of the request.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-webmaven-edition.php';
require_once __DIR__ . '/class-webmaven-requires-agent.php';

final class WebMaven_Remote_Caps {

    /** Capabilities a call never has, primitive and meta. */
    const DROP = [
        // Plugins and themes: install, activate, update, delete, edit.
        'install_plugins', 'activate_plugins', 'deactivate_plugins', 'update_plugins', 'delete_plugins', 'edit_plugins',
        'resume_plugins', 'activate_plugin', 'deactivate_plugin', 'resume_plugin',
        'install_themes', 'switch_themes', 'update_themes', 'delete_themes', 'edit_themes', 'resume_themes', 'resume_theme',
        // WordPress itself, its translations and its files.
        'update_core', 'update_languages', 'install_languages', 'update_php', 'update_https', 'edit_files',
        // The site's settings and unfiltered HTML (scripts in content). The
        // store's own settings (manage_woocommerce) stay the account's in the
        // single plugin, as a WooCommerce Shop Manager's (DROP_WPORG).
        'manage_options', 'unfiltered_html',
        // Every user capability.
        'list_users', 'create_users', 'add_users', 'edit_users', 'delete_users', 'promote_users', 'remove_users',
        'edit_user', 'delete_user', 'promote_user', 'remove_user',
        // Files of any type, the site's data in and out.
        'unfiltered_upload', 'import', 'export', 'export_others_personal_data', 'erase_others_personal_data',
        // A network of sites.
        'create_sites', 'delete_sites', 'delete_site', 'upgrade_network', 'setup_network',
    ];

    /** Capabilities a call never has in WPMaven from WordPress.org: the store's settings. */
    const DROP_WPORG = ['manage_woocommerce'];

    /** Families of capabilities a call never has. */
    const DROP_PREFIXES = ['install_', 'update_', 'manage_network'];

    /** The two filters the limit adds: hook => this class's callback. */
    const FILTERS = [
        'map_meta_cap' => 'filter_map_meta_cap',
        'user_has_cap' => 'filter_user_has_cap',
    ];

    /** Their priority (last, after every other plugin's) and their number of arguments. */
    const PRIORITY = PHP_INT_MAX;
    const ACCEPTED_ARGS = 4;

    /** @var bool */
    private static $active = false;

    /** Whether WordPress refuses $cap during a call. */
    public static function is_dropped($cap): bool {
        if (!is_string($cap) || $cap === '') {
            return false;
        }
        if (in_array($cap, self::DROP, true)) {
            return true;
        }
        if (in_array($cap, self::DROP_WPORG, true) && !WebMaven_Edition::is_full()) {
            return true;
        }
        foreach (self::DROP_PREFIXES as $prefix) {
            if (strpos($cap, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    /** The limit holds from here to the end of the request. Call it before wp_set_current_user. */
    public static function activate(): void {
        if (self::$active) {
            return;
        }
        self::$active = true;
        if (function_exists('add_filter')) {
            foreach (self::FILTERS as $hook => $method) {
                add_filter($hook, [__CLASS__, $method], self::PRIORITY, self::ACCEPTED_ARGS);
            }
        }
    }

    /** For tests. */
    public static function deactivate(): void {
        self::$active = false;
        if (function_exists('remove_filter')) {
            foreach (self::FILTERS as $hook => $method) {
                remove_filter($hook, [__CLASS__, $method], self::PRIORITY);
            }
        }
    }

    public static function is_active(): bool {
        return self::$active;
    }

    /** The code a handler answers when WPMaven's account may not make the change it was asked for. */
    const NOT_ALLOWED = 'NOT_ALLOWED';

    /**
     * Throws "NOT_ALLOWED: sentence" (the "CODE: sentence" shape the API
     * reads) unless the current user, WPMaven's account during a call, has
     * $cap, on the object $args name when it is a meta capability (edit_post
     * and a post id): the capability WordPress's or WooCommerce's own screen
     * asks for the same change. $what says the change, as "change this
     * page".
     */
    public static function check(string $cap, string $what, ...$args): void {
        if (!function_exists('current_user_can') || current_user_can($cap, ...$args)) {
            return;
        }
        throw new Exception(self::NOT_ALLOWED . ': WPMaven\'s account may not ' . $what . ' on this site (WordPress asks for the ' . $cap . ' capability, which its role does not have).'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
    }

    /**
     * What a change of the store's settings answers in WPMaven from
     * WordPress.org, where WPMaven's account never holds them.
     */
    const STORE_SETTINGS_REFUSAL = 'Changing the store\'s settings needs WPMaven Agent: WPMaven from WordPress.org runs the store\'s products, orders and coupons and never changes its settings. The owner can change them under WooCommerce > Settings, or install WPMaven Agent from their WPMaven dashboard.';

    /**
     * A change of the store's settings: what WooCommerce's settings screens
     * ask (manage_woocommerce). Returns when the current user may. Otherwise
     * WPMaven from WordPress.org throws REQUIRES_AGENT (its account never
     * holds them; on WPMaven Agent's route the same handler runs with the
     * administrator's capabilities), and the single plugin throws
     * NOT_ALLOWED (check()).
     */
    public static function check_store_settings(string $what): void {
        if (!function_exists('current_user_can') || current_user_can('manage_woocommerce')) {
            return;
        }
        if (!WebMaven_Edition::is_full()) {
            throw new WebMaven_Requires_Agent(self::STORE_SETTINGS_REFUSAL); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        self::check('manage_woocommerce', $what);
    }

    /**
     * The words of the privacy policy page are a page's content.
     *
     * WordPress asks for manage_privacy_options (manage_options on one site)
     * on top of the page capabilities to edit the page its privacy setting
     * names (wp_page_for_privacy_policy), and a fresh WordPress names its own
     * "Privacy Policy" draft there. With manage_options dropped, the page a
     * publish writes at that address was refused on every new site
     * (production, 2026-12-08: "WPMaven's account may not change post 3 on
     * this site", and the owner read "Privacy Policy did not reach your
     * site"). Editing that one page asks for the page capabilities only.
     * Which page the setting names, deleting that page and every other
     * setting stay refused.
     */
    private static function is_privacy_page($id): bool {
        if (!is_scalar($id) || (int) $id <= 0 || !function_exists('get_option')) {
            return false;
        }
        return (int) get_option('wp_page_for_privacy_policy', 0) === (int) $id;
    }

    /** map_meta_cap: a dropped capability, asked or needed, is do_not_allow. */
    public static function filter_map_meta_cap($caps, $cap = '', $user_id = 0, $args = []) {
        if (!self::$active) {
            return $caps;
        }
        if (self::is_dropped($cap)) {
            return ['do_not_allow'];
        }
        // WordPress maps manage_privacy_options inside its own check of the
        // privacy page: answered by name here (never held, user_has_cap drops
        // manage_options), so the page's check below can tell it apart.
        if ($cap === 'manage_privacy_options' && array_values((array) $caps) === ['manage_options']) {
            return $caps;
        }
        if (($cap === 'edit_post' || $cap === 'edit_page') && self::is_privacy_page(((array) $args)[0] ?? 0)) {
            $at = array_search('manage_options', (array) $caps, true);
            if ($at !== false) {
                $caps = (array) $caps;
                unset($caps[$at]);
                $caps = array_values($caps);
            }
        }
        foreach ((array) $caps as $needed) {
            if (self::is_dropped($needed)) {
                return ['do_not_allow'];
            }
        }
        return $caps;
    }

    /** user_has_cap: the account holds none of the dropped capabilities. */
    public static function filter_user_has_cap($allcaps, $caps = [], $args = [], $user = null) {
        if (!self::$active || !is_array($allcaps)) {
            return $allcaps;
        }
        foreach (array_keys($allcaps) as $name) {
            if (self::is_dropped($name)) {
                $allcaps[$name] = false;
            }
        }
        foreach ((array) $caps as $name) {
            if (self::is_dropped($name)) {
                $allcaps[$name] = false;
            }
        }
        return $allcaps;
    }
}
