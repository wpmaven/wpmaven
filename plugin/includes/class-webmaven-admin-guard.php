<?php
/**
 * The site's administrators stay, and WPMaven's account stays what the owner
 * made it.
 *
 * While a call from WPMaven's service runs (activate(), after the webhook
 * handler's token check), these are out of its reach, whatever path the call
 * takes:
 *
 *   - the site's LAST administrator: deleting or demoting it leaves nobody
 *     who can manage the site;
 *   - the administrator ROLE: it cannot be deleted, reset or lose a
 *     capability;
 *   - WPMaven's own account (WebMaven_Service_Account), the one a call runs
 *     as: it cannot be deleted, and it gains no role and no capability (its
 *     stored capabilities never change during a call);
 *   - the account's role (wpmaven_remote): its definition never changes
 *     during a call, so no capability is added to it. Another plugin that
 *     changes every role (its activation adds a capability to each) is not
 *     stopped for it: its other changes are written, and this role keeps
 *     WPMaven's own list (WebMaven_Service_Account), quietly.
 *
 * WordPress's own hooks stop the change before it is written: delete_user and
 * remove_user_from_blog fire before a user is deleted,
 * update/delete_user_metadata before a role change reaches the database,
 * pre_update_option and delete_option before the role definitions change,
 * grant_super_admin before a network administrator is added. Whatever code
 * path ends in wp_delete_user(), WP_User::set_role(), add_cap(),
 * remove_role(), remove_cap(), grant_super_admin() or
 * update_option(wp_user_roles) is stopped, with the reason (a change to
 * WPMaven's role is undone instead). The refusal is an
 * Error, not an Exception, so a plugin's catch (Exception $e) cannot swallow
 * it and carry on as if it had worked. (A call cannot manage users at all:
 * the capability limit, WebMaven_Remote_Caps, takes those capabilities away;
 * this guard holds even so.)
 *
 * Nothing here refuses the owner's own work in wp-admin: the hooks only act
 * while a call runs. Deleting WPMaven's account there is the owner's off
 * switch.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Thrown to stop a change to a protected account or to a protected role. */
class WebMaven_Admin_Guard_Refusal extends \Error {
}

class WebMaven_Admin_Guard {

    const ROLE = 'administrator';

    /** Capabilities whose explicit denial on a protected account is a demotion. */
    const KEY_CAPS = [
        'manage_options', 'install_plugins', 'activate_plugins', 'update_plugins', 'delete_plugins',
        'edit_users', 'list_users', 'create_users', 'delete_users', 'promote_users',
        'switch_themes', 'edit_theme_options', 'update_core',
    ];

    const REFUSAL_LAST = 'This is refused: %s is the only administrator of this site. Deleting or demoting it would leave nobody who can manage the site. Add another administrator first.';

    const REFUSAL_ACCOUNT = 'This is refused: %s is WPMaven\'s own account on this site. Only an administrator of the site changes or deletes it, under Users.';

    const REFUSAL_ROLE = 'This is refused: it would delete or weaken the administrator role, which the site\'s administrators need.';

    const REFUSAL_ACCOUNT_ROLE = 'This is refused: the role of WPMaven\'s own account changes only with the plugin, never during a change WPMaven makes.';

    const REFUSAL_SUPER_ADMIN = 'This is refused: a change WPMaven makes never adds a network administrator.';

    /** @var bool */
    private static $active = false;

    /** @var string */
    private static $context = '';

    /** @var int The account the webhook handler set as the current user (WPMaven's own). */
    private static $acting = 0;

    // ── State ──────────────────────────────────────────────────────────────

    /** A call from WPMaven's service runs from here to the end of the request, as $acting (WPMaven's account). */
    public static function activate($context, $acting = 0) {
        self::$active = true;
        self::$context = (string) $context;
        self::$acting = (int) $acting;
    }

    /** For tests and for code that hands control back to the owner. */
    public static function deactivate() {
        self::$active = false;
        self::$context = '';
        self::$acting = 0;
    }

    /** The account the call runs as (0 when none was given). */
    public static function acting() {
        return self::$acting;
    }

    public static function is_active() {
        return self::$active;
    }

    public static function context() {
        return self::$context;
    }

    /** Hooks. They do nothing unless WPMaven is acting. */
    public static function register() {
        add_action('delete_user', [__CLASS__, 'on_delete_user'], 0, 1);
        add_action('wpmu_delete_user', [__CLASS__, 'on_delete_user'], 0, 1);
        add_action('remove_user_from_blog', [__CLASS__, 'on_delete_user'], 0, 1);
        add_filter('update_user_metadata', [__CLASS__, 'filter_update_user_meta'], 0, 5);
        add_filter('delete_user_metadata', [__CLASS__, 'filter_delete_user_meta'], 0, 5);
        add_filter('pre_update_option', [__CLASS__, 'filter_pre_update_option'], 0, 3);
        add_action('delete_option', [__CLASS__, 'on_delete_option'], 0, 1);
        add_action('grant_super_admin', [__CLASS__, 'on_grant_super_admin'], 0, 1);
    }

