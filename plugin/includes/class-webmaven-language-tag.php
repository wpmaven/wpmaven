<?php
/**
 * A language tag ("fr", "pt-BR", "zh-Hant"), the only language value a call
 * gives WPMaven's commands, and the only one they take back from a plugin
 * that runs a site in several languages.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class WebMaven_Language_Tag {

    /** The tag, cleaned as text, or '' for anything that is not one. */
    public static function clean($value): string {
        if (!is_string($value)) {
            return '';
        }
        $value = trim(function_exists('sanitize_text_field') ? sanitize_text_field($value) : $value);
        return strlen($value) <= 35 && preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{1,8}){0,3}$/', $value) === 1 ? $value : '';
    }
}
