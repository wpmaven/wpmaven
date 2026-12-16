<?php
/**
 * The plugin's bootstrap: constants, the classes, and the one object that
 * wires them. Loaded by the main file of the edition that ships it
 * (wpmaven.php for the WordPress.org edition, webmaven-wordpress.php for
 * the single plugin that also carries WPMaven Agent), which first defines
 * WEBMAVEN_WP_FILE: that file's header gives the version, and its folder
 * is where these files live.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Per-user hourly rate limit for the editor's AI-spend endpoints: the editor's generate/ai-image/ai-prompt/ai-action
 * routes trigger LLM/image generation on the OWNER's WPMaven credits with no
 * cap, so one low-role or compromised account could run the owner into overage
 * in minutes. Editors keep access; each user is bounded to $max spend calls per
 * rolling hour. Returns true, or a WP_Error the REST layer surfaces (403/429).
 */
function webmaven_wp_spend_guard($cap = 'edit_posts', $max_per_hour = 60) {
    if (!is_user_logged_in() || !current_user_can($cap)) {
        return new WP_Error('rest_forbidden', __('You are not allowed to do this.', 'wpmaven-ai'), ['status' => 403]);
    }
    $max = (int) apply_filters('webmaven_wp_editor_spend_per_hour', $max_per_hour);
    if ($max <= 0) { return true; }
    $key = 'webmaven_spend_' . get_current_user_id() . '_' . floor(time() / HOUR_IN_SECONDS);
    $n = (int) get_transient($key);
    if ($n >= $max) {
        return new WP_Error('rest_too_many_requests', __('AI request limit reached for this hour. Please try again later.', 'wpmaven-ai'), ['status' => 429]);
    }
    set_transient($key, $n + 1, HOUR_IN_SECONDS);
    return true;
}

// Single source of truth: derive the runtime version from the plugin header
// above — the same string WordPress displays and the CI version-bump gate
// checks — so there is only ONE place to bump. Sentinel fallback (never a real
// number) so a failed read is obvious and can't silently re-introduce drift.
if (function_exists('get_file_data')) {
    $webmaven_wp_header = get_file_data(WEBMAVEN_WP_FILE, ['Version' => 'Version']);
    define('WEBMAVEN_WP_VERSION', $webmaven_wp_header['Version'] !== '' ? $webmaven_wp_header['Version'] : '0.0.0');
    unset($webmaven_wp_header);
} else {
    define('WEBMAVEN_WP_VERSION', '0.0.0');
}
define('WEBMAVEN_WP_DIR', plugin_dir_path(WEBMAVEN_WP_FILE));
define('WEBMAVEN_WP_URL', plugin_dir_url(WEBMAVEN_WP_FILE));

// A setting from the site's configuration: the constant WEBMAVEN_WP_<KEY>
// (wp-config.php), then the environment variable of the same name (a
// container's settings), else $default. No file is read.
if (!function_exists('webmaven_wp_load_env')) {
    function webmaven_wp_load_env($key, $default = null) {
        $constant_name = 'WEBMAVEN_WP_' . strtoupper($key);
        if (defined($constant_name)) {
            return constant($constant_name);
        }
        $env_value = getenv($constant_name);
        if ($env_value !== false) {
            return $env_value;
        }
        return $default;
    }
}

// Where WPMaven's service is. The defaults are the live service: a site
// sets another address with a WEBMAVEN_WP_* constant or environment
// variable (webmaven_wp_load_env), as a test or development container does.
// A constant the site already defined (wp-config.php) is kept as it is.

// Server-side PHP requests (oauth, REST calls from the plugin).
if (!defined('WEBMAVEN_WP_API_BASE_URL')) {
    define('WEBMAVEN_WP_API_BASE_URL', webmaven_wp_load_env('API_BASE_URL', 'https://api.wpmaven.ai/api'));
}

// Browser-side requests (SSE, tracker.js, dashboard handoff).
if (!defined('WEBMAVEN_WP_BROWSER_API_BASE_URL')) {
    define('WEBMAVEN_WP_BROWSER_API_BASE_URL', webmaven_wp_load_env('BROWSER_API_BASE_URL', 'https://api.wpmaven.ai/api'));
}

