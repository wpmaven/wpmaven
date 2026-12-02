<?php
// If uninstall not called from WordPress, exit
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (!function_exists('webmaven_uninstall_site')) {
/**
 * Removes one site's WPMaven data (on a network, run for each site).
 */
function webmaven_uninstall_site() {
    // WPMaven's own account goes with the plugin: what it still owns (its
    // revisions) goes to the owner, on a network it leaves this site, and its
    // role and the two options that name it and the owner go too.
    require_once __DIR__ . '/includes/class-webmaven-service-account.php';
    WebMaven_Service_Account::remove_all();

    delete_option('webmaven_wp_settings');
    delete_option('webmaven_wp_account');
    // What older releases stored and nothing reads any more: the link's scopes,
    // metadata and redirect address, and the conversation tables (the
    // conversations live in the WPMaven account).
    delete_option('webmaven_wp_scopes');
    delete_option('webmaven_wp_metadata');
    delete_option('webmaven_wp_redirect_uri');
    global $wpdb;
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wpai_conversations')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the conversation table older releases made, which nothing uses; nothing caches it
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'webmaven_wp_conversations')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the conversation table older releases made, which nothing uses; nothing caches it
    // Link tokens given out for a sign-in (1.2.14).
    delete_option('webmaven_wp_link_tokens');
    // The brand the WP-admin screens showed, and its read's bookkeeping (1.2.31).
    // The hosting partner's code (webmaven_partner_code, webmaven_partner_ref)
    // stays: the hosting company put it there, and a reinstall keeps counting
    // for it.
    delete_option('webmaven_wp_brand');
    delete_transient('webmaven_wp_brand_fresh');
    delete_transient('webmaven_wp_brand_lock');
    // The connection to WPMaven: the site's keys, its tokens, its id with
    // WPMaven and the visitor statistics' id. Nothing reaches WPMaven from a
    // reinstall until an administrator connects again from the plugin's screen.
    foreach (['webmaven_wp_client_id', 'webmaven_wp_client_secret', 'webmaven_wp_access_token', 'webmaven_wp_refresh_token',
        'webmaven_wp_token_expires_at', 'webmaven_wp_authorization_code', 'webmaven_wp_instance_id', 'webmaven_wp_tracking_id',
        'webmaven_wp_account_user', 'webmaven_wp_api_url'] as $webmaven_connection_option) {
        delete_option($webmaven_connection_option);
    }
    // What the reports kept between two runs: the alert check's last view of the
    // administrators, plugins and theme, the customers waiting to be sent and
    // the last full send, and the AI crawlers' visit counts. The customers who
    // asked not to be sent stay on their list (webmaven_contact_sync_optouts),
    // so a later connect never sends them.
    foreach (['webmaven_known_admin_ids', 'webmaven_known_plugins', 'webmaven_known_theme', 'webmaven_last_daily_check',
        'webmaven_contact_sync_queue', 'webmaven_contact_sync_last_full', 'webmaven_ai_crawler_hits'] as $webmaven_report_option) {
        delete_option($webmaven_report_option);
    }
    // The application passwords the dashboard's connect screen made, deleted
    // now rather than by the hourly clean-up, which goes with the plugin.
    require_once __DIR__ . '/includes/class-webmaven-setup-password.php';
    WebMaven_Setup_Password::sweep(PHP_INT_MAX);
    wp_clear_scheduled_hook(WebMaven_Setup_Password::SWEEP_HOOK);
    // The site state read from the account (2026-10-05), its bookkeeping, and
    // the old local setup flag it replaced.
    delete_option('webmaven_wp_site_state');
    delete_transient('webmaven_wp_site_state_fresh');
    delete_transient('webmaven_wp_site_state_lock');
    delete_transient('webmaven_wp_site_state_refresh');
    delete_transient('webmaven_wp_agent_activated');
    delete_transient('webmaven_wp_agent_status_slot');
    delete_option('webmaven_wp_onboarding_completed');
    // The store currency the owner picked in the old setup wizard (1.2.15), and its report to WPMaven.
    delete_option('webmaven_store_currency_choice');
    // The old setup wizard's copy of the setup state (the account keeps it now).
    delete_option('webmaven_wp_options');
    delete_option('webmaven_wp_onboarding');
    wp_clear_scheduled_hook('webmaven_store_currency_report');
    // Intrusion detection (1.2.23): its bookkeeping, its cache and its two events.
    foreach (['webmaven_sec_scanned_version', 'webmaven_sec_report_queue', 'webmaven_sec_reported',
        'webmaven_sec_known_admins', 'webmaven_sec_core_state', 'webmaven_sec_uploads_state'] as $webmaven_sec_option) {
        delete_option($webmaven_sec_option);
    }
    delete_transient('webmaven_sec_core_checksums');
    delete_transient('webmaven_sec_login_failures');
    wp_clear_scheduled_hook('webmaven_security_scan');
    wp_clear_scheduled_hook('webmaven_security_report_flush');
    // The log's pauses for a line that repeats (WebMaven_Log::THROTTLED), and the
    // day's pause after the messages tables could not be created.
    foreach (['webmaven_log_unreachable', 'webmaven_log_refused', 'webmaven_log_contacts', 'webmaven_log_consent',
        'webmaven_leads_install_failed'] as $webmaven_transient) {
        delete_transient($webmaven_transient);
    }
    // Edit previews (2026-10-05): the staged changes and the hourly clean-up.
    $webmaven_previews = get_option('wpmaven_preview_index', []);
    foreach (is_array($webmaven_previews) ? array_keys($webmaven_previews) : [] as $webmaven_preview_id) {
        delete_option('wpmaven_preview_' . $webmaven_preview_id);
    }
    delete_option('wpmaven_preview_index');
    wp_clear_scheduled_hook('webmaven_preview_cleanup');
    // Form messages (WebMaven_Leads): the daily clean-up goes with the plugin.
    // The messages stay unless the owner chose to remove the plugin's data when
    // it is deleted (Messages settings); then both tables and their settings go.
    wp_clear_scheduled_hook('webmaven_leads_purge');
    if (get_option('webmaven_remove_data_on_uninstall')) {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wpmaven_lead_events')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own messages tables when the owner chose to remove its data; nothing caches them
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wpmaven_leads')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own messages tables when the owner chose to remove its data; nothing caches them
        delete_option('webmaven_leads_db_version');
        delete_option('webmaven_leads_retention_days');
        // The business details the site's WPMaven theme shows (webmaven_var_*,
        // webmaven_biz_*) go with the rest of the plugin's data only then: a
        // theme WPMaven made keeps showing them after the plugin is deleted.
        webmaven_uninstall_delete_options_like(['webmaven_var_', 'webmaven_biz_']);
        delete_option('webmaven_remove_data_on_uninstall');
    }
    // The edition move's bookkeeping, WPMaven Payments' settings (its account,
    // key and on/off, and the notice of the last account change), and the store
    // currency's journal, report and locks.
    delete_option('webmaven_edition_move');
    webmaven_uninstall_delete_options_like(['webmaven_payments_', 'webmaven_store_currency_']);
    // The marks of two one-time tidy-ups, the signed calls' used ids (one row
    // each, and the list earlier releases kept), and the answers kept for a
    // call sent twice (15 minutes each).
    delete_option('webmaven_wp_legacy_backups_autoload_off');
    delete_option('webmaven_wp_theme_mod_junk_deleted');
    webmaven_uninstall_delete_options_like(['webmaven_webhook_jti_']);
    delete_transient('webmaven_webhook_nonces');
    webmaven_uninstall_delete_transients_like('webmaven_idem_');
}

}

