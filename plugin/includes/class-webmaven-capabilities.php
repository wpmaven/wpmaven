<?php
/**
 * The webhook actions WPMaven's capability files answer
 * (includes/capabilities/*.php): action name => [class, method].
 *
 * A fixed table. The signed route (WebMaven_Webhook_Handler) dispatches its
 * own ACTIONS and these, and nothing else: no filter, action or method adds a
 * name to it or changes what a name runs, so no other plugin can put a
 * handler of its own behind WPMaven's route. A new ability adds its file and
 * its line here.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class WebMaven_Capabilities {

    const HANDLERS = [
        // blocks.php: sites WPMaven did not design, edited as blocks.
        'wm_blocks_read' => ['WebMaven_Cap_Blocks', 'blocks_read'],
        'wm_blocks_write' => ['WebMaven_Cap_Blocks', 'blocks_write'],
        'wm_part_reset' => ['WebMaven_Cap_Blocks', 'part_reset'],
        'wm_part_untrash' => ['WebMaven_Cap_Blocks', 'part_untrash'],
        'wm_styles_read' => ['WebMaven_Cap_Blocks', 'styles_read'],
        'wm_styles_write' => ['WebMaven_Cap_Blocks', 'styles_write'],
        'wm_styles_reset' => ['WebMaven_Cap_Blocks', 'styles_reset'],
        'wm_navigation_claim' => ['WebMaven_Cap_Blocks', 'navigation_claim'],
        'wm_navigation_delete' => ['WebMaven_Cap_Blocks', 'navigation_delete'],
        'wm_navigation_read' => ['WebMaven_Cap_Blocks', 'navigation_read'],
        'wm_link_targets' => ['WebMaven_Cap_Blocks', 'link_targets'],
        'wm_blocks_page_create' => ['WebMaven_Cap_Blocks', 'page_create'],
        'wm_blocks_page_delete' => ['WebMaven_Cap_Blocks', 'page_delete'],
        'wm_design_tokens_read' => ['WebMaven_Cap_Blocks', 'design_tokens_read'],
        'wm_blocks_outline' => ['WebMaven_Cap_Blocks', 'blocks_outline'],
        // builders.php: pages made with a page builder.
        'wm_builder_read' => ['WebMaven_Cap_Builders', 'builder_read'],
        'wm_builder_write' => ['WebMaven_Cap_Builders', 'builder_write'],
        // edit-operations.php: the edit engine's page, menu and preview operations.
        'wm_page_update' => ['WebMaven_Cap_Edit_Operations', 'page_update'],
        'wm_page_create' => ['WebMaven_Cap_Edit_Operations', 'page_create'],
        'wm_media_get' => ['WebMaven_Cap_Edit_Operations', 'media_get'],
        'wm_site_identity' => ['WebMaven_Cap_Edit_Operations', 'site_identity'],
        'wm_fingerprints' => ['WebMaven_Cap_Edit_Operations', 'fingerprints'],
        'wm_menu_get' => ['WebMaven_Cap_Edit_Operations', 'menu_get'],
        'wm_menu_set' => ['WebMaven_Cap_Edit_Operations', 'menu_set'],
        'wm_ledger_probe' => ['WebMaven_Cap_Edit_Operations', 'ledger_probe'],
        'wm_preview_stage' => ['WebMaven_Cap_Edit_Operations', 'preview_stage'],
        'wm_preview_discard' => ['WebMaven_Cap_Edit_Operations', 'preview_discard'],
        // form-operations.php: the designed forms.
        'wm_form_sync' => ['WebMaven_Designed_Forms', 'sync'],
        'wm_form_read' => ['WebMaven_Designed_Forms', 'read'],
        'wm_form_settings' => ['WebMaven_Designed_Forms', 'settings'],
        // front-page.php
        'restore_front' => ['WebMaven_Front_Page', 'restore'],
        // leads.php: the messages visitors send.
        'leads_list' => ['WebMaven_Cap_Leads', 'leads_list'],
        'lead_read' => ['WebMaven_Cap_Leads', 'lead_read'],
        'lead_update' => ['WebMaven_Cap_Leads', 'lead_update'],
        'lead_reply' => ['WebMaven_Cap_Leads', 'lead_reply'],
        'leads_export' => ['WebMaven_Cap_Leads', 'leads_export'],
        'lead_delete' => ['WebMaven_Cap_Leads', 'lead_delete'],
        'leads_stats' => ['WebMaven_Cap_Leads', 'leads_stats'],
        // media-library.php
        'media_list' => ['WebMaven_Cap_Media_Library', 'media_list'],
        'media_usage' => ['WebMaven_Cap_Media_Library', 'media_usage'],
        'media_update' => ['WebMaven_Cap_Media_Library', 'media_update'],
        'media_delete' => ['WebMaven_Cap_Media_Library', 'media_delete'],
        'media_alt_source' => ['WebMaven_Cap_Media_Library', 'media_alt_source'],
        'media_replace_refs' => ['WebMaven_Cap_Media_Library', 'media_replace_refs'],
        'media_alt_set' => ['WebMaven_Cap_Media_Library', 'media_alt_set'],
        // multilingual.php: translations in the site's multilingual plugin.
        'multilingual_status' => ['WebMaven_Cap_Multilingual', 'status'],
        'multilingual_post' => ['WebMaven_Cap_Multilingual', 'post'],
        'multilingual_save_translation' => ['WebMaven_Cap_Multilingual', 'save_translation'],
        // payments.php: WPMaven Payments and the orders it takes.
        'payments_configure' => ['WebMaven_Cap_Payments', 'configure'],
        'store_order_read' => ['WebMaven_Cap_Payments', 'order_read'],
        'order_mark_paid' => ['WebMaven_Cap_Payments', 'mark_paid'],
        'order_mark_failed' => ['WebMaven_Cap_Payments', 'mark_failed'],
        'order_shipped' => ['WebMaven_Cap_Payments', 'shipped'],
        'order_record_refund' => ['WebMaven_Cap_Payments', 'record_refund'],
        // product-images.php
        'set_product_image_if_missing' => ['WebMaven_Cap_Product_Images', 'set_if_missing'],
        // seo.php
        'seo_read' => ['WebMaven_Cap_Seo', 'seo_read'],
        'seo_update' => ['WebMaven_Cap_Seo', 'seo_update'],
        'seo_site_read' => ['WebMaven_Cap_Seo', 'seo_site_read'],
        'seo_site_update' => ['WebMaven_Cap_Seo', 'seo_site_update'],
        // site-diagnostics.php: read-only checks.
        'site_health_flags' => ['WebMaven_Cap_Diagnostics', 'site_health_flags'],
        'page_timing' => ['WebMaven_Cap_Diagnostics', 'page_timing'],
        'large_images' => ['WebMaven_Cap_Diagnostics', 'large_images'],
        'database_stats' => ['WebMaven_Cap_Diagnostics', 'database_stats'],
        'updates_available' => ['WebMaven_Cap_Diagnostics', 'updates_available'],
        'site_profile' => ['WebMaven_Site_Profile', 'site_profile'],
        // site-maintenance.php
        'database_cleanup' => ['WebMaven_Cap_Maintenance', 'database_cleanup'],
        // site-state.php
        'site_state' => ['WebMaven_Site_State', 'on_push'],
        // store-catalog.php
        'store_context' => ['WebMaven_Cap_Store_Catalog', 'store_context'],
        'store_products_list' => ['WebMaven_Cap_Store_Catalog', 'products_list'],
        'store_categories_list' => ['WebMaven_Cap_Store_Catalog', 'categories_list'],
        'store_floor_sync' => ['WebMaven_Cap_Store_Catalog', 'floor_sync'],
        'store_product_find' => ['WebMaven_Cap_Store_Catalog', 'product_find'],
        'content_posts_list' => ['WebMaven_Cap_Store_Catalog', 'posts_list'],
        // store-coupons.php
        'store_coupons_list' => ['WebMaven_Cap_Store_Coupons', 'coupons_list'],
        'store_coupon_save' => ['WebMaven_Cap_Store_Coupons', 'coupon_save'],
        'store_coupon_expire' => ['WebMaven_Cap_Store_Coupons', 'coupon_expire'],
        // store-currency.php
        'store_currency_read' => ['WebMaven_Cap_Store_Currency', 'read'],
        'store_currency_set' => ['WebMaven_Cap_Store_Currency', 'set'],
        // store-customers.php
        'store_top_products' => ['WebMaven_Cap_Store_Customers', 'top_products'],
        'store_customers_list' => ['WebMaven_Cap_Store_Customers', 'customers_list'],
        'store_customer_read' => ['WebMaven_Cap_Store_Customers', 'customer_read'],
        // store-orders.php
        'store_orders_list' => ['WebMaven_Cap_Store_Orders', 'orders_list'],
        'store_order_detail' => ['WebMaven_Cap_Store_Orders', 'order_detail'],
        'store_order_update' => ['WebMaven_Cap_Store_Orders', 'order_update'],
        'store_order_refund' => ['WebMaven_Cap_Store_Orders', 'order_refund'],
        // store.php: products, posts and terms.
        'store_product_read' => ['WebMaven_Cap_Store', 'product_read'],
        'store_product_update' => ['WebMaven_Cap_Store', 'product_update'],
        'store_product_create' => ['WebMaven_Cap_Store', 'product_create'],
        'store_product_trash' => ['WebMaven_Cap_Store', 'product_trash'],
        'content_post_read' => ['WebMaven_Cap_Store', 'post_read'],
        'content_post_update' => ['WebMaven_Cap_Store', 'post_update'],
        'content_post_create' => ['WebMaven_Cap_Store', 'post_create'],
        'content_post_trash' => ['WebMaven_Cap_Store', 'post_trash'],
        'store_term_read' => ['WebMaven_Cap_Store', 'term_read'],
        'store_term_update' => ['WebMaven_Cap_Store', 'term_update'],
        // store-settings.php
        'store_settings_read' => ['WebMaven_Cap_Store_Settings', 'read'],
        'store_settings_change' => ['WebMaven_Cap_Store_Settings', 'change'],
        'store_shipping_zone_save' => ['WebMaven_Cap_Store_Settings', 'save_zone'],
        'store_shipping_zone_delete' => ['WebMaven_Cap_Store_Settings', 'delete_zone'],
    ];

    /** The table, for the entries whose class is loaded: action name => callable. */
    public static function handlers(): array {
        $out = [];
        foreach (self::HANDLERS as $name => $callable) {
            if (is_callable($callable)) {
                $out[$name] = $callable;
            }
        }
        return $out;
    }

    /** Whether $name is one of the capability files' actions. */
    public static function has($name): bool {
        return is_string($name) && isset(self::HANDLERS[$name]);
    }
}
