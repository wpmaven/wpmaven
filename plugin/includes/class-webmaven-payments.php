<?php
/**
 * WPMaven Payments (2026-10-01): the store side of the business's Stripe
 * account, which the WPMaven API runs (its payment account service and the
 * site payment routes).
 *
 * The site never holds a Stripe secret and never decides that an order is
 * paid. The flow:
 *
 *  1. The buyer places the order with the "Card or wallet" gateway
 *     (WebMaven_Payments_Gateway, also offered in the block checkout). The
 *     order stays pending and the buyer lands on the order's pay page.
 *  2. The pay page asks the API for a payment (POST /sites/payments/intents
 *     with the order id and key). The API reads the order back from this site
 *     (store_order_read), checks it, and answers the client secret and the
 *     platform's publishable key. Stripe's Payment Element confirms the
 *     payment in the buyer's browser (3D Secure included).
 *  3. Stripe tells the API, and the API sends order_mark_paid
 *     (capabilities/payments.php), the only place an order is marked paid.
 *     Meanwhile the order-received page says "Confirming your payment" and
 *     polls this plugin's order-status route.
 *
 * Refunds made in WP admin go to the API (process_refund), and so do orders
 * the owner cancels. Settings live in webmaven_payments_* options: a call's
 * payments_configure turns payments off at once, and turning them on or
 * naming another Stripe account only stores a proposal, which the owner
 * applies in wp-admin ("Use this account", the payments/confirm route); the
 * self-protection already refuses generic writes to them (OPTION_NAMESPACE
 * covers webmaven_*).
 *
 * Print-on-demand products (meta _webmaven_pod_product, written by
 * woocommerce_create_product) can only be paid this way: they are not
 * purchasable while payments are off, and a checkout holding one offers
 * this gateway only.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-webmaven-log.php';
require_once __DIR__ . '/class-webmaven-visitor-words.php';

final class WebMaven_Payments {

    const GATEWAY_ID = 'webmaven_payments';

    const OPTION_ENABLED = 'webmaven_payments_enabled';
    const OPTION_PUBLISHABLE_KEY = 'webmaven_payments_publishable_key';
    const OPTION_ACCOUNT_ID = 'webmaven_payments_account_id';

    /** Same meta as WebMaven_Webhook_Actions::POD_PRODUCT_META. */
    const POD_PRODUCT_META = '_webmaven_pod_product';

    /** Order meta: every Stripe refund id already recorded on the order. */
    const REFUND_IDS_META = '_webmaven_refund_ids';

    /** Order meta: a WP-admin refund on its way to the API ({amount, at}). */
    const REFUND_PENDING_META = '_webmaven_refund_pending';

    /** How long a WP-admin refund waits for its id before the marker is stale. */
    const REFUND_PENDING_TTL = 600;

    const ROUTE_NAMESPACE = 'webmaven_wp/v1';
    const STATUS_ROUTE = '/payments/order-status';

    /** Stripe.js is always loaded from Stripe, never self-hosted (PCI). */
    const STRIPE_JS = 'https://js.stripe.com/v3/';

    const PUBLISHABLE_KEY_PATTERN = '/^pk_(?:test|live)_[A-Za-z0-9]{10,}$/';
    const CLIENT_SECRET_PATTERN = '/^pi_[A-Za-z0-9]+_secret_[A-Za-z0-9]+$/';
    const ACCOUNT_PATTERN = '/^acct_[A-Za-z0-9]{6,}$/';

    /** Buyer copy (checkout and pay page). */
    const TITLE = 'Card or wallet';
    const DESCRIPTION = 'Pay securely by card, Apple Pay or Google Pay. Payments are processed by Stripe.';
    const START_FAILED = 'We could not start the payment. Please try again in a moment.';

    /** The buyer's words in the site's language (the constants above are the English ones). */
    public static function words(string $key, string $language = ''): string {
        return WebMaven_Visitor_Words::get($key, $language);
    }

    /** The words the browser shows on the pay page and the order-received page, when they are not English. */
    private static function browser_words(array $keys): string {
        if (WebMaven_Visitor_Words::current() === 'en') {
            return '';
        }
        $out = [];
        foreach ($keys as $name => $key) {
            $out[$name] = self::words($key);
        }
        return ' data-wm-words="' . esc_attr((string) wp_json_encode($out)) . '"';
    }

    /** Tests replace the API client (a callable returning an object with make_request). */
    public static $api_factory = null;

    public static function init(): void {
        add_action('plugins_loaded', [__CLASS__, 'load_gateway'], 11);
        add_filter('woocommerce_payment_gateways', [__CLASS__, 'register_gateway']);
        add_action('woocommerce_blocks_payment_method_type_registration', [__CLASS__, 'register_blocks']);
        add_filter('woocommerce_is_purchasable', [__CLASS__, 'filter_purchasable'], 20, 2);
        add_filter('woocommerce_variation_is_purchasable', [__CLASS__, 'filter_purchasable'], 20, 2);
        add_filter('woocommerce_available_payment_gateways', [__CLASS__, 'filter_gateways'], 100);
        add_action('woocommerce_order_status_cancelled', [__CLASS__, 'on_cancelled'], 10, 2);
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
        add_action('woocommerce_email_before_order_table', [__CLASS__, 'email_tracking'], 10, 4);
        add_action('admin_notices', [__CLASS__, 'account_change_notice']);
        add_action('admin_post_' . self::DISMISS_ACTION, [__CLASS__, 'dismiss_account_change']);
        add_action('admin_post_' . self::DISMISS_PROPOSAL_ACTION, [__CLASS__, 'dismiss_proposal_notice']);
    }

    // ── A proposed account, which the owner confirms ────────────────────────

    /** The account WPMaven proposed and the owner has not confirmed yet: {account_id, publishable_key, mode, at}. */
    const OPTION_PROPOSAL = 'webmaven_payments_proposal';

    /** What payments_configure answers while a proposal waits for the owner. */
    const PENDING_OWNER = 'pending_owner';

    const PROPOSAL_ROUTE = '/payments/proposal';
    const CONFIRM_ROUTE = '/payments/confirm';

    /**
     * Keeps $account (with the platform's publishable key) as a proposal:
     * nothing card payments use changes until the owner confirms it
     * (confirm_proposal). The same proposal again keeps its time.
     */
    public static function propose(string $account, string $key): array {
        $current = self::proposal();
        if ($current && $current['account_id'] === $account && $current['publishable_key'] === $key) {
            return $current;
        }
        $proposal = [
            'account_id' => $account,
            'publishable_key' => $key,
            'mode' => strpos($key, 'pk_live_') === 0 ? 'live' : 'test',
            'at' => time(),
        ];
        update_option(self::OPTION_PROPOSAL, $proposal, false);
        return $proposal;
    }

    /** The waiting proposal, or null. */
    public static function proposal() {
        $p = get_option(self::OPTION_PROPOSAL, null);
        if (!is_array($p) || !is_string($p['account_id'] ?? null) || !preg_match(self::ACCOUNT_PATTERN, $p['account_id'])
            || !is_string($p['publishable_key'] ?? null) || !preg_match(self::PUBLISHABLE_KEY_PATTERN, $p['publishable_key'])) {
            return null;
        }
        return $p;
    }

    /** The proposal goes (turning payments off, or a confirmation). */
    public static function clear_proposal(): void {
        delete_option(self::OPTION_PROPOSAL);
    }

    /**
     * The owner's "Use this account": the proposed account, with its key,
     * becomes the one card payments go to, and payments are on. Answers the
     * account applied, or null when nothing waits. The owner made the change
     * themselves: no email and no change notice.
     */
    public static function confirm_proposal() {
        $p = self::proposal();
        if (!$p) {
            return null;
        }
        update_option(self::OPTION_PUBLISHABLE_KEY, $p['publishable_key']);
        update_option(self::OPTION_ACCOUNT_ID, $p['account_id']);
        update_option(self::OPTION_ENABLED, 'yes');
        self::clear_proposal();
        delete_option(self::OPTION_ACCOUNT_CHANGE);
        return $p;
    }

    /** Who may see and confirm a proposal: someone who runs the store (WooCommerce's manage_woocommerce), signed in. */
    public static function can_confirm() {
        if (function_exists('is_user_logged_in') && is_user_logged_in() && current_user_can('manage_woocommerce')) {
            return true;
        }
        return new WP_Error('rest_forbidden', __('Only someone who runs the store can confirm where card payments go.', 'wpmaven-ai'), ['status' => function_exists('rest_authorization_required_code') ? rest_authorization_required_code() : 403]);
    }

    /** GET payments/proposal: {proposal: {account_last4, mode, proposedAt} | null}. */
    public static function proposal_route($request = null) {
        $p = self::proposal();
        return new WP_REST_Response(['success' => true, 'data' => ['proposal' => $p ? [
            'account_last4' => self::account_tail($p['account_id']),
            'mode' => $p['mode'] === 'live' ? 'live' : 'test',
            'proposedAt' => gmdate('c', (int) $p['at']),
        ] : null]]);
    }

    /** POST payments/confirm: the proposal applied, {confirmed: true, account_last4}; 409 when none waits. */
    public static function confirm_route($request = null) {
        $p = self::confirm_proposal();
        if (!$p) {
            return new WP_REST_Response(['success' => false, 'code' => 'NO_PROPOSAL', 'error' => __('There is no Stripe account waiting for your confirmation.', 'wpmaven-ai')], 409);
        }
        return new WP_REST_Response(['success' => true, 'data' => ['confirmed' => true, 'account_last4' => self::account_tail($p['account_id'])]]);
    }

    /** The sentence of the notice while a proposal waits. */
    public static function proposal_sentence(array $proposal): string {
        /* translators: %s: the last four characters of a Stripe account id. */
        return sprintf(__('WPMaven set up card payments to the Stripe account ending %s. Confirm it to start taking card payments.', 'wpmaven-ai'), self::account_tail((string) $proposal['account_id']));
    }

    /**
     * Card payments were turned off by WPMaven: every administrator sees it
     * until they dismiss it (account_change_notice).
     */
    public static function record_turned_off(string $previous): void {
        // Turned on again later, even with the same account, is told again.
        if ($previous !== '') {
            delete_option(self::notice_claim_option($previous));
        }
        update_option(self::OPTION_ACCOUNT_CHANGE, ['account' => '', 'previous' => $previous, 'at' => time(), 'emailed' => false, 'off' => true], false);
    }

    // ── A change of the account card payments go to ─────────────────────────

    /** The last change of the Stripe account: {account, previous, at, emailed}. */
    const OPTION_ACCOUNT_CHANGE = 'webmaven_payments_account_change';

    /** User meta: the change (its time) an administrator dismissed. */
    const NOTICE_DISMISSED_META = 'webmaven_payments_notice_dismissed';

    const DISMISS_ACTION = 'webmaven_dismiss_payments_notice';

    /** User meta: the proposal (its time) an administrator dismissed the notice of; it still waits on the Payments screen. */
    const PROPOSAL_DISMISSED_META = 'webmaven_payments_proposal_dismissed';

    const DISMISS_PROPOSAL_ACTION = 'webmaven_dismiss_payments_proposal';

    /**
     * Records that card payments now go to $account (the account before was
     * $previous) when it is a change, and tells the site's owner: a notice
     * every administrator sees in wp-admin until they dismiss it, and one
     * email to the site's admin address.
     */
    public static function record_account_change(string $previous, string $account): void {
        if ($account === '' || $account === $previous) {
            return;
        }
        // Several requests can apply the same account at the same moment
        // (WPMaven once sent one per Stripe event, Dec 11, 2026): each read
        // the options before the others had written, so each saw a change
        // and the owner got three emails. Only the request that claims the
        // account records the change and writes to the owner.
        if (!self::claim_account_notice($account, $previous)) {
            return;
        }
        $change = ['account' => $account, 'previous' => $previous, 'at' => time(), 'emailed' => false];
        update_option(self::OPTION_ACCOUNT_CHANGE, $change, false);
        $to = (string) get_option('admin_email', '');
        if ($to !== '' && is_email($to)) {
            $sent = wp_mail($to, self::account_change_subject($change), self::account_change_sentence($change, false) . "\n\n" . self::account_change_advice($change));
            if ($sent) {
                $change['emailed'] = true;
                update_option(self::OPTION_ACCOUNT_CHANGE, $change, false);
            }
        }
    }

    /** Option name prefix: the notice about one account was claimed by a request (its value is the time). */
    const NOTICE_CLAIM_PREFIX = 'webmaven_payments_notice_claim_';

    /** The option that marks the notice about $account as taken. */
    public static function notice_claim_option(string $account): string {
        return self::NOTICE_CLAIM_PREFIX . substr(md5($account), 0, 16);
    }

    /**
     * True for the one request that tells the owner about $account.
     * add_option creates the option only when it does not exist yet, so of
     * several requests at once a single one gets true. The claim of the
     * account before is dropped: going back to it later is a change again.
     */
    private static function claim_account_notice(string $account, string $previous): bool {
        if (!add_option(self::notice_claim_option($account), time(), '', false)) {
            return false;
        }
        if ($previous !== '') {
            delete_option(self::notice_claim_option($previous));
        }
        return true;
    }

    /** Card payments are on for the first time: there was no account before. */
    private static function first_account(array $change): bool {
        return empty($change['off']) && (string) ($change['previous'] ?? '') === '';
    }

    /** The last four characters of an account id. */
    public static function account_tail(string $account): string {
        return substr($account, -4);
    }

    /** The subject of the email. */
    public static function account_change_subject(array $change = []): string {
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        if ($change && self::first_account($change)) {
            /* translators: %s: the site's name. */
            return sprintf(__('%s: you can now take card payments', 'wpmaven-ai'), $site);
        }
        /* translators: %s: the site's name. */
        return sprintf(__('%s: card payments now go to another Stripe account', 'wpmaven-ai'), $site);
    }

    /** "Card payments now go to the Stripe account ending in 1234, set by WPMaven on <date>." (and the one before). */
    public static function account_change_sentence(array $change, bool $html = true): string {
        $date = wp_date((string) get_option('date_format', 'F j, Y'), (int) ($change['at'] ?? time()));
        if (!empty($change['off'])) {
            /* translators: %s: a date. */
            $off = sprintf(__('Card payments were turned off by WPMaven on %s.', 'wpmaven-ai'), $date);
            return $html ? esc_html($off) : $off;
        }
        // The owner has just set up payments: plain words, no account id.
        if (self::first_account($change)) {
            /* translators: %s: a date. */
            $first = sprintf(__('You can now take card payments (set up with WPMaven on %s). Customers pay by card at checkout, and the money is paid out to your bank account.', 'wpmaven-ai'), $date);
            return $html ? esc_html($first) : $first;
        }
        /* translators: 1: the last four characters of a Stripe account id, 2: a date. */
        $text = sprintf(__('Card payments now go to the Stripe account ending in %1$s, set by WPMaven on %2$s.', 'wpmaven-ai'), self::account_tail((string) ($change['account'] ?? '')), $date);
        $previous = (string) ($change['previous'] ?? '');
        if ($previous !== '') {
            /* translators: %s: the last four characters of a Stripe account id. */
            $text .= ' ' . sprintf(__('Before, they went to the account ending in %s.', 'wpmaven-ai'), self::account_tail($previous));
        }
        return $html ? esc_html($text) : $text;
    }

    /** What to do when the owner did not ask for it. */
    public static function account_change_advice(array $change = []): string {
        if ($change && self::first_account($change)) {
            return __('If you did not set up payments yourself, turn off "Card or wallet" under WooCommerce, Settings, Payments, and contact WPMaven support.', 'wpmaven-ai');
        }
        return __('If you did not ask for this change, turn off "Card or wallet" under WooCommerce, Settings, Payments, and contact WPMaven support.', 'wpmaven-ai');
    }

    /** admin_notices: the change, for administrators who have not dismissed it. */
    public static function account_change_notice(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        // A proposal waits for the owner: shown until it is confirmed or
        // dropped, or until this administrator dismisses the notice (the
        // proposal still waits on the Payments screen).
        $proposal = self::proposal();
        if ($proposal && (int) get_user_meta(get_current_user_id(), self::PROPOSAL_DISMISSED_META, true) !== (int) ($proposal['at'] ?? 0)) {
            $screen = admin_url('admin.php?page=webmaven-dashboard#payments');
            $hide = wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS_PROPOSAL_ACTION), self::DISMISS_PROPOSAL_ACTION);
            echo '<div class="notice notice-info"><p>' . esc_html(self::proposal_sentence($proposal)) . ' <a href="' . esc_url($screen) . '">' . esc_html__('Review it in WPMaven', 'wpmaven-ai') . '</a></p>'
                . '<p><a href="' . esc_url($hide) . '">' . esc_html__('Dismiss', 'wpmaven-ai') . '</a></p></div>';
        }
        $change = get_option(self::OPTION_ACCOUNT_CHANGE, null);
        if (!is_array($change) || (empty($change['account']) && empty($change['off']))) {
            return;
        }
        if ((int) get_user_meta(get_current_user_id(), self::NOTICE_DISMISSED_META, true) === (int) ($change['at'] ?? 0)) {
            return;
        }
        $dismiss = wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS_ACTION), self::DISMISS_ACTION);
        $advice = empty($change['off']) ? ' ' . self::account_change_advice($change) : '';
        echo '<div class="notice ' . (self::first_account($change) ? 'notice-success' : 'notice-warning') . '"><p>' . esc_html(self::account_change_sentence($change, false) . $advice) . '</p><p><a href="' . esc_url($dismiss) . '">' . esc_html__('Dismiss', 'wpmaven-ai') . '</a></p></div>';
    }

    /** admin-post: the administrator dismisses the notice of this change. */
    public static function dismiss_account_change(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to do this.', 'wpmaven-ai'), 403);
        }
        check_admin_referer(self::DISMISS_ACTION);
        $change = get_option(self::OPTION_ACCOUNT_CHANGE, null);
        if (is_array($change)) {
            update_user_meta(get_current_user_id(), self::NOTICE_DISMISSED_META, (int) ($change['at'] ?? 0));
        }
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }

    /** admin-post: the administrator hides the notice of the waiting proposal (it stays on the Payments screen). */
    public static function dismiss_proposal_notice(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to do this.', 'wpmaven-ai'), 403);
        }
        check_admin_referer(self::DISMISS_PROPOSAL_ACTION);
        $proposal = self::proposal();
        if ($proposal) {
            update_user_meta(get_current_user_id(), self::PROPOSAL_DISMISSED_META, (int) ($proposal['at'] ?? 0));
        }
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }

    // ── Settings ────────────────────────────────────────────────────────────

    /** The platform's publishable key, or '' when none (or not a publishable key) is stored. */
    public static function publishable_key(): string {
        $key = trim((string) get_option(self::OPTION_PUBLISHABLE_KEY, ''));
        return preg_match(self::PUBLISHABLE_KEY_PATTERN, $key) ? $key : '';
    }

    /** On, with a key to load Stripe with. */
    public static function enabled(): bool {
        return get_option(self::OPTION_ENABLED, 'no') === 'yes' && self::publishable_key() !== '';
    }

    // ── Gateway registration ────────────────────────────────────────────────

    public static function load_gateway(): void {
        if (class_exists('WC_Payment_Gateway') && !class_exists('WebMaven_Payments_Gateway')) {
            require_once __DIR__ . '/class-webmaven-payments-gateway.php';
        }
    }

    public static function register_gateway($methods) {
        self::load_gateway();
        if (class_exists('WebMaven_Payments_Gateway')) {
            $methods[] = 'WebMaven_Payments_Gateway';
        }
        return $methods;
    }

    public static function register_blocks($registry): void {
        if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
            return;
        }
        require_once __DIR__ . '/class-webmaven-payments-blocks.php';
        $registry->register(new WebMaven_Payments_Blocks());
    }

    // ── Print-on-demand products ────────────────────────────────────────────

    /** True for a print-on-demand product, or a variation of one. */
    public static function is_pod_product($product): bool {
        if (!is_object($product) || !method_exists($product, 'get_id')) {
            return false;
        }
        $parent = method_exists($product, 'get_parent_id') ? (int) $product->get_parent_id() : 0;
        $id = $parent > 0 ? $parent : (int) $product->get_id();
        return $id > 0 && (string) get_post_meta($id, self::POD_PRODUCT_META, true) !== '';
    }

    /** A print-on-demand product can only be bought once payments are on. */
    public static function filter_purchasable($purchasable, $product) {
        if ($purchasable && !self::enabled() && self::is_pod_product($product)) {
            return false;
        }
        return $purchasable;
    }

    /** True when the cart, or the order being paid, holds a print-on-demand product. */
    public static function pod_in_checkout(): bool {
        if (function_exists('WC')) {
            $wc = WC();
            if (is_object($wc) && isset($wc->cart) && is_object($wc->cart)) {
                foreach ((array) $wc->cart->get_cart() as $line) {
                    if (self::is_pod_product($line['data'] ?? null)) {
                        return true;
                    }
                }
            }
        }
        $pay = isset($GLOBALS['wp']) && is_object($GLOBALS['wp']) ? ($GLOBALS['wp']->query_vars['order-pay'] ?? null) : null;
        if ($pay && function_exists('wc_get_order')) {
            $order = wc_get_order(absint($pay));
            if ($order) {
                foreach ($order->get_items('line_item') as $item) {
                    if (self::is_pod_product($item->get_product())) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * A checkout holding a print-on-demand product offers WPMaven Payments
     * only: the order must be paid where the API can check it and print it.
     */
    public static function filter_gateways($gateways) {
        if (!is_array($gateways) || (is_admin() && !wp_doing_ajax())) {
            return $gateways;
        }
        if (!self::pod_in_checkout()) {
            return $gateways;
        }
        return isset($gateways[self::GATEWAY_ID]) ? [self::GATEWAY_ID => $gateways[self::GATEWAY_ID]] : [];
    }

    // ── The API ─────────────────────────────────────────────────────────────

    private static function api() {
        if (is_callable(self::$api_factory)) {
            return call_user_func(self::$api_factory);
        }
        return new WebMaven_WP_API_Client();
    }

    /**
     * The visitor word for a payment that could not start, by the API's code:
     * an order the store cannot take (its contents, its address), an item
     * that cannot be ordered, a store that takes no payments now; anything
     * else (an answer missing, a connection error) is "try again in a moment".
     */
    public static function start_failure_word($response): string {
        $code = is_array($response) && is_string($response['code'] ?? null) ? $response['code'] : '';
        if ($code === '' && is_array($response) && is_array($response['data'] ?? null) && is_string($response['data']['code'] ?? null)) {
            $code = $response['data']['code'];
        }
        switch ($code) {
            case 'ORDER_NOT_PAYABLE':
                return 'pay_not_payable';
            case 'POD_UNMAPPED':
                return 'pay_item_unavailable';
            case 'PAYMENTS_INACTIVE':
            case 'MARGIN_TOO_LOW':
                return 'pay_unavailable';
            default:
                return 'pay_start_failed';
        }
    }

    /** The API's sentence when it gave one, else $fallback. */
    private static function api_error($response, string $fallback): string {
        $error = is_array($response) ? ($response['error'] ?? '') : '';
        return is_string($error) && trim($error) !== '' ? trim($error) : $fallback;
    }

    /** An amount as WooCommerce writes it ("29.00"). */
    public static function money($amount): string {
        return (string) wc_format_decimal($amount, wc_get_price_decimals());
    }

    // ── The pay page ────────────────────────────────────────────────────────

    /**
     * Ask the API for the order's payment. Never logged: the answer carries
     * the client secret, so the request goes with $log_payload = false.
     *
     * stripe_account is set when the payment lives on the business's own
     * Stripe account (a direct charge, for a business that linked the Stripe
     * account it already had): Stripe.js must then confirm it there.
     *
     * @return array{ok: bool, error?: string, client_secret?: string, publishable_key?: string, stripe_account?: string}
     */
    public static function start_payment($order): array {
        $response = self::api()->make_request('/sites/payments/intents', 'POST', [
            'orderId' => (int) $order->get_id(),
            'orderKey' => (string) $order->get_order_key(),
        ], null, 30, 0, false);
        if (!is_array($response) || empty($response['success'])) {
            // The buyer reads the plugin's own words in the page's language: never the API's sentence (English,
            // written for the store) nor a connection error's text (phase 6, multilingual sites 18.8).
            if (class_exists('WebMaven_Log')) {
                WebMaven_Log::write('the payment of order ' . (int) $order->get_id() . ' did not start: ' . mb_substr(self::api_error($response, 'no answer'), 0, 200));
            }
            return ['ok' => false, 'error' => self::words(self::start_failure_word($response))];
        }
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $secret = (string) ($data['clientSecret'] ?? '');
        $key = (string) ($data['publishableKey'] ?? '');
        $account = $data['stripeAccount'] ?? null;
        $account = is_string($account) ? trim($account) : '';
        if (!preg_match(self::CLIENT_SECRET_PATTERN, $secret) || !preg_match(self::PUBLISHABLE_KEY_PATTERN, $key)
            || ($account !== '' && !preg_match(self::ACCOUNT_PATTERN, $account))) {
            return ['ok' => false, 'error' => self::words('pay_start_failed')];
        }
        return ['ok' => true, 'client_secret' => $secret, 'publishable_key' => $key, 'stripe_account' => $account];
    }

    private static function enqueue_checkout_script(): void {
        wp_enqueue_script('webmaven-stripe-js', self::STRIPE_JS, [], null, true); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Stripe.js must load from Stripe's own address, which Stripe versions itself, so no ?ver= is added
        wp_enqueue_script(
            'webmaven-payments-checkout',
            WEBMAVEN_WP_URL . 'includes/webmaven-payments-checkout.js',
            ['webmaven-stripe-js'],
            WEBMAVEN_WP_VERSION,
            true
        );
    }

    /** The markup the pay page and the thank-you page print (wp_kses at the echo). */
    public static function page_html(): array {
        $common = ['class' => true, 'role' => true, 'hidden' => true, 'data-*' => true];
        return [
            'div' => $common,
            'p' => $common,
            'strong' => [],
            'a' => ['href' => true] + $common,
            'button' => ['type' => true, 'disabled' => true] + $common,
        ];
    }

    /** The pay page: Stripe's Payment Element for this order, or the reason it cannot open. */
    public static function receipt_html($order): string {
        if (!$order || $order->get_payment_method() !== self::GATEWAY_ID) {
            return '';
        }
        if ($order->is_paid()) {
            return '<p class="wm-pay__done">' . esc_html(self::words('pay_paid')) . '</p>';
        }
        $start = self::start_payment($order);
        if (!$start['ok']) {
            return '<div class="wm-pay"><p class="wm-pay__error" role="alert">' . esc_html($start['error']) . '</p></div>';
        }
        self::enqueue_checkout_script();
        return '<div class="wm-pay" data-wm-pay'
            . ' data-publishable-key="' . esc_attr($start['publishable_key']) . '"'
            . ' data-client-secret="' . esc_attr($start['client_secret']) . '"'
            . ($start['stripe_account'] !== '' ? ' data-stripe-account="' . esc_attr($start['stripe_account']) . '"' : '')
            . ' data-return-url="' . esc_attr($order->get_checkout_order_received_url()) . '"'
            . self::browser_words(['failed' => 'pay_js_failed', 'load_failed' => 'pay_js_load_failed']) . '>'
            . '<div class="wm-pay__element"></div>'
            . '<p class="wm-pay__error" role="alert" hidden></p>'
            . '<button type="button" class="button alt wm-pay__submit" disabled>' . esc_html(self::words('pay_now')) . '</button>'
            . '<p class="wm-pay__note">' . esc_html(self::words('pay_note')) . '</p>'
            . '</div>';
    }

    /** The order-received page while the payment is being confirmed. */
    public static function thankyou_html($order, array $query = []): string {
        if (!$order || $order->get_payment_method() !== self::GATEWAY_ID || $order->is_paid()) {
            return '';
        }
        if (($query['redirect_status'] ?? '') === 'failed' || $order->get_status() === 'failed') {
            return '<div class="wm-pay-confirming wm-pay-confirming--failed" role="status"><p>'
                . esc_html(self::words('pay_failed'))
                . ' <a href="' . esc_url($order->get_checkout_payment_url(true)) . '">' . esc_html(self::words('pay_retry')) . '</a></p></div>';
        }
        if (!in_array($order->get_status(), ['pending', 'on-hold'], true)) {
            return '';
        }
        self::enqueue_checkout_script();
        $url = add_query_arg(
            ['order_id' => (int) $order->get_id(), 'key' => (string) $order->get_order_key()],
            rest_url(self::ROUTE_NAMESPACE . self::STATUS_ROUTE)
        );
        return '<div class="wm-pay-confirming" role="status" data-wm-pay-status="' . esc_attr($url) . '"'
            . ' data-retry-url="' . esc_attr($order->get_checkout_payment_url(true)) . '"'
            . self::browser_words(['slow' => 'pay_js_slow']) . '>'
            . '<p><strong>' . esc_html(self::words('pay_confirming')) . '</strong></p>'
            . '<p class="wm-pay-confirming__detail">' . esc_html(self::words('pay_confirming_detail')) . '</p>'
            . '</div>';
    }

    // ── Tracking in the "order complete" email ──────────────────────────────

    /**
     * The first parcel completes the order, and WooCommerce's "order complete"
     * email carries its tracking (order_shipped then keeps its own note
     * private, so the buyer gets one email, not two).
     */
    public static function email_tracking($order, $sent_to_admin = false, $plain_text = false, $email = null): void {
        if ($sent_to_admin || !is_object($email) || ($email->id ?? '') !== 'customer_completed_order'
            || !is_object($order) || $order->get_payment_method() !== self::GATEWAY_ID) {
            return;
        }
        $shipments = $order->get_meta('_webmaven_tracking', true);
        if (!is_array($shipments) || !$shipments) {
            return;
        }
        foreach ($shipments as $shipment) {
            if (!is_array($shipment)) {
                continue;
            }
            $line = self::tracking_line($shipment);
            $url = (string) ($shipment['tracking_url'] ?? '');
            if ($plain_text) {
                echo esc_html($line) . ($url !== '' ? ' ' . esc_url_raw($url) : '') . "\n\n";
            } else {
                echo '<p>' . esc_html($line) . ($url !== '' ? ' <a href="' . esc_url($url) . '">' . esc_html(self::words('track_link')) . '</a>' : '') . '</p>';
            }
        }
    }

    /** "Your order is on its way with DHL. Tracking number: JD0001.", in the site's language or the one given. */
    public static function tracking_line(array $shipment, string $language = ''): string {
        $carrier = trim((string) ($shipment['carrier'] ?? ''));
        $number = trim((string) ($shipment['tracking_number'] ?? ''));
        $line = $carrier !== ''
            ? WebMaven_Visitor_Words::with('track_on_way_with', $carrier, $language)
            : WebMaven_Visitor_Words::get('track_on_way', $language);
        return $line . ($number !== '' ? WebMaven_Visitor_Words::with('track_number', $number, $language) : '');
    }

    // ── Order status for the order-received page ────────────────────────────

    public static function register_routes(): void {
        // Only a store has orders to answer for. rest_api_init runs after
        // every plugin has loaded, so WooCommerce is known by then.
        if (!function_exists('wc_get_order')) {
            return;
        }
        register_rest_route(self::ROUTE_NAMESPACE, self::STATUS_ROUTE, [
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => [__CLASS__, 'order_status'],
        ]);
        // The owner's own confirmation of a proposed account: their signed-in
        // session and its REST nonce, with the store's capability.
        register_rest_route(self::ROUTE_NAMESPACE, self::PROPOSAL_ROUTE, [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'can_confirm'],
            'callback' => [__CLASS__, 'proposal_route'],
        ]);
        register_rest_route(self::ROUTE_NAMESPACE, self::CONFIRM_ROUTE, [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'can_confirm'],
            'callback' => [__CLASS__, 'confirm_route'],
        ]);
    }

    /**
     * {status, paid, failed} for an order paid with this gateway, when the
     * caller holds its order key (the buyer's order-received link has it).
     */
    public static function order_status($request) {
        $order_id = absint($request->get_param('order_id'));
        $raw_key = $request->get_param('key');
        // An order key is WooCommerce's wc_order_ and letters or digits.
        $key = is_scalar($raw_key) ? sanitize_text_field((string) $raw_key) : '';
        $order = $order_id && function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        if (!$order || $key === '' || !hash_equals((string) $order->get_order_key(), $key)
            || $order->get_payment_method() !== self::GATEWAY_ID) {
            return new WP_REST_Response(['error' => 'Order not found.'], 404);
        }
        $status = (string) $order->get_status();
        return new WP_REST_Response([
            'status' => $status,
            'paid' => (bool) $order->is_paid(),
            'failed' => $status === 'failed',
        ], 200);
    }

    // ── Refunds and cancellations (WP admin -> API) ─────────────────────────

    /** @return array Stripe refund ids already on the order. */
    public static function refund_ids($order): array {
        $ids = $order->get_meta(self::REFUND_IDS_META, true);
        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    public static function remember_refund_id($order, string $refund_id): void {
        $ids = self::refund_ids($order);
        if (!in_array($refund_id, $ids, true)) {
            $ids[] = $refund_id;
            $order->update_meta_data(self::REFUND_IDS_META, $ids);
        }
    }

    /**
     * WP admin's refund: the API refunds through Stripe (and cancels the print
     * order when it can); WooCommerce records the refund itself. The id the
     * API answers is kept, so the API's own record of it is not added twice.
     *
     * @return true|WP_Error
     */
    public static function refund($order, $amount, string $reason = '') {
        if ($amount === null || (float) $amount <= 0) {
            return new WP_Error('webmaven_payments_refund', 'Enter an amount to refund.');
        }
        $value = self::money($amount);
        $order->update_meta_data(self::REFUND_PENDING_META, ['amount' => $value, 'at' => time()]);
        $order->save();
        $response = self::api()->make_request('/sites/payments/refunds', 'POST', [
            'orderId' => (int) $order->get_id(),
            'amount' => $value,
            'reason' => sanitize_text_field($reason),
        ], null, 30, 0, false);
        $order->delete_meta_data(self::REFUND_PENDING_META);
        if (!is_array($response) || empty($response['success'])) {
            $order->save();
            return new WP_Error('webmaven_payments_refund', self::api_error($response, 'The refund did not go through. Please try again.'));
        }
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $refund_id = sanitize_text_field((string) ($data['refundId'] ?? ''));
        if ($refund_id !== '') {
            self::remember_refund_id($order, $refund_id);
        }
        // The API says what Stripe keeps of its card fee (a decimal in the order currency, or null).
        $fee = $data['stripeFeeKept'] ?? null;
        $fee_note = '';
        if ((is_string($fee) || is_int($fee) || is_float($fee)) && is_numeric($fee) && (float) $fee > 0) {
            $fee_note = sprintf(' Stripe keeps its card fee of %s %s.', self::money($fee), (string) $order->get_currency());
        }
        $order->add_order_note(sprintf('Refund of %s sent to Stripe%s.', $value, $refund_id !== '' ? ' (' . $refund_id . ')' : '') . $fee_note);
        $order->save();
        return true;
    }

    /** The owner cancelled an order paid this way in WP admin: the API cancels the print order and refunds. */
    public static function on_cancelled($order_id, $order = null): void {
        try {
            $order = is_object($order) ? $order : wc_get_order($order_id);
            if (!$order || $order->get_payment_method() !== self::GATEWAY_ID) {
                return;
            }
            $response = self::api()->make_request('/sites/orders/cancelled', 'POST', ['orderId' => (int) $order->get_id()], null, 30, 0, false);
            if (!is_array($response) || empty($response['success'])) {
                WebMaven_Log::write('WPMaven did not take the cancellation of order ' . (int) $order->get_id() . ': ' . self::api_error($response, 'no answer'));
            }
        } catch (\Throwable $e) {
            WebMaven_Log::write('the cancellation of a paid order could not be sent: ' . $e->getMessage());
        }
    }
}

WebMaven_Payments::init();
