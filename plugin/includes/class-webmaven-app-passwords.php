<?php
/**
 * WPMaven from WordPress.org answers no request signed in with an
 * application password.
 *
 * An application password lets a program outside the site act as the
 * administrator who made it. That edition is run by an administrator from
 * the site's own admin only (WPMaven, then Sign In): its screens sign in
 * with the browser's session and its REST nonce, and the calls of WPMaven's
 * service are signed with the site's own connection, never with a password.
 *
 * So, in that edition, every request to one of this plugin's routes (the
 * webmaven_wp/v1 and webmaven/v1 namespaces, each route of them, also the
 * ones added later) that WordPress signed in with an application password
 * is refused with 403 before its permission check runs: nothing of the
 * plugin runs for it. WordPress matches routes without regard to case, so
 * the namespaces are compared the same way.
 *
 * The single plugin (hosted sites and older installs) keeps the dashboard's
 * connect, which asks for an application password: nothing changes there.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-webmaven-edition.php';

final class WebMaven_App_Passwords {

    /** The error code of a refused request. */
    const CODE = 'webmaven_no_application_passwords';

    const MESSAGE = 'WPMaven from WordPress.org does not accept application passwords. Open WPMaven in your WordPress admin and choose Sign In.';

    /** This plugin's namespaces, as a route starts. */
    const ROUTES = '#^/(webmaven_wp|webmaven)/v1(/|$)#i';

    public static function init() {
        // After the route is matched and before its permission callback,
        // also for each request of a batch.
        add_filter('rest_request_before_callbacks', [__CLASS__, 'refuse'], 0, 3);
    }

    /** Whether the request running now was signed in with an application password, in WPMaven from WordPress.org. */
    public static function signed_in_with_one(): bool {
        return !WebMaven_Edition::is_full()
            && function_exists('rest_get_authenticated_app_password')
            && rest_get_authenticated_app_password() !== null;
    }

    /**
     * rest_request_before_callbacks: a 403 for a request to this plugin's
     * routes signed in with an application password; anything else as it
     * came.
     *
     * @param mixed            $response What an earlier filter answered, or null.
     * @param array            $handler  The matched route's handler.
     * @param \WP_REST_Request $request  The request.
     */
    public static function refuse($response, $handler, $request) {
        if (!($request instanceof \WP_REST_Request) || !self::signed_in_with_one()) {
            return $response;
        }
        if (preg_match(self::ROUTES, (string) $request->get_route()) !== 1) {
            return $response;
        }
        return new \WP_Error(self::CODE, self::MESSAGE, ['status' => 403]);
    }
}