// WebSocket base URL for browser connections. Empty → derives from
// BROWSER_API_BASE_URL.
if (!defined('WEBMAVEN_WP_WEBSOCKET_BASE_URL')) {
    define('WEBMAVEN_WP_WEBSOCKET_BASE_URL', webmaven_wp_load_env('WEBSOCKET_BASE_URL', ''));
}

// Dashboard URL (login handoff, "open in dashboard" links).
if (!defined('WEBMAVEN_WP_DASHBOARD_URL')) {
    define('WEBMAVEN_WP_DASHBOARD_URL', webmaven_wp_load_env('DASHBOARD_URL', 'https://dashboard.wpmaven.ai'));
}

// Include required files
// WP-admin access rules (1.2.9): the chat switch, the dashboard card answer,
// the "not connected" answer and the hosted-site onboarding flag.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-wp-admin-access.php';
// Whose name the plugin shows (1.2.31): WPMaven, or the White label agency's
// or wholesale partner's brand that GET /sites/me/plan names.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-brand.php';
// What this site's business is, as the account says (GET /sites/me): the
// setup card, the menu, the admin bar and the app's screens read it.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-log.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-choices.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-hosting.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-site-mail.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-site-state.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-actor.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-api-client.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-error-handler.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-alert-detector.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-intrusion-detection.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-setup-password.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-contact-sync.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-marketing-consent.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-user-secrets.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-self-protect.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-admin-guard.php';
// WPMaven's own account, which every call from the service runs as, and how
// the content those calls write is saved.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-service-account.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-content-gate.php';
// What this edition answers to the abilities it does not run (REQUIRES_AGENT).
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-requires-agent.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-option-allowlist.php';
// What a call from WPMaven's service may do while it runs.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-remote-caps.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-edition.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webhook-actions.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-wordpress-commands.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-designed-blocks.php';
// WordPress's own sample content, recognised in the site's language.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-default-content.php';
// The setup wizard's calls to WPMaven, and the site it builds onto.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-wizard.php';
// What a site already holds, read here: the wizard's first step and the site check.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-site-profile.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-conversation-routes.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-realtime.php';
// No route of WPMaven from WordPress.org answers a request signed in with an
// application password (WebMaven_App_Passwords).
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-app-passwords.php';
// Who may hand this site its credentials (1.2.14): before the two route
// classes that receive them.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-link-guard.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-oauth.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webhook-handler.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-admin.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-proxy.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-core-routes.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-site-ping.php';
// The guided tours' progress, per WordPress user (1.7.0).
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-tours.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-metrics-routes.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-analytics.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-ai-discovery.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-ai-marking.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-structured-data.php';
// A page's search engine fields, and their tags where no SEO plugin prints them (1.3.0).
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-seo-fields.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-seo-head.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-ai-crawlers.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-store-payments.php';
// WPMaven Payments (1.2.33): the Card or wallet gateway, its pay page and
// the order commands' helpers. The gateway class loads once WooCommerce has.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-payments.php';
// The store's ways to get paid, read on the site for the Payments screen (1.3.0).
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-store-gateways.php';
require_once WEBMAVEN_WP_DIR . 'includes/class-badge.php';
// Capabilities: one file per ability. Their webhook actions are the fixed
// table WebMaven_Capabilities::HANDLERS, which the signed route dispatches.
// Loaded in name order.
require_once WEBMAVEN_WP_DIR . 'includes/class-webmaven-capabilities.php';
// glob() answers false when the folder cannot be read: then no file, never require_once false.
$webmaven_capability_files = glob(WEBMAVEN_WP_DIR . 'includes/capabilities/*.php');
foreach (is_array($webmaven_capability_files) ? $webmaven_capability_files : [] as $webmaven_capability_file) {
    require_once $webmaven_capability_file;
}
unset($webmaven_capability_file, $webmaven_capability_files);

class WebMavenWordPress {
    /** @var WebMavenWordPress|null The one object (WebMavenWordPress::instance()). */
    private static $instance = null;

    /** The plugin's one object, or null before it is built. */
    public static function instance() {
        return self::$instance;
    }

    private $_extracted_scripts = [];
    public $webhook_actions;
    public $wp_commands;
    private $wizard;
    private $conversations;
    private $realtime;
    private $oauth;
    private $webhook_handler;
    private $admin;
    public $proxy;
    public $core_routes;
    public $metrics_routes;
    public $ai_discovery;

