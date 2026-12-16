<?php
/**
 * WPMaven Payments commands (2026-10-01): the API's side of the store's
 * payments (its payment account service and the site payment routes).
 * Amounts are WooCommerce decimal strings in the order's currency. Results
 * arrive at the API wrapped in response.data.data.
 *
 *   payments_configure  {enabled, publishable_key, account_id}
 *     -> {configured: true, enabled}, or, turning payments on, naming
 *        another account, or a new publishable key where WPMaven's account
 *        does not hold the store's settings (WPMaven from WordPress.org),
 *        {status: 'pending_owner', account_last4}: the account waits for
 *        the owner's "Use this account" in wp-admin
 *   store_order_read    {order_id}
 *     -> {id, number, order_key, status, currency, total, subtotal,
 *         shipping_total, tax_total, discount_total, payment_method,
 *         customer_email, store_name, shipping: {name, company, address_1,
 *         address_2, city, state, postcode, country, phone, email},
 *         items: [{item_id, product_id, variation_id, name, quantity, total,
 *         tax, variant_key, pod, printful_product_id}]}
 *   order_mark_paid     {order_id, transaction_id}  -> {status}
 *   order_mark_failed   {order_id, reason}          -> {status, changed}
 *   order_shipped       {order_id, carrier, tracking_number, tracking_url} -> {status}
 *   order_record_refund {order_id, amount, reason, refund_id} -> {recorded}
 *
 * order_mark_paid is the only place an order of this gateway is marked paid
 * (payment_complete). Every command is idempotent: Stripe and the other
 * services redeliver events, and the API re-sends a command it got no answer to.
 *
 * Failures THROW (the webhook handler answers HTTP 500 with the message, which
 * the API reads as a failure), like class-webmaven-store-payments.php.
 * Listed in WebMaven_Capabilities, so the execute_command bridge
 * (webhook_<name>) cannot reach these.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-webmaven-remote-caps.php';

final class WebMaven_Cap_Payments {

    /** Order meta: every shipment the API reported ([{carrier, tracking_number, tracking_url}]). */
    const TRACKING_META = '_webmaven_tracking';

    const ACCOUNT_PATTERN = '/^acct_[A-Za-z0-9]{6,}$/';

    // ── payments_configure ──────────────────────────────────────────────────

    /**
     * Where card payments go is the owner's: a new account, or payments
     * turned on, is a proposal the owner confirms in wp-admin. Two answers
     * apply at once. Off: card payments through WPMaven stop (the API turns
     * them off when Stripe pauses the account or it is unlinked), which
     * never sends a payment anywhere else. The same account again: with the
     * store's settings (manage_woocommerce, the single plugin's account) the
     * platform's new publishable key is written; without them (WPMaven from
     * WordPress.org's account) an unchanged key is only confirmed, and a new
     * one is a proposal too.
     */
    public static function configure($params = [], $step_id = null) {
        if (!array_key_exists('enabled', $params) || !is_bool($params['enabled'])) {
            throw new Exception('payments_configure needs enabled (true or false).');
        }
        $key = sanitize_text_field($params['publishable_key'] ?? '');
        $account = sanitize_text_field($params['account_id'] ?? '');
        // A secret or restricted key never reaches a site, whatever the caller sends.
        if (preg_match('/^(?:sk|rk)_/', $key)) {
            throw new Exception('Only a publishable key is stored on the site.');
        }
        if ($key !== '' && !preg_match(WebMaven_Payments::PUBLISHABLE_KEY_PATTERN, $key)) {
            throw new Exception('The publishable key is not valid.');
        }
        if ($account !== '' && !preg_match(self::ACCOUNT_PATTERN, $account)) {
            throw new Exception('The account id is not valid.');
        }
        if ($params['enabled'] && ($key === '' || $account === '')) {
            throw new Exception('Turning payments on needs the publishable key and the account id.');
        }
        // WPMaven Payments' own settings (webmaven_payments_*): a publishable
        // key, the account id and the on/off, never a secret.
        $previous = (string) get_option(WebMaven_Payments::OPTION_ACCOUNT_ID, '');
        $was_on = WebMaven_Payments::enabled();
        if (!$params['enabled']) {
            // Off: at once, and the owner sees it in wp-admin.
            update_option(WebMaven_Payments::OPTION_PUBLISHABLE_KEY, $key);
            update_option(WebMaven_Payments::OPTION_ACCOUNT_ID, $account);
            update_option(WebMaven_Payments::OPTION_ENABLED, 'no');
            WebMaven_Payments::clear_proposal();
            if ($was_on) {
                WebMaven_Payments::record_turned_off($previous);
            }
            return ['configured' => true, 'enabled' => false];
        }
        if ($was_on && $previous === $account) {
            // The account card payments already go to: only the platform's key is written.
            $same_key = (string) get_option(WebMaven_Payments::OPTION_PUBLISHABLE_KEY, '') === $key;
            if ($same_key || !function_exists('current_user_can') || current_user_can('manage_woocommerce')) {
                if (!$same_key) {
                    update_option(WebMaven_Payments::OPTION_PUBLISHABLE_KEY, $key);
                }
                WebMaven_Payments::clear_proposal();
                return ['configured' => true, 'enabled' => WebMaven_Payments::enabled()];
            }
        }
        // Turning payments on, or another account: a proposal the owner
        // confirms in wp-admin ("Use this account"); nothing changes until then.
        WebMaven_Payments::propose($account, $key);
        return [
            'status' => WebMaven_Payments::PENDING_OWNER,
            'account_last4' => WebMaven_Payments::account_tail($account),
            'configured' => false,
            'enabled' => $was_on,
        ];
    }

    // ── Orders ──────────────────────────────────────────────────────────────

    /** The order the command names; throws when there is none. */
    private static function order($params) {
        if (!function_exists('wc_get_order')) {
            throw new Exception('WooCommerce is not active.');
        }
        $id = is_numeric($params['order_id'] ?? null) ? (int) $params['order_id'] : 0;
        $order = $id > 0 ? wc_get_order($id) : null;
        if (!$order) {
            throw new Exception('Order ' . $id . ' not found.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        return $order;
    }

    /** Throws NOT_ALLOWED unless WPMaven's account may change the store's orders (WooCommerce's own orders screen asks it). */
    private static function check_can_change_orders() {
        WebMaven_Remote_Caps::check('edit_shop_orders', 'change the store\'s orders');
        WebMaven_Remote_Caps::check('edit_others_shop_orders', 'change the store\'s orders');
    }

    /** Orders of another gateway are never touched by these commands. */
    private static function ours($order) {
        if ($order->get_payment_method() !== WebMaven_Payments::GATEWAY_ID) {
            throw new Exception('Order ' . (int) $order->get_id() . ' was not paid with WPMaven Payments.');
        }
    }

    private static function decode_json($raw) {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $value = json_decode($raw, true);
        return is_array($value) ? $value : null;
    }

    public static function order_read($params = [], $step_id = null) {
        $order = self::order($params);
        $items = [];
        foreach ($order->get_items('line_item') as $item_id => $item) {
            $product_id = (int) $item->get_product_id();
            $variation_id = (int) $item->get_variation_id();
            $pod_product = self::decode_json(get_post_meta($product_id, WebMaven_Payments::POD_PRODUCT_META, true));
            $items[] = [
                'item_id' => (int) $item_id,
                'product_id' => $product_id,
                'variation_id' => $variation_id,
                'name' => (string) $item->get_name(),
                'quantity' => (int) $item->get_quantity(),
                'total' => WebMaven_Payments::money($item->get_total()),
                'tax' => WebMaven_Payments::money($item->get_total_tax()),
                'variant_key' => $variation_id > 0 ? (string) get_post_meta($variation_id, '_webmaven_variant_key', true) : '',
                'pod' => self::decode_json(get_post_meta($variation_id > 0 ? $variation_id : $product_id, '_webmaven_pod', true)),
                'printful_product_id' => isset($pod_product['printful_product_id']) ? (int) $pod_product['printful_product_id'] : null,
            ];
        }
        return [
            'id' => (int) $order->get_id(),
            'number' => (string) $order->get_order_number(),
            'order_key' => (string) $order->get_order_key(),
            'status' => (string) $order->get_status(),
            'currency' => (string) $order->get_currency(),
            'total' => WebMaven_Payments::money($order->get_total()),
            'subtotal' => WebMaven_Payments::money($order->get_subtotal()),
            'shipping_total' => WebMaven_Payments::money($order->get_shipping_total()),
            'tax_total' => WebMaven_Payments::money($order->get_total_tax()),
            'discount_total' => WebMaven_Payments::money($order->get_discount_total()),
            'payment_method' => (string) $order->get_payment_method(),
            'customer_email' => (string) $order->get_billing_email(),
            'store_name' => wp_strip_all_tags((string) get_bloginfo('name')),
            'shipping' => self::ship_to($order),
            'items' => $items,
        ];
    }

    /** The shipping address, or the billing address when the order has none. */
    private static function ship_to($order): array {
        $side = trim((string) $order->get_shipping_address_1()) !== '' ? 'shipping' : 'billing';
        $get = function ($field) use ($order, $side) {
            $method = 'get_' . $side . '_' . $field;
            return is_callable([$order, $method]) ? trim((string) $order->$method()) : '';
        };
        $phone = $get('phone');
        if ($phone === '') {
            $phone = trim((string) $order->get_billing_phone());
        }
        return [
            'name' => trim($get('first_name') . ' ' . $get('last_name')),
            'company' => $get('company'),
            'address_1' => $get('address_1'),
            'address_2' => $get('address_2'),
            'city' => $get('city'),
            'state' => $get('state'),
            'postcode' => $get('postcode'),
            'country' => $get('country'),
            'phone' => $phone,
            'email' => trim((string) $order->get_billing_email()),
        ];
    }

    // ── order_mark_paid / order_mark_failed ─────────────────────────────────

    public static function mark_paid($params = [], $step_id = null) {
        $order = self::order($params);
        self::ours($order);
        self::check_can_change_orders();
        $transaction = sanitize_text_field($params['transaction_id'] ?? '');
        if ($transaction === '') {
            throw new Exception('order_mark_paid needs the transaction id.');
        }
        if ($order->is_paid()) {
            return ['status' => (string) $order->get_status()];
        }
        if (!$order->payment_complete($transaction)) {
            throw new Exception('Order ' . (int) $order->get_id() . ' could not be marked paid from status ' . $order->get_status() . '.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        $order->add_order_note('Payment confirmed by Stripe (' . $transaction . ').');
        return ['status' => (string) $order->get_status()];
    }

    public static function mark_failed($params = [], $step_id = null) {
        $order = self::order($params);
        self::ours($order);
        self::check_can_change_orders();
        if ($order->get_status() !== 'pending') {
            return ['status' => (string) $order->get_status(), 'changed' => false];
        }
        $reason = sanitize_text_field($params['reason'] ?? '');
        $order->update_status('failed', $reason !== '' ? 'Payment failed: ' . $reason : 'Payment failed.');
        return ['status' => (string) $order->get_status(), 'changed' => true];
    }

    // ── order_shipped ───────────────────────────────────────────────────────

    public static function shipped($params = [], $step_id = null) {
        $order = self::order($params);
        self::ours($order);
        self::check_can_change_orders();
        $number = sanitize_text_field($params['tracking_number'] ?? '');
        $carrier = sanitize_text_field($params['carrier'] ?? '');
        $url = is_string($params['tracking_url'] ?? null) ? trim($params['tracking_url']) : '';
        $url = preg_match('#^https?://#i', $url) ? esc_url_raw($url) : '';
        // Some parcels come with a tracking link only.
        if ($number === '' && $url === '') {
            throw new Exception('order_shipped needs a tracking number or a tracking link.');
        }
        $shipments = $order->get_meta(self::TRACKING_META, true);
        $shipments = is_array($shipments) ? $shipments : [];
        foreach ($shipments as $shipment) {
            if (!is_array($shipment)) {
                continue;
            }
            $same = $number !== ''
                ? ($shipment['tracking_number'] ?? '') === $number
                : ($shipment['tracking_number'] ?? '') === '' && ($shipment['tracking_url'] ?? '') === $url;
            if ($same) {
                return ['status' => (string) $order->get_status()];
            }
        }
        $shipment = ['carrier' => $carrier, 'tracking_number' => $number, 'tracking_url' => $url];
        $shipments[] = $shipment;
        $order->update_meta_data(self::TRACKING_META, $shipments);
        $order->save();
        // The first parcel completes the order: WooCommerce's "order complete"
        // email carries the tracking (WebMaven_Payments::email_tracking), so
        // the note stays private. A later parcel, or a store whose "order
        // complete" email is off, tells the buyer with a customer note, in
        // the order's language; a private note reads the
        // site's.
        $completing = $order->get_status() !== 'completed';
        $to_buyer = !($completing && self::completed_email_on());
        $language = $to_buyer ? self::order_locale($order) : '';
        $note = WebMaven_Payments::tracking_line($shipment, $language)
            . ($url !== '' ? WebMaven_Visitor_Words::with('track_here', $url, $language) : '');
        $order->add_order_note($note, $to_buyer);
        if ($completing) {
            $order->update_status('completed');
        }
        return ['status' => (string) $order->get_status()];
    }

    /** The WordPress locale of an order's language ('' for the site's own; an add-on answers on a site in several languages). */
    private static function order_locale($order): string {
        return (string) apply_filters('webmaven_order_locale', '', $order);
    }

    /** Whether WooCommerce sends the buyer its "order complete" email. */
    private static function completed_email_on(): bool {
        if (!function_exists('WC')) {
            return false;
        }
        $wc = WC();
        if (!is_object($wc) || !method_exists($wc, 'mailer')) {
            return false;
        }
        $mailer = $wc->mailer();
        $emails = is_object($mailer) && method_exists($mailer, 'get_emails') ? (array) $mailer->get_emails() : [];
        $email = $emails['WC_Email_Customer_Completed_Order'] ?? null;
        return is_object($email) && method_exists($email, 'is_enabled') && $email->is_enabled();
    }

    // ── order_record_refund ─────────────────────────────────────────────────

    public static function record_refund($params = [], $step_id = null) {
        $order = self::order($params);
        self::ours($order);
        self::check_can_change_orders();
        // No (string) cast before the cleaning: a list would read "Array" and pass the pattern; cleaned, it is '' and refused.
        $refund_id = sanitize_text_field($params['refund_id'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_]{3,255}$/', $refund_id)) {
            throw new Exception('order_record_refund needs the refund id.');
        }
        if (!is_numeric($params['amount'] ?? null) || (float) $params['amount'] <= 0) {
            throw new Exception('order_record_refund needs a positive amount.');
        }
        $amount = WebMaven_Payments::money($params['amount']);
        if (in_array($refund_id, WebMaven_Payments::refund_ids($order), true)) {
            return ['recorded' => false];
        }
        // A WP-admin refund still waiting for the API's answer: WooCommerce is
        // recording that one itself; only its id is kept.
        $pending = $order->get_meta(WebMaven_Payments::REFUND_PENDING_META, true);
        if (is_array($pending) && ($pending['amount'] ?? null) === $amount
            && time() - (int) ($pending['at'] ?? 0) <= WebMaven_Payments::REFUND_PENDING_TTL) {
            WebMaven_Payments::remember_refund_id($order, $refund_id);
            $order->delete_meta_data(WebMaven_Payments::REFUND_PENDING_META);
            $order->save();
            return ['recorded' => false];
        }
        if ((float) $amount > (float) $order->get_remaining_refund_amount() + 0.00001) {
            throw new Exception('Order ' . (int) $order->get_id() . ' has only ' . WebMaven_Payments::money($order->get_remaining_refund_amount()) . ' left to refund.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        $reason = sanitize_text_field($params['reason'] ?? '');
        $refund = wc_create_refund([
            'order_id' => (int) $order->get_id(),
            'amount' => $amount,
            'reason' => $reason !== '' ? $reason : 'Refunded through WPMaven Payments.',
            'refund_payment' => false,
            'restock_items' => false,
        ]);
        if (is_wp_error($refund)) {
            throw new Exception('The refund could not be recorded: ' . $refund->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        // The refund may have moved the order to refunded through its own copy.
        $order = wc_get_order((int) $order->get_id()) ?: $order;
        WebMaven_Payments::remember_refund_id($order, $refund_id);
        $order->save();
        return ['recorded' => true];
    }
}
