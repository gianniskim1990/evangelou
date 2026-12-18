<?php
defined('ABSPATH') || exit;

/**
 * Smallest staff-session surface the /club-admin/ app needs (flag-gated):
 *
 *  GET  /evangelou-club/v1/session      status: authenticated, absolute expiry,
 *                                       policy timeouts, feature availability
 *                                       (STAGE-05D: qr_lookup / coffee_redemption are
 *                                       true only when the QR lookup is really ready,
 *                                       EVC_Rest_Lookup_Controller::lookup_ready()).
 *  POST /evangelou-club/v1/session/end  destroys THIS session server-side and
 *                                       clears the auth cookie (logout / lock).
 *
 * Both require the cookie session + X-WP-Nonce + the restricted Club account
 * + session policy, but never refresh the inactivity window, so a tablet
 * cannot keep itself alive by checking its status. Neither returns any
 * customer or personal data. There is NO unauthenticated nonce endpoint:
 * the nonce reaches the app only via the protected shell, and core refreshes
 * it through the X-WP-Nonce response header on valid cookie requests.
 */
final class EVC_Rest_Session_Controller {
    public function register_routes(bool $override = false): void {
        register_rest_route(EVC_Rest_Security::NAMESPACE_V1, '/session', array(
            'methods' => 'GET',
            'callback' => array($this, 'status'),
            'permission_callback' => array($this, 'permission'),
        ), $override);
        register_rest_route(EVC_Rest_Security::NAMESPACE_V1, '/session/end', array(
            'methods' => 'POST',
            'callback' => array($this, 'end'),
            'permission_callback' => array($this, 'permission'),
        ), $override);
    }

    public function permission(WP_REST_Request $request) {
        return EVC_Staff_Auth::authorize_session_request($request);
    }

    public function status(WP_REST_Request $request) {
        $auth = EVC_Staff_Auth::authorize_session_request($request);
        if (is_wp_error($auth)) {
            return $auth;
        }
        $expiry = EVC_Staff_Session::current_expiry(get_current_user_id());
        if ($expiry === null) {
            return EVC_Rest_Security::error_response('unauthorized', 401);
        }
        // STAGE-05D: QR lookup (and with it the coffee redemption the scan leads to) is reported only when
        // its route exists AND every gate passes now. The lookup gates include the redeem route's
        // constants, Club DB and schema (3 >= 2), but NOT its catalogue check (REASON_CATALOGUE,
        // coffee_catalogue_unavailable): the shipped catalogue is the fixed approved list and is never
        // empty, so the same answer is used for both (the empty-catalogue gap is documented in
        // docs/member-qr.md; the redeem route still refuses with 503 if it ever were empty).
        $qr = EVC_Rest_Lookup_Controller::lookup_ready();
        $features = array(
            'qr_lookup' => $qr,
            'phone_lookup' => false,
            'coffee_redemption' => $qr,
            'history' => false,
        );
        if (class_exists('EVC_Cash_Till_Plugin') && EVC_Cash_Till_Plugin::ready()) {
            $features['cash_till'] = true; // STAGE-09: reported only while cash at the till can really be taken
        }
        return new WP_REST_Response(array(
            'authenticated' => true,
            'session' => array(
                'expires_at' => EVC_Rest_Redeem_Controller::rfc3339(gmdate('Y-m-d H:i:s', $expiry)),
                'absolute_lifetime_seconds' => EVC_Staff_Session::ABSOLUTE_SECONDS,
                'idle_timeout_seconds' => EVC_Staff_Session::IDLE_SECONDS,
                'idle_lock_seconds' => EVC_Staff_Shell::IDLE_LOCK_SECONDS,
            ),
            'features' => $features,
        ), 200);
    }

    public function end(WP_REST_Request $request) {
        $auth = EVC_Staff_Auth::authorize_session_request($request);
        if (is_wp_error($auth)) {
            return $auth;
        }
        EVC_Staff_Session::revoke_current();
        wp_clear_auth_cookie();
        return new WP_REST_Response(array('ended' => true), 200);
    }
}