    public function __construct() {
        self::$instance = $this;
        // The proxy forwards the routes of the API's own route table, for the
        // user's tier (1.3.0, WebMaven_Site_Routes); the prefix list is gone.

        $this->wp_commands = new WebMaven_WordPress_Commands();
        $this->webhook_actions = new WebMaven_Webhook_Actions($this);
        // Bridge: lets execute_command delegate unknown commands to webhook_<name> actions
        $this->wp_commands->set_webhook_actions($this->webhook_actions);
        $this->wizard = new WebMaven_Wizard($this);
        $this->conversations = new WebMaven_Conversation_Routes($this);
        $this->realtime = new WebMaven_Realtime($this);
        $this->oauth = new WebMaven_OAuth($this);
        $this->webhook_handler = new WebMaven_Webhook_Handler($this);
        $this->admin = new WebMaven_Admin($this);
        $this->proxy = new WebMaven_Proxy($this);
        $this->core_routes = new WebMaven_Core_Routes($this);
        $this->metrics_routes = new WebMaven_Metrics_Routes($this);
        // What the site shows visitors and crawlers on WPMaven's behalf (the
        // /llms.txt file, the robots.txt lines, the structured data and the
        // AI crawlers' visit counts) runs only once an administrator has
        // connected the site: a site that never connected shows nothing new.
        $connected = class_exists('WebMaven_Alert_Detector') && WebMaven_Alert_Detector::connected();

        // AI discoverability: dynamic /llms.txt + enhanced robots.txt (registers
        // its own frontend hooks; no REST route).
        if ($connected) {
            $this->ai_discovery = new WebMaven_AI_Discovery();
        }

        // Invisible machine-readable AI-content marking (EU AI Act art. 50):
        // every tier, always on, decoupled from the badge. Registers its own
        // frontend hooks; no REST route.
        new WebMaven_AI_Marking();

        // schema.org JSON-LD structured data (Google rich results + LLM grounding):
        // emitted into <head> on every front-end page, deferring to any real SEO
        // plugin. Registers its own frontend hook; no REST route.
        if ($connected) {
            new WebMaven_Structured_Data();
        }
        // The description, Open Graph and Twitter tags saved for a page, printed
        // when no SEO plugin prints them (1.3.0).
        WebMaven_SEO_Head::init();
        // AI crawler visits + AI readiness (2026-09-16): counts ChatGPT, Claude,
        // Perplexity and other AI fetchers per day, answers the readiness
        // checklist; the API pulls both through webhook actions.
        if ($connected) {
            new WebMaven_AI_Crawlers();
        }

        // Visible "Built with WPMaven" footer badge: FREE and LAUNCH effective
        // tiers only, decided by the API via the subscription payload and
        // cached in a transient. Fail-safe default is OFF.
        new WebMaven_Badge();

        // Analytics tracker injection (frontend pages only)
        $analytics = new WebMaven_Analytics($this);
        $analytics->init();

        add_action('rest_api_init', [$this, 'register_rest_routes']);
        WebMaven_App_Passwords::init();

        // The brand on WP-admin screens (1.2.31). See the class header.
        WebMaven_Brand::init();
        // The site state: forgotten with the instance id, read after an
        // administrator signs in, and the old local setup flag retired.
        WebMaven_Site_State::init();

        // AI Editor integration
        require_once WEBMAVEN_WP_DIR . 'editor/class-editor-bootstrap.php';
        // Discovery hooks (only when ?webmaven_discover=1 on frontend)
        if (!is_admin() && !empty($_GET['webmaven_discover'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read: discovery only marks up the page for a user who may edit posts (WebMaven_Discovery checks it)
            WebMaven_Editor_Bootstrap::init_discovery();
        }
        // REST routes
        add_action('rest_api_init', function () {
            WebMaven_Editor_Bootstrap::register_rest();
        });
        // Admin bar button
        WebMaven_Editor_Bootstrap::init_admin_bar();
        // Live preview of an edit (2026-10-05): a front-end GET carrying a
        // valid wm_preview token shows a staged change over the live site.
        require_once WEBMAVEN_WP_DIR . 'editor/class-webmaven-edit-preview.php';
        WebMaven_Edit_Preview::init();

        // The API's signed calls arrive on the REST route wpmaven/v1/webhook
        // (register_rest_routes).

        // Admin pages, script enqueuing, plugin action links
        add_action('admin_menu', [$this->admin, 'register_admin_pages']);
        add_action('admin_enqueue_scripts', [$this->admin, 'enqueue_dashboard_canvas_scripts']);
        add_filter('plugin_action_links_' . plugin_basename(WEBMAVEN_WP_FILE), [$this->admin, 'plugin_action_links']);
        // Until the site is connected: a notice with "Connect", never a redirect.
        add_action('admin_notices', [$this->admin, 'connect_notice']);
        add_action('admin_init', [$this->admin, 'maybe_dismiss_connect_notice']);
        // Once, after a site moved here from the single plugin.
        add_action('admin_notices', [$this->admin, 'moved_notice']);
        // WPMaven's account removed: said on the Users screen only.
        add_action('admin_notices', [$this->admin, 'account_missing_notice']);

        register_activation_hook(WEBMAVEN_WP_FILE, [$this, 'on_activate']);
        // Deactivated: none of WPMaven's scheduled events stays behind.
        register_deactivation_hook(WEBMAVEN_WP_FILE, [__CLASS__, 'on_deactivate']);

        // Initialize alert detector (WP cron for heartbeat + local checks)
        WebMaven_Alert_Detector::init();

        // Signs of intrusion (core files, PHP in uploads, new administrators,
        // failed-login bursts), reported to WPMaven (1.2.23).
        WebMaven_Intrusion_Detection::init();

        // The connect wizard's "WPMaven Dashboard" application password is
        // deleted once it is an hour old (1.2.30): the API deletes
        // it after the connect, and this catches older connects and misses.
        WebMaven_Setup_Password::init();

        // Contact sync: WP cron reconcile + WooCommerce event pushes to the API
        WebMaven_Contact_Sync::init();

        // Email campaigns (1.2.28): the yes a campaign needs, asked at the
        // checkout and on WPMaven's forms, never ticked in advance.
        WebMaven_Marketing_Consent::init();

        // Once after the 1.2.6 update: the database copies the retired
        // backup_database left in wpai_backup_* options stop autoloading.
        add_action('init', ['WebMaven_WordPress_Commands', 'retire_legacy_backup_options']);

        // Once after the 1.2.22 update: the theme_mods_{stylesheet}_{key}
        // options the old update_theme_options wrote (nothing reads them) are
        // deleted.
        add_action('init', ['WebMaven_WordPress_Commands', 'delete_theme_mod_junk_options']);
    }

    /** Every event WPMaven schedules (WP-Cron), cleared when it is deactivated. */
    const CRON_HOOKS = [
        'webmaven_heartbeat', 'webmaven_alert_check', 'webmaven_metrics_push',
        'webmaven_wp_setup_password_sweep', 'webmaven_contact_sync', 'webmaven_leads_purge',
        'webmaven_security_scan', 'webmaven_security_report_flush',
        'webmaven_store_currency_recover', 'webmaven_store_currency_report', 'webmaven_preview_cleanup',
    ];

    /** The deactivation hook: no scheduled event of WPMaven's runs after it. */
    public static function on_deactivate() {
        foreach (self::CRON_HOOKS as $hook) {
            wp_unschedule_hook($hook);
        }
    }

    public function on_activate() {
        $defaults = [
            'theme_color' => '#7c3aed',
            'accent_color' => '#22d3ee',
            'position' => 'bottom-right',
            'offset'    => 20,
            // Optional remote endpoints
            'oauth_authorize_url' => '',
            'dashboard_url' => WEBMAVEN_WP_DASHBOARD_URL,
            'api_base_url' => WEBMAVEN_WP_API_BASE_URL,
            'browser_api_base_url' => WEBMAVEN_WP_BROWSER_API_BASE_URL,
            'billing_portal_url'  => '',
        ];
        $existing = get_option('webmaven_wp_settings', []);
        // Older builds saved addresses on the local computer (localhost) as
        // their defaults: any such saved address goes back to the current
        // service address. Fresh installs skip this entirely ($existing empty).
        $stale_api  = ['0.0.0.0:3000/api', 'http://localhost:3000/api', 'https://localhost:3000/api'];
        $stale_dash = ['http://localhost:3001', 'https://localhost:3001'];
        if (isset($existing['api_base_url']) && in_array($existing['api_base_url'], $stale_api, true)) {
            $existing['api_base_url'] = WEBMAVEN_WP_API_BASE_URL;
        }
        if (isset($existing['browser_api_base_url']) && in_array($existing['browser_api_base_url'], $stale_api, true)) {
            $existing['browser_api_base_url'] = WEBMAVEN_WP_BROWSER_API_BASE_URL;
        }
        if (!isset($existing['browser_api_base_url'])) {
            $existing['browser_api_base_url'] = WEBMAVEN_WP_BROWSER_API_BASE_URL;
        }
        if (isset($existing['dashboard_url']) && in_array($existing['dashboard_url'], $stale_dash, true)) {
            $existing['dashboard_url'] = WEBMAVEN_WP_DASHBOARD_URL;
        }
        // Set the webmaven_wp_api_url option for the API client
        // Always update to match the current constant to ensure consistency
        update_option('webmaven_wp_api_url', WEBMAVEN_WP_API_BASE_URL);
        update_option('webmaven_wp_settings', array_merge($defaults, (array) $existing));
    }

    public function current_user_can_use() {
        return is_user_logged_in() && current_user_can('edit_posts');
    }

    /**
     * The administrator gate (1.2.9), deliberately not filterable: the chat,
     * the editor AI, /subscription, /logout and OAuth. Roles are enforced
     * here first, and since 1.3.0 by the API too, from the signed actor claim
     * every call carries (WebMaven_Actor): the business pages answer each
     * WordPress tier its own routes (current_user_api_tier, the proxy's route
     * table), and the API refuses a tier outside a route's.
     */
    public function current_user_can_reach_api() {
        return is_user_logged_in() && current_user_can('manage_options');
    }

    /**
     * The signed-in user's tier for the API (1.3.0): 'owner' (manage_options),
     * 'store' (manage_woocommerce), 'content' (edit_others_posts), or null
     * (Authors, Contributors, Subscribers: no API route). From capabilities,
     * not filterable.
     */
    public function current_user_api_tier() {
        return WebMaven_Actor::current_tier();
    }

    /**
     * Capability for actions that SPEND the owner's WPMaven credits: AI
     * generation, agent runs, approving pending spend/publish steps. Since 1.2.9 every one of those reaches the API,
     * so it is never wider than current_user_can_reach_api(): the filter can
     * only narrow it further (a stricter capability), never open it to
     * Editors or below.
     */
    public function current_user_can_spend() {
        $cap = apply_filters('webmaven_wp_spend_capability', 'manage_options');
        return $this->current_user_can_reach_api() && current_user_can($cap);
    }

    /**
     * Permission gate for the two routes the WPMaven API pushes credentials to
     * (/activate and /oauth/callback): neither saves credentials from a caller
     * it cannot trust.
     *   - An administrator session (cookie + REST nonce, or an application
     *     password) always passes.
     *   - A push carrying a link token this site gave one of its
     *     administrators (Sign In in WP-admin) passes.
     *   - A site that already holds credentials requires the API's signature
     *     made with them.
     *   - Anything else is refused (1.2.14), a site with no credentials
     *     included: otherwise any WPMaven account could link the site to
     *     itself. See WebMaven_Link_Guard.
     */
    public function authorize_link_push(\WP_REST_Request $req) {
        return WebMaven_Link_Guard::authorize($req, function (\WP_REST_Request $push) {
            return $this->webhook_handler->verify_api_request($push);
        });
    }


    public function register_rest_routes() {
        // The API's signed calls, and the plugin's own check that they reach it.
        $this->webhook_handler->register_routes();
        // "Allow WPMaven's account" (POST /service-account), administrators only.
        WebMaven_Service_Account::register_route();
        $this->wizard->register_routes();
        // "Continue in WordPress" (POST /setup/skip), recorded on the account.
        WebMaven_Site_State::register_routes([$this, 'current_user_can_reach_api']);
        $this->conversations->register_routes();
        $this->realtime->register_routes();
        $this->oauth->register_routes();
        $this->core_routes->register_routes();
        $this->metrics_routes->register_routes();
    }
}

new WebMavenWordPress();
