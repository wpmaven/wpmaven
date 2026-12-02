<?php
/**
 * WPMaven's lines in the PHP error log: written with WP_DEBUG on, or when
 * another plugin asks for them (webmaven_log_errors). Otherwise the log
 * stays quiet. A line is written only for a real problem the owner or
 * support must act on, never for a step that went well, and never with a
 * visitor's address, browser or words.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class WebMaven_Log {

    /** Every line starts with it, once. */
    const PREFIX = 'WPMaven: ';

    /**
     * The lines that repeat while a service is down, written at most once per
     * period: name => the transient that holds it back. Listed so a guarded
     * call's before/after check knows them (WebMaven_Self_Protect).
     */
    const THROTTLED = [
        'unreachable' => 'webmaven_log_unreachable',
        'refused' => 'webmaven_log_refused',
        'contacts' => 'webmaven_log_contacts',
        'consent' => 'webmaven_log_consent',
    ];

    public static function enabled(): bool {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            return true;
        }
        return function_exists('apply_filters') && (bool) apply_filters('webmaven_log_errors', false);
    }

    public static function write($message): void {
        if (self::enabled()) {
            error_log(self::PREFIX . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- written only with WP_DEBUG on, or when a filter turns WPMaven's log on (webmaven_log_errors)
        }
    }

    /**
     * write(), at most once per $seconds for one of the THROTTLED lines: a
     * service that stays down is one line an hour, not one per request.
     */
    public static function throttled(string $name, int $seconds, $message): void {
        if (!self::enabled() || !isset(self::THROTTLED[$name])) {
            return;
        }
        $transient = self::THROTTLED[$name];
        if (function_exists('get_transient') && get_transient($transient)) {
            return;
        }
        if (function_exists('set_transient')) {
            set_transient($transient, 1, $seconds);
        }
        self::write($message);
    }
}
