<?php
/**
 * WPMaven's own account on the site: the user every call from WPMaven's
 * service runs as.
 *
 * The account is a WordPress user (login "wpmaven", or "wpmaven-2" and on
 * when that is taken, shown as "WPMaven", no email address, a random
 * password nobody keeps) with the role "WPMaven (remote work)"
 * (wpmaven_remote). The role holds an explicit list, nothing inherited from
 * another role: content (posts and pages), media, categories, comments,
 * menus and the theme's options, and the store's products, orders, coupons
 * and their categories. In the single plugin it also holds the store's
 * settings, as a WooCommerce Shop Manager does (manage_woocommerce); WPMaven
 * from WordPress.org leaves them to the owner and to WPMaven Agent (caps()).
 * It never holds the site's settings (manage_options), unfiltered HTML,
 * users, plugins, themes, files, updates, import or export.
 *
 * It cannot sign in: a password, an application password, a password reset
 * or a session are all refused for it. Calls from the service set it as the
 * current user themselves, after their signature is checked.
 *
 * Only an administrator of this site creates it, by their own action in
 * wp-admin: Sign in or Create account (the link start), the code exchange of
 * a sign-in, and "Allow WPMaven's account" when it is missing. In the single
 * plugin the dashboard's connect flow also asks the link start with the
 * application password the administrator approved; WPMaven from
 * WordPress.org refuses any request signed in with an application password
 * (WebMaven_App_Passwords). A call from the service never creates it. That administrator is the owner: new content the calls write
 * is theirs (authorship, below).
 *
 * Deleting the account under Users is the owner's off switch: every call is
 * then refused, and nothing creates the account again except the owner's
 * own action above.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-webmaven-edition.php';

final class WebMaven_Service_Account {

    /** The account's user id. The account is never found by its login. */
    const OPTION = 'webmaven_service_account';

    /** The administrator who created the account: new content is theirs. */
    const OWNER_OPTION = 'webmaven_owner_user_id';

    /** Marks the account's user, so a later "Allow" finds it again. */
    const MARK_META = '_webmaven_service_account';

    const ROLE = 'wpmaven_remote';
    const ROLE_NAME = 'WPMaven (remote work)';
    const LOGIN = 'wpmaven';
    const DISPLAY_NAME = 'WPMaven';

    /** What the role holds in the single plugin, exactly (caps(): this build's). */
    const CAPS = [
        'read',
        // Posts.
        'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'publish_posts',
        'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts', 'read_private_posts',
        // Pages.
        'edit_pages', 'edit_others_pages', 'edit_published_pages', 'edit_private_pages', 'publish_pages',
        'delete_pages', 'delete_others_pages', 'delete_published_pages', 'delete_private_pages', 'read_private_pages',
        // Categories, comments, media, menus and the theme's options.
        'manage_categories', 'moderate_comments', 'upload_files', 'edit_theme_options',
        // The store, as a WooCommerce Shop Manager runs it: its settings (the
        // single plugin only, STORE_SETTINGS_CAPS), products, orders and coupons.
        'manage_woocommerce',
        'edit_products', 'edit_others_products', 'edit_published_products', 'edit_private_products', 'publish_products',
        'read_private_products', 'delete_products', 'delete_others_products', 'delete_published_products', 'delete_private_products',
        'edit_shop_orders', 'edit_others_shop_orders', 'edit_published_shop_orders', 'edit_private_shop_orders', 'publish_shop_orders',
        'read_private_shop_orders', 'delete_shop_orders', 'delete_others_shop_orders', 'delete_published_shop_orders', 'delete_private_shop_orders',
        'edit_shop_coupons', 'edit_others_shop_coupons', 'edit_published_shop_coupons', 'edit_private_shop_coupons', 'publish_shop_coupons',
        'read_private_shop_coupons', 'delete_shop_coupons', 'delete_others_shop_coupons', 'delete_published_shop_coupons', 'delete_private_shop_coupons',
        // The store's categories and tags.
        'manage_product_terms', 'edit_product_terms', 'delete_product_terms', 'assign_product_terms',
    ];

    const REFUSAL_SIGN_IN = 'This account belongs to WPMaven and cannot sign in. WPMaven makes its changes through it.';

    // ── Hooks ──────────────────────────────────────────────────────────────

    public static function register() {
        // It cannot sign in, whatever the way.
        add_filter('authenticate', [__CLASS__, 'refuse_authenticate'], PHP_INT_MAX, 3);
        add_filter('wp_authenticate_user', [__CLASS__, 'refuse_user'], PHP_INT_MAX, 2);
        add_filter('allow_password_reset', [__CLASS__, 'refuse_password_reset'], PHP_INT_MAX, 2);
        add_filter('wp_is_application_passwords_available_for_user', [__CLASS__, 'refuse_application_passwords'], PHP_INT_MAX, 2);
        add_filter('determine_current_user', [__CLASS__, 'refuse_session'], PHP_INT_MAX, 1);
        // New content a call writes is the owner's.
        add_filter('wp_insert_post_data', [__CLASS__, 'owner_as_author'], PHP_INT_MAX, 2);
        add_filter('wp_insert_attachment_data', [__CLASS__, 'owner_as_author'], PHP_INT_MAX, 2);
        // The role follows the plugin: rewritten on a wp-admin page after an update.
        add_action('admin_init', [__CLASS__, 'refresh_role']);
    }

    /** POST webmaven_wp/v1/service-account: "Allow WPMaven's account". Administrators only. */
    public static function register_route() {
        register_rest_route('webmaven_wp/v1', '/service-account', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'can_create'],
            'callback' => [__CLASS__, 'handle_allow'],
        ]);
    }

    public static function handle_allow() {
        $id = self::create();
        $ok = $id > 0;
        return new \WP_REST_Response([
            'success' => $ok,
            'service_account' => $ok ? 'ok' : 'missing',
        ], $ok ? 200 : 500);
    }

    // ── The account ────────────────────────────────────────────────────────

    /** The account's user id as stored (0 when none). */
    public static function stored_id(): int {
        return (int) get_option(self::OPTION, 0);
    }

    /** The account, when it is there with its role: a WP_User, or null. */
    public static function account() {
        $id = self::stored_id();
        if ($id <= 0) {
            return null;
        }
        $user = get_userdata($id);
        if (!$user || !in_array(self::ROLE, (array) ($user->roles ?? []), true)) {
            return null;
        }
        return $user;
    }

    public static function id(): int {
        $user = self::account();
        return $user ? (int) $user->ID : 0;
    }

    /** Whether $user_id is the account (as stored, its role aside). */
    public static function is_account($user_id): bool {
        $id = self::stored_id();
        return $id > 0 && (int) $user_id === $id;
    }

    /** 'ok' or 'missing', for the plugin's screen. */
    public static function status(): string {
        return self::account() ? 'ok' : 'missing';
    }

    /** Whether a call from WPMaven's service is running in this request. */
    private static function in_call(): bool {
        return (class_exists('WebMaven_Admin_Guard') && WebMaven_Admin_Guard::is_active())
            || (class_exists('WebMaven_Remote_Caps') && WebMaven_Remote_Caps::is_active());
    }

    /**
     * Whether this request may create the account: an administrator of this
     * site signed in on it, no call from the service running, and, in
     * WPMaven from WordPress.org, not signed in with an application password
     * (WebMaven_App_Passwords also refuses those before any route of the
     * plugin runs).
     */
    public static function can_create(): bool {
        if (self::in_call()) {
            return false;
        }
        if (class_exists('WebMaven_App_Passwords') && WebMaven_App_Passwords::signed_in_with_one()) {
            return false;
        }
        if (!function_exists('is_user_logged_in') || !is_user_logged_in() || !current_user_can('manage_options')) {
            return false;
        }
        return !self::is_account(get_current_user_id());
    }

    /**
     * The account, created when it is missing, by the administrator signed
     * in on this request (who becomes the owner when the site has none).
     * Answers its id, or 0 when this request may not create it or WordPress
     * refused.
     */
    public static function create(): int {
        if (!self::can_create()) {
            return 0;
        }
        $admin = (int) get_current_user_id();
        self::write_role();
        if (self::owner_id_stored() <= 0) {
            update_option(self::OWNER_OPTION, $admin, false);
        }
        $existing = self::account();
        if ($existing) {
            return (int) $existing->ID;
        }
        // Ours, but without its role (the owner changed it): the owner's
        // "Allow" gives it back.
        $id = self::stored_id();
        $user = $id > 0 ? get_userdata($id) : null;
        if ($user && get_user_meta($id, self::MARK_META, true)) {
            $user->set_role(self::ROLE);
            return $id;
        }
        $new = wp_insert_user([
            'user_login' => self::free_login(),
            'user_pass' => wp_generate_password(64, true, true),
            'user_email' => '',
            'display_name' => self::DISPLAY_NAME,
            'nickname' => self::DISPLAY_NAME,
            'description' => __('WPMaven makes its changes on this site through this account. It cannot sign in. Delete it to stop WPMaven\'s work on this site.', 'wpmaven-ai'),
            'role' => self::ROLE,
            'show_admin_bar_front' => 'false',
        ]);
        if (is_wp_error($new) || (int) $new <= 0) {
            if (class_exists('WebMaven_Log')) {
                WebMaven_Log::write('the WPMaven account could not be created: ' . (is_wp_error($new) ? $new->get_error_message() : 'no user id'));
            }
            return 0;
        }
        $new = (int) $new;
        update_user_meta($new, self::MARK_META, 1);
        update_option(self::OPTION, $new, false);
        return $new;
    }

    /** The first login of wpmaven, wpmaven-2, wpmaven-3... nobody has. */
    private static function free_login(): string {
        $login = self::LOGIN;
        for ($n = 2; username_exists($login) && $n < 1000; $n++) {
            $login = self::LOGIN . '-' . $n;
        }
        return $login;
    }

    // ── The role ───────────────────────────────────────────────────────────

    /**
     * The store's settings (WooCommerce's settings screens: its address,
     * emails, taxes, shipping, currency and payments). Held in the single
     * plugin only: WPMaven from WordPress.org's account never holds them, and
     * the owner or WPMaven Agent changes them (WebMaven_Remote_Caps).
     */
    const STORE_SETTINGS_CAPS = ['manage_woocommerce'];

    /** What the role holds in this build: CAPS, without STORE_SETTINGS_CAPS in WPMaven from WordPress.org. */
    public static function caps(): array {
        if (WebMaven_Edition::is_full()) {
            return self::CAPS;
        }
        return array_values(array_diff(self::CAPS, self::STORE_SETTINGS_CAPS));
    }

    /** The role's capabilities as WordPress stores them. */
    public static function role_caps(): array {
        return array_fill_keys(self::caps(), true);
    }

    /** Whether the stored role is exactly the plugin's. */
    public static function role_is_current(): bool {
        $role = get_role(self::ROLE);
        if (!$role) {
            return false;
        }
        $have = array_keys(array_filter((array) $role->capabilities));
        $want = self::caps();
        sort($have);
        sort($want);
        return $have === $want && count((array) $role->capabilities) === count($want);
    }

    /** Writes the role with exactly caps(), when it differs. */
    public static function write_role(): void {
        if (self::role_is_current()) {
            return;
        }
        if (get_role(self::ROLE)) {
            remove_role(self::ROLE);
        }
        add_role(self::ROLE, self::ROLE_NAME, self::role_caps());
    }

    /**
     * admin_init: after a plugin update, the role the site keeps follows the
     * plugin's list. Only where the role is there already (a site never
     * connected has none), and never while a call runs.
     */
    public static function refresh_role(): void {
        if (self::in_call() || !get_role(self::ROLE)) {
            return;
        }
        self::write_role();
    }

    // ── Signing in ─────────────────────────────────────────────────────────

    /** authenticate (last): the account never signs in, its password right or not. */
    public static function refuse_authenticate($user, $username = '', $password = '') {
        if (is_object($user) && isset($user->ID) && self::is_account($user->ID)) {
            return new \WP_Error('webmaven_service_account', self::REFUSAL_SIGN_IN);
        }
        return $user;
    }

    /** wp_authenticate_user: the same, before WordPress checks the password. */
    public static function refuse_user($user, $password = '') {
        if (is_object($user) && isset($user->ID) && self::is_account($user->ID)) {
            return new \WP_Error('webmaven_service_account', self::REFUSAL_SIGN_IN);
        }
        return $user;
    }

    /** allow_password_reset: never for the account. */
    public static function refuse_password_reset($allow, $user_id = 0) {
        return self::is_account($user_id) ? false : $allow;
    }

    /** wp_is_application_passwords_available_for_user: never for the account. */
    public static function refuse_application_passwords($available, $user = null) {
        $id = is_object($user) && isset($user->ID) ? (int) $user->ID : (int) $user;
        return self::is_account($id) ? false : $available;
    }

    /**
     * determine_current_user (last): a cookie or any other session that
     * resolves to the account is refused. Calls from the service set the
     * account themselves (wp_set_current_user), which never asks this filter.
     */
    public static function refuse_session($user_id) {
        if ($user_id && self::is_account($user_id) && !self::in_call()) {
            return false;
        }
        return $user_id;
    }

    // ── Authorship ─────────────────────────────────────────────────────────

    /** The owner as stored, when that user is still an administrator; else 0. */
    private static function owner_id_stored(): int {
        $id = (int) get_option(self::OWNER_OPTION, 0);
        if ($id <= 0 || self::is_account($id)) {
            return 0;
        }
        $user = get_userdata($id);
        return $user && in_array('administrator', (array) ($user->roles ?? []), true) ? $id : 0;
    }

    /** The owner: the administrator who created the account, else the site's first administrator (0 when none). */
    public static function owner_id(): int {
        $id = self::owner_id_stored();
        if ($id > 0) {
            return $id;
        }
        $first = get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID']);
        return !empty($first) ? (int) $first[0] : 0;
    }

    /**
     * wp_insert_post_data and wp_insert_attachment_data: during a call, a new
     * post of any type the account would author is the owner's. Revisions
     * keep the account, so the owner tells the team's changes from their
     * own; an update keeps its author.
     */
    public static function owner_as_author($data, $postarr = []) {
        if (!is_array($data) || !self::in_call()) {
            return $data;
        }
        if (is_array($postarr) && !empty($postarr['ID'])) {
            return $data;
        }
        if (($data['post_type'] ?? '') === 'revision') {
            return $data;
        }
        $account = self::stored_id();
        if ($account <= 0 || (int) ($data['post_author'] ?? 0) !== $account) {
            return $data;
        }
        $owner = self::owner_id();
        if ($owner > 0) {
            $data['post_author'] = $owner;
        }
        return $data;
    }

    // ── Uninstall ──────────────────────────────────────────────────────────

    /**
     * The plugin is deleted: the account goes (anything it still owns goes to
     * the owner; on a network it leaves this site), then the role and the two
     * options.
     */
    public static function remove_all(): void {
        $id = self::stored_id();
        if ($id > 0 && function_exists('get_userdata') && get_userdata($id)) {
            $owner = self::owner_id();
            if (function_exists('is_multisite') && is_multisite()) {
                if (!function_exists('remove_user_from_blog')) {
                    require_once ABSPATH . 'wp-admin/includes/ms.php';
                }
                remove_user_from_blog($id, get_current_blog_id(), $owner > 0 ? $owner : 0);
            } else {
                if (!function_exists('wp_delete_user')) {
                    require_once ABSPATH . 'wp-admin/includes/user.php';
                }
                wp_delete_user($id, $owner > 0 ? $owner : null);
            }
        }
        if (function_exists('remove_role')) {
            remove_role(self::ROLE);
        }
        delete_option(self::OPTION);
        delete_option(self::OWNER_OPTION);
    }
}

if (function_exists('add_action')) {
    WebMaven_Service_Account::register();
}