    // ── Who is protected ───────────────────────────────────────────────────

    /** @return int[] Every administrator of this site. */
    public static function admin_ids() {
        $ids = get_users(['role' => self::ROLE, 'fields' => 'ID']);
        return array_values(array_unique(array_map('intval', (array) $ids)));
    }

    public static function is_admin_user($user_id) {
        $user = get_userdata((int) $user_id);
        return $user && in_array(self::ROLE, (array) $user->roles, true);
    }

    /** True when this user is the site's only administrator. */
    public static function is_last_admin($user_id) {
        $user_id = (int) $user_id;
        if ($user_id <= 0 || !self::is_admin_user($user_id)) {
            return false;
        }
        return count(array_diff(self::admin_ids(), [$user_id])) === 0;
    }

    /** True when this user is WPMaven's own account: the one a call runs as, or the one the site keeps. */
    public static function is_wpmaven_account($user_id) {
        $user_id = (int) $user_id;
        if ($user_id <= 0) {
            return false;
        }
        if (self::$acting > 0 && $user_id === self::$acting) {
            return true;
        }
        return class_exists('WebMaven_Service_Account') && WebMaven_Service_Account::is_account($user_id);
    }

    /**
     * Why this user may not be deleted or demoted, or null: the site's last
     * administrator, or WPMaven's own account. Any other user stays
     * manageable (a call cannot manage users anyway).
     */
    public static function protection_reason($user_id) {
        $user_id = (int) $user_id;
        if ($user_id <= 0) {
            return null;
        }
        if (self::is_last_admin($user_id)) {
            return self::branded(sprintf(self::REFUSAL_LAST, self::label($user_id)));
        }
        if (self::is_wpmaven_account($user_id)) {
            return self::branded(sprintf(self::REFUSAL_ACCOUNT, self::label($user_id)));
        }
        return null;
    }

    private static function label($user_id) {
        $user = get_userdata((int) $user_id);
        $login = $user && isset($user->user_login) ? (string) $user->user_login : '';
        return $login !== '' ? sprintf('the account "%s" (user %d)', $login, (int) $user_id) : sprintf('user %d', (int) $user_id);
    }

    private static function refuse($message) {
        throw new WebMaven_Admin_Guard_Refusal(self::branded($message)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
    }

    /**
     * A refusal as a person in WP-admin reads it: on a site under an agency's
     * or a partner's brand it names the brand, and "your site team" while
     * that brand is unknown, never WPMaven (1.2.31).
     */
    public static function branded($message) {
        if (!class_exists('WebMaven_Brand') || WebMaven_Brand::is_wpmaven()) {
            return $message;
        }
        return str_replace('WPMaven', WebMaven_Brand::name_or('your site team'), (string) $message);
    }

    // ── Hooks ──────────────────────────────────────────────────────────────

    /** delete_user / wpmu_delete_user / remove_user_from_blog: before anything is removed. */
    public static function on_delete_user($user_id) {
        if (!self::$active) {
            return;
        }
        $reason = self::protection_reason($user_id);
        if ($reason !== null) {
            self::refuse($reason);
        }
    }

    /** The capabilities meta key of this site (its table prefix). */
    public static function caps_key() {
        global $wpdb;
        $prefix = (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'get_blog_prefix')) ? $wpdb->get_blog_prefix() : 'wp_';
        return $prefix . 'capabilities';
    }

    /** Would these stored capabilities still make the user an administrator? */
    public static function caps_keep_admin($caps) {
        if (is_string($caps)) {
            // Stored capabilities are names with true or false. This text can
            // be a value on its way in (update_user_metadata hands it to the
            // guard before WordPress stores it, and WordPress would store a
            // serialized text as text), so no class is ever built from it:
            // not maybe_unserialize, which allows every class. Like it, a text
            // that is not serialized is left alone (it is not capabilities).
            $text = trim($caps);
            if (!function_exists('is_serialized') || is_serialized($text)) {
                $caps = @unserialize($text, ['allowed_classes' => false]); // nosemgrep: php.lang.security.unserialize-use.unserialize-use (names and true or false: no class is ever built from the text)
            }
        }
        if (!is_array($caps) || empty($caps[self::ROLE])) {
            return false;
        }
        foreach (self::KEY_CAPS as $cap) {
            if (array_key_exists($cap, $caps) && !$caps[$cap]) {
                return false;
            }
        }
        return true;
    }

    /** update_user_metadata: a role change reaches here before the database. */
    public static function filter_update_user_meta($check, $user_id, $meta_key, $meta_value, $prev_value = '') {
        if (!self::$active || $meta_key !== self::caps_key()) {
            return $check;
        }
        // WPMaven's own account gains nothing and loses nothing during a call.
        if (self::is_wpmaven_account($user_id)) {
            self::refuse(self::protection_reason($user_id));
        }
        if (!self::caps_keep_admin($meta_value)) {
            $reason = self::protection_reason($user_id);
            if ($reason !== null) {
                self::refuse($reason);
            }
        }
        return $check;
    }

