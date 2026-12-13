<?php
/**
 * Leftover application passwords from the dashboard's connect screen.
 *
 * Connecting a site from the WPMaven dashboard ("Connect a site") sends the
 * administrator to WordPress's own "Authorize application" screen, which
 * makes an application password named "WPMaven Dashboard" (app_id APP_ID)
 * for them. On a site running this plugin (WPMaven from WordPress.org), the
 * service only reads the site's name and its list of plugins with it, finds
 * this plugin, stops (this edition is connected from its own admin: Sign In;
 * /link/start refuses an application password, WebMaven_Link_Guard), and
 * deletes the password. A password that delete missed (the site did not answer,
 * the connect stopped half way, or an older connect that never deleted its
 * own) stays behind, so this plugin deletes every application password with
 * that app_id once it is an hour old, from WP-Cron every hour. It never makes one,
 * never reads one's value, and never uses one: the plugin talks to WPMaven
 * with its own keys. Other application passwords are never read beyond their
 * app_id and age, and never changed.
 *
 * The hourly event is scheduled while the site is connected, or once
 * WordPress makes such a password (a connect that may not finish). On a site
 * that is not connected it ends itself when no such password is left.
 */

if (!defined('ABSPATH')) exit;

class WebMaven_Setup_Password {

    /** The app_id the dashboard's connect wizard gives WordPress (ConnectSiteWizard). */
    const APP_ID = 'f47ac10b-58cc-4372-a567-0e02b2c3d479';

    /** A setup password younger than this may belong to a connect in progress. */
    const GRACE_SECONDS = 3600;

    /** The hourly WP-Cron event. */
    const SWEEP_HOOK = 'webmaven_wp_setup_password_sweep';

    public static function init() {
        add_action('init', [__CLASS__, 'schedule']);
        add_action(self::SWEEP_HOOK, [__CLASS__, 'run']);
        add_action('wp_create_application_password', [__CLASS__, 'on_created'], 10, 2);
    }

    /** Whether the site is connected to WPMaven (it holds its instance id). */
    private static function connected(): bool {
        return class_exists('WebMaven_Alert_Detector') && WebMaven_Alert_Detector::instance_id() !== '';
    }

    /** On init: the sweep is kept scheduled while the site is connected. */
    public static function schedule() {
        if (self::connected()) {
            self::schedule_sweep();
        }
    }

    private static function schedule_sweep() {
        if (!wp_next_scheduled(self::SWEEP_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', self::SWEEP_HOOK);
        }
    }

    /** WordPress made an application password: the sweep is scheduled when it is the connect wizard's. */
    public static function on_created($user_id, $new_item = []) {
        if (is_array($new_item) && ($new_item['app_id'] ?? '') === self::APP_ID) {
            self::schedule_sweep();
        }
    }

    /**
     * The hourly event: the sweep, then, on a site that is not connected and
     * holds no setup password any more, the event ends itself.
     */
    public static function run($now = null) {
        $deleted = self::sweep($now);
        if (!self::connected() && self::left() === 0 && function_exists('wp_unschedule_hook')) {
            wp_unschedule_hook(self::SWEEP_HOOK);
        }
        return $deleted;
    }

    /** Setup passwords still on the site, of any age. */
    public static function left() {
        $count = 0;
        self::each(function () use (&$count) {
            $count++;
        });
        return $count;
    }

    /** Calls $visit($user_id, $item) for every application password with the wizard's app_id. */
    private static function each(callable $visit) {
        if (!class_exists('WP_Application_Passwords') || !function_exists('get_users')) {
            return;
        }
        $user_ids = get_users([
            'meta_key' => '_application_passwords', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the users who have application passwords, by the meta_key index of usermeta; run by the scheduled clean-up
            'fields'   => 'ID',
            'number'   => 500,
        ]);
        foreach ((array) $user_ids as $user_id) {
            $user_id = (int) $user_id;
            if ($user_id <= 0) continue;
            $passwords = WP_Application_Passwords::get_user_application_passwords($user_id);
            if (!is_array($passwords)) continue;
            foreach ($passwords as $item) {
                if (!is_array($item) || ($item['app_id'] ?? '') !== self::APP_ID) continue;
                $visit($user_id, $item);
            }
        }
    }

    /**
     * Delete every setup password older than GRACE_SECONDS, for every user
     * who has application passwords. Returns how many were deleted.
     */
    public static function sweep($now = null) {
        $now = $now === null ? time() : (int) $now;
        $deleted = 0;
        self::each(function ($user_id, $item) use ($now, &$deleted) {
            $created = (int) ($item['created'] ?? 0);
            if ($created <= 0 || $now - $created < self::GRACE_SECONDS) return;
            $uuid = (string) ($item['uuid'] ?? '');
            if ($uuid === '') return;
            $result = WP_Application_Passwords::delete_application_password($user_id, $uuid);
            if ($result === true) $deleted++;
        });
        return $deleted;
    }
}
