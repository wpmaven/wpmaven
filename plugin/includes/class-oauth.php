<?php
/**
 * WebMaven OAuth
 * Routes and handlers for OAuth authentication flow and logout.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-webmaven-log.php';

// Link tokens (1.2.14): /oauth/callback is gated by them, and a link or a
// sign-out drops them.
require_once __DIR__ . '/class-webmaven-link-guard.php';

class WebMaven_OAuth {

    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;
    }

    public function register_routes() {
        // The API calls this server-to-server to relink a site (rotating its
        // credentials). Whoever sets a site's client secret can sign its
        // webhooks, so the route is gated:
        // WebMavenWordPress::authorize_link_push(), which since 1.2.14 also
        // refuses a site with no credentials unless the push carries a link
        // token its administrator asked for (WebMaven_Link_Guard).
        register_rest_route('webmaven_wp/v1', '/oauth/callback', [
            'methods' => 'POST',
            'permission_callback' => [$this, 'check_link_push'],
            'callback' => [$this, 'handle_oauth_callback'],
        ]);

        // SECURITY: Generate OAuth state and return auth URL
        register_rest_route('webmaven_wp/v1', '/oauth/initiate', [
            'methods' => 'POST',
            // Only an administrator connects the site: the exchange that
            // finishes it has the same check.
            'permission_callback' => function() { return $this->plugin->current_user_can_reach_api(); },
            'callback' => [$this, 'initiate_oauth'],
        ]);

        // Reaches the API (POST /oauth/token): administrators only (1.2.9).
        register_rest_route('webmaven_wp/v1', '/oauth/exchange', [
            'methods' => 'POST',
            'permission_callback' => function() { return $this->plugin->current_user_can_reach_api(); },
            'callback' => [$this, 'handle_oauth_exchange'],
            'args' => [
                'code' => ['type' => 'string', 'required' => true],
                'state' => ['type' => 'string', 'required' => true],
            ],
        ]);

        // Logout - Clear tokens from WordPress options
        register_rest_route('webmaven_wp/v1', '/logout', [
            'methods' => 'POST',
            // handle_logout deletes SITE-WIDE
            // connection options, so require an admin, not edit_posts.
            'permission_callback' => function() { return current_user_can('manage_options'); },
            'callback' => [$this, 'handle_logout'],
        ]);
    }

    public function check_link_push(\WP_REST_Request $req) {
        return $this->plugin->authorize_link_push($req);
    }

    public function handle_oauth_callback(\WP_REST_Request $req) {
        // Called server-to-server by the API to relink an existing instance.
        // The relink flow sends fresh credentials (rotated by the API) so a
        // plugin that lost them recovers automatically; older API versions send
        // only the authorization code and rely on the stored credentials. Both
        // `clientId`/`clientSecret` shapes (flat or nested under oauthClient)
        // are accepted. Never log the payload: it carries the client secret.
        $refusal = WebMaven_Link_Guard::encryption_refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        $data = $req->get_json_params();
        // Every value read as text, a nested or non-text one as none.
        $text = function ($value): string {
            return is_string($value) || is_int($value) ? trim((string) $value) : '';
        };
        $code = is_array($data) ? $text($data['authorizationCode'] ?? null) : '';
        if ($code === '') {
            return new \WP_REST_Response(array(
                'success' => false,
                'error' => 'Missing authorization code'
            ), 400);
        }
        $nested = is_array($data['oauthClient'] ?? null) ? $data['oauthClient'] : [];
        $client_id     = $text($nested['clientId'] ?? null) !== '' ? $text($nested['clientId']) : $text($data['clientId'] ?? null);
        $client_secret = $text($nested['clientSecret'] ?? null) !== '' ? $text($nested['clientSecret']) : $text($data['clientSecret'] ?? null);
        $instance_id   = $text($data['instanceId'] ?? null);
        $rotating      = $client_id !== '' && $client_secret !== '';

        $api_client = new WebMaven_WP_API_Client();
        if ($rotating) {
            // Prove rotated credentials against the API
            // before saving them, never the other way around.
            $api_client->use_credentials(sanitize_text_field($client_id), sanitize_text_field($client_secret));
        }
        $token_response = $api_client->exchange_authorization_code($code);

        if (empty($token_response['success'])) {
            WebMaven_WP_Error_Handler::log_security_event('oauth_callback_failed', array(
                'error' => $token_response['error'] ?? 'Unknown error'
            ));
            return new \WP_REST_Response(array(
                'success' => false,
                'error' => 'Failed to exchange authorization code'
            ), 400);
        }

        if ($rotating) {
            $encrypted_client_id     = WebMaven_WP_Error_Handler::encrypt_data(sanitize_text_field($client_id));
            $encrypted_client_secret = WebMaven_WP_Error_Handler::encrypt_data(sanitize_text_field($client_secret));
            if (!$encrypted_client_id || !$encrypted_client_secret) {
                WebMaven_WP_Error_Handler::log_security_event('oauth_credentials_encryption_failed', array(
                    'instance_id' => $instance_id !== '' ? sanitize_text_field($instance_id) : 'unknown',
                ));
                return new \WP_REST_Response(array(
                    'success' => false,
                    'error' => 'Failed to encrypt rotated credentials'
                ), 500);
            }
            update_option('webmaven_wp_client_id',     $encrypted_client_id);
            update_option('webmaven_wp_client_secret', $encrypted_client_secret);
        }

        update_option('webmaven_wp_authorization_code', sanitize_text_field($code));
        if ($instance_id !== '') {
            update_option('webmaven_wp_instance_id', sanitize_text_field($instance_id));
        }
        // Linked: no token given out for this sign-in may link it again.
        WebMaven_Link_Guard::forget_all();

        return new \WP_REST_Response(array(
            'success' => true,
            'message' => 'OAuth callback processed successfully'
        ), 200);
    }

    /**
     * SECURITY: Generate OAuth state and return authorization URL.
     * This prevents CSRF attacks on the OAuth callback.
     */
    /**
     * Where the owner authorizes the link: the saved address only when it is
     * a full http or https one, else the dashboard's. A fresh install saves
     * '' (the activation default), which would make a relative address.
     */
    public static function authorize_url($settings): string {
        $saved = is_array($settings) && is_string($settings['oauth_authorize_url'] ?? null) ? trim($settings['oauth_authorize_url']) : '';
        return preg_match('#^https?://[^/\s]+#i', $saved) ? $saved : WEBMAVEN_WP_DASHBOARD_URL . '/oauth/authorize';
    }

    public function initiate_oauth(\WP_REST_Request $req) {
        $refusal = WebMaven_Link_Guard::encryption_refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        $user_id = get_current_user_id();

        // Generate cryptographically secure state parameter
        $state = wp_generate_password(32, false);

        // Store state with 10-minute expiration (one-time use)
        set_transient('webmaven_oauth_state_' . $user_id, $state, 600);

        // Get OAuth configuration
        $settings = get_option('webmaven_wp_settings', array());
        $client_id = WebMaven_WP_Error_Handler::decrypt_data(get_option('webmaven_wp_client_id'));

        if (!$client_id) {
            return new \WP_REST_Response(array(
                'success' => false,
                'error' => 'OAuth credentials not configured. Please complete backend activation first.'
            ), 400);
        }

        // Build OAuth authorization URL
        $oauth_authorize_url = self::authorize_url($settings);
        $redirect_uri = rest_url('webmaven_wp/v1/oauth/exchange');

        $auth_url = add_query_arg(array(
            'client_id' => $client_id,
            'redirect_uri' => urlencode($redirect_uri),
            'response_type' => 'code',
            'state' => $state,
            'scope' => 'read write conversations files'
        ), $oauth_authorize_url);

        return new \WP_REST_Response(array(
            'success' => true,
            'data' => array(
                'authUrl' => $auth_url,
                'state' => $state
            )
        ), 200);
    }

    public function handle_oauth_exchange(\WP_REST_Request $req) {
        // This endpoint is called by the frontend to exchange authorization code for token.
        // The code and the state are each one word of text, cleaned before use.
        $params = $req->get_params();
        foreach (['code', 'state'] as $name) {
            $params[$name] = isset($params[$name]) && is_scalar($params[$name]) ? sanitize_text_field((string) $params[$name]) : '';
        }

        // Validate required fields
        if ($params['code'] === '' || $params['state'] === '') {
            return new \WP_REST_Response(array(
                'success' => false,
                'error' => 'Missing authorization code or state'
            ), 400);
        }

        // SECURITY: Validate OAuth state parameter to prevent CSRF
        $user_id = get_current_user_id();
        $stored_state = get_transient('webmaven_oauth_state_' . $user_id);
        delete_transient('webmaven_oauth_state_' . $user_id); // One-time use

        if (!$stored_state || !hash_equals($stored_state, $params['state'])) {
            WebMaven_WP_Error_Handler::log_security_event('oauth_state_mismatch', array(
                'user_id' => $user_id,
                'expected_state' => $stored_state ? 'present' : 'missing',
                'received_state' => $params['state'] ? 'present' : 'missing'
            ));
            return new \WP_REST_Response(array(
                'success' => false,
                'error' => 'Invalid state parameter - possible CSRF attack'
            ), 403);
        }

        $refusal = WebMaven_Link_Guard::encryption_refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        // Get stored OAuth credentials
        $client_id = WebMaven_WP_Error_Handler::decrypt_data(get_option('webmaven_wp_client_id'));
        $client_secret = WebMaven_WP_Error_Handler::decrypt_data(get_option('webmaven_wp_client_secret'));

        if (!$client_id || !$client_secret) {
            return new \WP_REST_Response(array(
                'success' => false,
                'error' => 'OAuth credentials not found. Please complete the backend activation first.'
            ), 400);
        }

        // The administrator finishing the sign-in creates WPMaven's own
        // account, the one WPMaven's changes run as, when it is missing
        // (WebMaven_Service_Account): it is there before the first call.
        if (class_exists('WebMaven_Service_Account')) {
            WebMaven_Service_Account::create();
        }

        // Exchange code for token using the API client
        $api_client = new WebMaven_WP_API_Client();
        $token_response = $api_client->exchange_authorization_code($params['code']);

        if ($token_response['success']) {
            // The site's tokens are stored (encrypted) by the exchange itself.
            // Never hand a raw token to the browser, and never keep a copy in
            // user meta (1.2.9): both used to happen here.
            return new \WP_REST_Response(array(
                'success' => true,
                'message' => 'Authorization code exchanged successfully'
            ), 200);
        }

        WebMaven_WP_Error_Handler::log_security_event('oauth_exchange_failed', array(
            'error' => $token_response['error'] ?? 'Unknown error',
            'user_id' => get_current_user_id()
        ));

        return new \WP_REST_Response(array(
            'success' => false,
            'error' => 'Failed to exchange authorization code'
        ), 400);
    }

    // Logout handler - Clear tokens from WordPress options
    public function handle_logout(\WP_REST_Request $req) {
        try {
            // Clear all authentication-related options
            delete_option('webmaven_wp_access_token');
            delete_option('webmaven_wp_refresh_token');
            delete_option('webmaven_wp_token_expires_at');
            delete_option('webmaven_wp_client_id');
            delete_option('webmaven_wp_client_secret');
            delete_option('webmaven_wp_authorization_code');
            delete_option('webmaven_wp_instance_id');
            delete_option('webmaven_wp_scopes');
            delete_option('webmaven_wp_redirect_uri');
            delete_option('webmaven_wp_metadata');
            // A sign-in started before this sign-out cannot link the site.
            WebMaven_Link_Guard::forget_all();

            return new \WP_REST_Response([
                'success' => true,
                'message' => 'Logout successful'
            ]);
        } catch (Exception $e) {
            WebMaven_Log::write('signing out failed: ' . $e->getMessage());
            return new \WP_Error('logout_error', 'Failed to logout', ['status' => 500]);
        }
    }
}
