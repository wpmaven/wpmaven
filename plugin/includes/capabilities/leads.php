<?php
/**
 * Messages commands for the API (2026-10-05): the form messages the site
 * keeps (WebMaven_Leads), read live by the dashboard's Messages. The API
 * never caches them and keeps no copy.
 *
 *   leads_list    {page, per_page (1 to 50, default 25), status, form ("<source>:<formId>"), search,
 *                  kind ('conversation'|'signup'), period | after/before (local days)} -> LeadsPage (+ period)
 *   leads_stats   {period | after/before}                -> LeadsStats (numbers only) + period
 *   lead_read     {lead_id, mark_seen (default true)}  -> {lead: Lead}
 *   lead_update   {lead_id, status?, note?}            -> {lead: Lead}
 *   lead_reply    {lead_id, subject, body}             -> {sent: true, via: 'relay'|'site', lead: Lead}
 *   leads_export  {from?, to? (days), status?}         -> {filename, csv, rows} (UTF-8 with BOM, formula cells escaped)
 *   lead_delete   {lead_id}                            -> {deleted: true}
 *
 * Failures THROW an Exception "CODE: sentence" (the API reads
 * ^([A-Z_]+):\s*(.*)$ and may show the sentence to the owner): NOT_FOUND,
 * VALIDATION, RATE_LIMITED, MAIL_FAILED, WRITE_FAILED. What the dashboard
 * does shows in a message's timeline under the dashboard's name (actor 0),
 * not under the webhook's administrator. Listed in WebMaven_Capabilities, so
 * the execute_command bridge (webhook_<name>) cannot reach these.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-webmaven-remote-caps.php';

if (!class_exists('WebMaven_Leads')) {
    require_once dirname(__DIR__) . '/class-webmaven-leads.php';
}
if (!class_exists('WebMaven_Store_Periods')) {
    require_once dirname(__DIR__) . '/class-webmaven-store-periods.php';
}

final class WebMaven_Cap_Leads {

    /** The dashboard: its actions carry no WordPress user. */
    const ACTOR = 0;

    public static function leads_list($params = [], $step_id = null) {
        $p = is_array($params) ? $params : [];
        $kind = sanitize_key($p['kind'] ?? '');
        if ($kind !== '' && !in_array($kind, WebMaven_Leads::KINDS, true)) {
            throw new Exception('VALIDATION: kind is conversation or signup.');
        }
        $period = WebMaven_Store_Periods::resolve($p);
        $page = WebMaven_Leads::list_page([
            'page' => $p['page'] ?? 1,
            'per_page' => $p['per_page'] ?? ($p['perPage'] ?? null),
            'status' => sanitize_key($p['status'] ?? ''),
            'form' => sanitize_text_field($p['form'] ?? ''),
            // Cleaned as plain text on one line by WebMaven_Leads::line, which
            // keeps a lone "<" that sanitize_text_field would turn into "&lt;".
            'search' => $p['search'] ?? '',
            'kind' => $kind,
            'since' => $period ? WebMaven_Store_Periods::utc_sql($period['from']) : '',
        ]);
        if ($period) {
            $page['period'] = WebMaven_Store_Periods::public_part($period);
        }
        return $page;
    }

    /** The messages of a period in numbers (the last 30 days when none is named). */
    public static function leads_stats($params = [], $step_id = null) {
        $p = is_array($params) ? $params : [];
        $period = WebMaven_Store_Periods::resolve($p) ?? WebMaven_Store_Periods::resolve(['period' => 'last_30_days']);
        $stats = WebMaven_Leads::stats(WebMaven_Store_Periods::utc_sql($period['from']), WebMaven_Store_Periods::utc_sql($period['to']));
        $stats['period'] = WebMaven_Store_Periods::public_part($period);
        return $stats;
    }

    public static function lead_read($params = [], $step_id = null) {
        $p = is_array($params) ? $params : [];
        return ['lead' => WebMaven_Leads::read(self::lead_id($p), self::flag($p['mark_seen'] ?? null, true), self::ACTOR)];
    }

    public static function lead_update($params = [], $step_id = null) {
        $p = is_array($params) ? $params : [];
        self::check_can_write();
        $patch = [];
        if (array_key_exists('status', $p)) {
            $patch['status'] = sanitize_key($p['status']);
        }
        if (array_key_exists('note', $p)) {
            // WebMaven_Leads::text cleans it (tags out, line breaks kept); null removes the note.
            $patch['note'] = $p['note'];
        }
        return ['lead' => WebMaven_Leads::update(self::lead_id($p), $patch, self::ACTOR)];
    }

    public static function lead_reply($params = [], $step_id = null) {
        $p = is_array($params) ? $params : [];
        self::check_can_write();
        // The subject goes through WebMaven_Leads::line. The body is the owner's
        // plain text as written (reply_text), escaped into the email by reply_html:
        // a tag cleaner would drop the "<b>" or "a < b" the owner typed.
        return WebMaven_Leads::reply(self::lead_id($p), $p['subject'] ?? '', $p['body'] ?? '', self::ACTOR);
    }

    public static function leads_export($params = [], $step_id = null) {
        $p = is_array($params) ? $params : [];
        return WebMaven_Leads::export([
            'from' => $p['from'] ?? '',
            'to' => $p['to'] ?? '',
            'status' => sanitize_key($p['status'] ?? ''),
        ], self::ACTOR);
    }

    public static function lead_delete($params = [], $step_id = null) {
        $p = is_array($params) ? $params : [];
        self::check_can_write();
        return WebMaven_Leads::delete(self::lead_id($p));
    }

    /** Throws NOT_ALLOWED unless WPMaven's account may change, answer and delete messages, as the Messages screen asks. */
    private static function check_can_write() {
        WebMaven_Remote_Caps::check(WebMaven_Leads::capability(), 'change, answer or delete the site\'s messages');
        WebMaven_Remote_Caps::check(WebMaven_Leads::write_capability(), 'change, answer or delete the site\'s messages');
    }

    private static function lead_id(array $p) {
        $id = $p['lead_id'] ?? ($p['leadId'] ?? null);
        if (!is_numeric($id) || (int) $id <= 0) {
            throw new Exception('VALIDATION: Choose a message first.');
        }
        return (int) $id;
    }

    private static function flag($value, $default) {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed === null ? $default : $parsed;
    }
}