if (!function_exists('webmaven_uninstall_delete_transients_like')) {
/** Deletes the transients (kept in the options table) whose names start with $prefix. */
function webmaven_uninstall_delete_transients_like($prefix) {
    global $wpdb;
    $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('_transient_' . $prefix) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall lists the plugin's own transients by their prefix, which no WordPress function lists; each is then deleted through delete_transient
    foreach ((array) $names as $name) {
        delete_transient(substr((string) $name, strlen('_transient_')));
    }
}
}

if (!function_exists('webmaven_uninstall_delete_options_like')) {
/** Deletes the options whose names start with one of $prefixes. */
function webmaven_uninstall_delete_options_like(array $prefixes) {
    global $wpdb;
    foreach ($prefixes as $prefix) {
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($prefix) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall lists the plugin's own options by their prefix, which no WordPress function lists; each is then deleted through delete_option
        foreach ((array) $names as $name) {
            delete_option((string) $name);
        }
    }
}
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $webmaven_site_id) {
        switch_to_blog((int) $webmaven_site_id);
        webmaven_uninstall_site();
        restore_current_blog();
    }
} else {
    webmaven_uninstall_site();
}

// Each user's own WPMaven settings (one table for a whole network): the
// chat panel's old preferences, focus mode, the dismissed notices, the tours
// and the arrival from the dashboard, and the store's notices.
foreach (['wpai_user_prefs', 'webmaven_focus_mode', 'webmaven_connect_notice_dismissed', 'webmaven_payments_notice_dismissed', 'webmaven_payments_proposal_dismissed',
    '_webmaven_arrived_from_dashboard', 'wpmaven_store_notices'] as $webmaven_user_meta) {
    delete_metadata('user', 0, $webmaven_user_meta, '', true);
}
global $wpdb;
$webmaven_tour_keys = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like('_webmaven_tour_') . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall lists the plugin's own user settings by their prefix, which no WordPress function lists; each is then deleted through delete_metadata
foreach ((array) $webmaven_tour_keys as $webmaven_tour_key) {
    delete_metadata('user', 0, (string) $webmaven_tour_key, '', true);
}