    /** delete_user_metadata: removing every capability (remove_all_caps) is a demotion. */
    public static function filter_delete_user_meta($check, $user_id, $meta_key, $meta_value = '', $delete_all = false) {
        if (!self::$active || $meta_key !== self::caps_key()) {
            return $check;
        }
        if ($delete_all) {
            $ids = self::admin_ids();
            $ids[] = self::$acting;
            if (class_exists('WebMaven_Service_Account')) {
                $ids[] = WebMaven_Service_Account::stored_id();
            }
            foreach ($ids as $id) {
                $reason = self::protection_reason($id);
                if ($reason !== null) {
                    self::refuse($reason);
                }
            }
            return $check;
        }
        $reason = self::protection_reason($user_id);
        if ($reason !== null) {
            self::refuse($reason);
        }
        return $check;
    }

    public static function is_roles_option($option) {
        return is_string($option) && preg_match('/user_roles$/', $option) === 1;
    }

    /**
     * pre_update_option: the role definitions may gain, never lose, the
     * administrator; WPMaven's role keeps its own list.
     */
    public static function filter_pre_update_option($value, $option, $old_value) {
        if (!self::$active || !self::is_roles_option($option)) {
            return $value;
        }
        // WPMaven's role stays as the plugin wrote it: a change another
        // plugin makes to it (one that adds a capability to every role) is
        // undone, and the rest of that plugin's change is written.
        $account_role = class_exists('WebMaven_Service_Account') ? WebMaven_Service_Account::ROLE : 'wpmaven_remote';
        $old_account = is_array($old_value) && isset($old_value[$account_role]) ? $old_value[$account_role] : null;
        $new_account = is_array($value) && isset($value[$account_role]) ? $value[$account_role] : null;
        if ($old_account !== $new_account && is_array($value)) {
            $kept = self::account_role_entry($old_account);
            if ($kept === null) {
                unset($value[$account_role]);
            } else {
                $value[$account_role] = $kept;
            }
            self::keep_role_in_memory($option, $account_role, $kept);
        }
        $old_caps = (is_array($old_value) && isset($old_value[self::ROLE]['capabilities']) && is_array($old_value[self::ROLE]['capabilities']))
            ? $old_value[self::ROLE]['capabilities'] : [];
        if (!is_array($value) || !isset($value[self::ROLE])) {
            self::refuse(self::REFUSAL_ROLE);
        }
        $new_caps = (isset($value[self::ROLE]['capabilities']) && is_array($value[self::ROLE]['capabilities']))
            ? $value[self::ROLE]['capabilities'] : [];
        foreach ($old_caps as $cap => $granted) {
            if ($granted && empty($new_caps[$cap])) {
                self::refuse(self::REFUSAL_ROLE);
            }
        }
        return $value;
    }

    /**
     * WPMaven's role as it stays during a call: WebMaven_Service_Account's
     * list under the name it had, or null when the site had no such role
     * (it is created only from wp-admin, never during a call).
     */
    private static function account_role_entry($old) {
        if (!is_array($old)) {
            return null;
        }
        if (!class_exists('WebMaven_Service_Account')) {
            return $old;
        }
        return [
            'name' => isset($old['name']) && is_string($old['name']) ? $old['name'] : WebMaven_Service_Account::ROLE_NAME,
            'capabilities' => WebMaven_Service_Account::role_caps(),
        ];
    }

    /**
     * The roles WordPress holds for this request follow: the other plugin
     * changed them in memory before writing them, and capabilities are read
     * from there for the rest of the request.
     */
    private static function keep_role_in_memory($option, $role, $entry) {
        if (!function_exists('wp_roles')) {
            return;
        }
        $roles = wp_roles();
        if (!is_object($roles) || !isset($roles->role_key) || $roles->role_key !== $option) {
            return;
        }
        if ($entry === null) {
            unset($roles->roles[$role], $roles->role_objects[$role], $roles->role_names[$role]);
            return;
        }
        $roles->roles[$role] = $entry;
        $roles->role_names[$role] = $entry['name'];
        if (isset($roles->role_objects[$role]) && is_object($roles->role_objects[$role])) {
            $roles->role_objects[$role]->capabilities = $entry['capabilities'];
        } elseif (class_exists('WP_Role')) {
            $roles->role_objects[$role] = new \WP_Role($role, $entry['capabilities']);
        }
    }

    /** delete_option: fires before the role definitions are deleted. */
    public static function on_delete_option($option) {
        if (self::$active && self::is_roles_option($option)) {
            self::refuse(self::REFUSAL_ROLE);
        }
    }

    /** grant_super_admin: fires before a network administrator is added. */
    public static function on_grant_super_admin($user_id) {
        if (self::$active) {
            self::refuse(self::REFUSAL_SUPER_ADMIN);
        }
    }

}

if (function_exists('add_action')) {
    WebMaven_Admin_Guard::register();
}
