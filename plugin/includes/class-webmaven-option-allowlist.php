<?php
/**
 * The options WPMaven from WordPress.org may change: a short fixed list of
 * WordPress's settings (the site's title, tagline, icon, homepage and posts
 * page, language, time zone, date and time formats and first day of the
 * week), the store's named settings, and WPMaven's own content options (the
 * business details, the structured data). Every option command asks this one
 * list: update_option, delete_option and batch_update_options alike.
 *
 * Every other setting answers REQUIRES_AGENT: WordPress's other settings
 * (reading, discussion, media, search engine visibility, the addresses), any
 * other WooCommerce option (a payment gateway's settings, the store's coming
 * soon mode), a theme's whole Customizer array (theme_mods_*, which some
 * themes use to hold scripts) and another plugin's options, which can hold
 * code. The lists are fixed; the protected options (WebMaven_Self_Protect)
 * stay refused first. Each change also asks the capability its screen asks
 * (capability()).
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-webmaven-requires-agent.php';

final class WebMaven_Option_Allowlist {

    /**
     * WordPress's own settings a call may change: the site's identity, its
     * homepage and posts page, its language, time zone and date and time
     * formats. Names in lowercase, as allows() compares them (WPLANG too).
     */
    const CORE = [
        'blogname', 'blogdescription', 'site_icon',
        'show_on_front', 'page_on_front', 'page_for_posts',
        'wplang', 'timezone_string', 'gmt_offset', 'date_format', 'time_format', 'start_of_week',
    ];

    /**
     * The store's named settings: the ones its Store settings screen changes
     * (WebMaven_Cap_Store_Settings), and the two privacy texts the site's
     * language follows. The store currency is never one of them: only the
     * Store currency setting changes it.
     */
    const STORE = [
        'woocommerce_currency_pos', 'woocommerce_price_thousand_sep', 'woocommerce_price_decimal_sep',
        'woocommerce_price_num_decimals', 'woocommerce_calc_taxes', 'woocommerce_prices_include_tax',
        'woocommerce_tax_display_shop', 'woocommerce_tax_display_cart', 'woocommerce_price_display_suffix',
        'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_store_city',
        'woocommerce_store_postcode', 'woocommerce_default_country',
        'woocommerce_email_from_name', 'woocommerce_email_from_address',
        'woocommerce_checkout_privacy_policy_text', 'woocommerce_registration_privacy_policy_text',
    ];

    /**
     * The theme settings update_theme_options may change, each with how its
     * value is cleaned: the logo, the menus' places and the header and
     * background colours and pictures. One key at a time, never a theme's
     * whole Customizer array.
     */
    const THEME_MODS = [
        'custom_logo' => 'id',
        'nav_menu_locations' => 'menu_locations',
        'header_textcolor' => 'color',
        'background_color' => 'color',
        'header_image' => 'url',
        'background_image' => 'url',
    ];

    public static function allows($name): bool {
        if (!is_scalar($name)) {
            return false;
        }
        $n = strtolower(trim((string) $name));
        if ($n === '') {
            return false;
        }
        if (in_array($n, self::CORE, true) || in_array($n, self::STORE, true)) {
            return true;
        }
        return class_exists('WebMaven_Self_Protect') && WebMaven_Self_Protect::is_content_option($n);
    }

    /** The sentence an option outside the list answers with. */
    public static function refusal($name): string {
        // WPMaven's service reads this sentence and tells the owner, in their language, to change the setting themselves.
        return 'The setting "' . (is_scalar($name) ? (string) $name : '') . '" is not one WPMaven changes on this site. The owner can change it in WordPress\'s Settings, or in the plugin it belongs to.';
    }

    /**
     * A theme setting update_theme_options may write, cleaned, or null when
     * the key is not on the list. $ok says whether it may be written.
     */
    public static function theme_mod_value($key, $value, &$ok) {
        $key = is_scalar($key) ? (string) $key : '';
        if (!isset(self::THEME_MODS[$key])) {
            $ok = false;
            return null;
        }
        $ok = true;
        switch (self::THEME_MODS[$key]) {
            case 'id':
                return is_numeric($value) ? max(0, (int) $value) : 0;
            case 'menu_locations':
                $out = [];
                foreach (is_array($value) ? $value : [] as $location => $menu) {
                    $location = sanitize_key((string) $location);
                    if ($location !== '' && is_numeric($menu)) {
                        $out[$location] = max(0, (int) $menu);
                    }
                }
                return $out;
            case 'color':
                $hex = ltrim(is_string($value) ? trim($value) : '', '#');
                return preg_match('/^(?:[0-9a-fA-F]{3}){1,2}$/', $hex) ? $hex : ($hex === 'blank' ? 'blank' : '');
            case 'url':
                return is_string($value) && $value !== '' ? esc_url_raw($value) : '';
        }
        $ok = false;
        return null;
    }

    /**
     * Settings WPMaven reads but never changes: the site's addresses and
     * formats, the store's money and measure formats and its pages. What
     * WordPress keeps about updates is WPMaven Agent's to read, as updates
     * are its own.
     */
    const READ_ONLY = [
        'home', 'siteurl', 'permalink_structure', 'date_format', 'time_format', 'wplang',
        'woocommerce_currency', 'woocommerce_currency_pos', 'woocommerce_price_thousand_sep',
        'woocommerce_price_decimal_sep', 'woocommerce_price_num_decimals', 'woocommerce_dimension_unit',
        'woocommerce_weight_unit', 'woocommerce_coming_soon', 'woocommerce_shop_page_id',
        'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id',
        'woocommerce_terms_page_id', 'woocommerce_checkout_privacy_policy_text',
        'woocommerce_registration_privacy_policy_text',
    ];

    /**
     * WPMaven's own content options: the site details and their registry
     * (webmaven_var_*, webmaven_var_registry), the business details
     * (webmaven_biz_*) and the structured data, under their current names.
     */
    const READ_CONTENT_PATTERN = '/^webmaven_(?:var|biz)_[a-z0-9_-]+$|^webmaven_structured_data$/';

    /**
     * Whether get_option may answer $name: an option WPMaven may change
     * (allows()), one of READ_ONLY, or WPMaven's own content options. Matched
     * as allows() matches, ignoring case and surrounding spaces. A fixed
     * list; a secret is refused before it is asked (the command checks that
     * first).
     */
    public static function readable($name): bool {
        if (!is_scalar($name)) {
            return false;
        }
        $n = strtolower(trim((string) $name));
        if ($n === '') {
            return false;
        }
        return in_array($n, self::READ_ONLY, true) || preg_match(self::READ_CONTENT_PATTERN, $n) === 1 || self::allows($n);
    }

    /** The sentence an option outside the read list answers with. */
    public static function read_refusal($name): string {
        return 'Reading the setting "' . (is_scalar($name) ? (string) $name : '') . '" needs WPMaven Agent: WPMaven from WordPress.org reads the site\'s content settings, the store\'s named settings and its own business details only. The owner can install WPMaven Agent from their WPMaven dashboard.';
    }

    /** Throws REQUIRES_AGENT for an option outside the list. */
    public static function check($name): void {
        if (!self::allows($name)) {
            throw new WebMaven_Requires_Agent(self::refusal($name)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        if (class_exists('WebMaven_Remote_Caps')) {
            $what = 'change the setting "' . (is_scalar($name) ? (string) $name : '') . '"';
            if (self::capability($name) === 'manage_woocommerce') {
                // The store's settings: REQUIRES_AGENT in WPMaven from WordPress.org.
                WebMaven_Remote_Caps::check_store_settings($what);
            } else {
                WebMaven_Remote_Caps::check(self::capability($name), $what);
            }
        }
    }

    /**
     * The capability a change of $name asks: manage_woocommerce for the
     * store's settings (WooCommerce's settings screens, a Shop Manager's;
     * never WPMaven's account's in WPMaven from WordPress.org),
     * edit_theme_options for WordPress's settings on the list (CORE) and for
     * WPMaven's own content options (the business details the theme shows).
     */
    public static function capability($name): string {
        $n = is_scalar($name) ? strtolower(trim((string) $name)) : '';
        return in_array($n, self::STORE, true) ? 'manage_woocommerce' : 'edit_theme_options';
    }
}
