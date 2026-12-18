<?php
defined('ABSPATH') || exit;
/**
 * STAGE-09 till routes (namespace evangelou-club/v1), registered only by EVC_Cash_Till_Plugin behind
 * EVC_CLUB_CASH_TILL_ENABLED. Every route is the till session's (EVC_Staff_Auth::authorize with the till
 * capability: cookie session, wp_rest nonce, restricted shared account, session policy, not disabled).
 *
 *   POST /till/cash/search    {"query": "..."}              -> {"results":[{ref,name,email,state}]} | 422 invalid_request | 429 | 503
 *   POST /till/cash/prepare   {"ref": "..."}                -> {"status":"ready","name","amount","token"} | {"status": already_active | open_order | not_eligible}
 *   POST /till/cash/activate  {"ref": "...", "token": "..."} -> {"status": activated | already_active | open_order | not_eligible | pending | failed}
 *
 * No route reads a user id, an amount, an order id or a payment method from the request.
 */
final class EVC_Rest_Cash_Till_Controller {
    const BASE = '/till/cash';

    /** @var EVC_Cash_Till_Service */
    private $service;

    public function __construct(EVC_Cash_Till_Service $service) {
        EVC_Cash_Till_Feature::assert_constructible(__CLASS__);
        $this->service = $service;
    }

    public function register_routes(bool $override = false): void {
        foreach (array('search' => 'search', 'prepare' => 'prepare', 'activate' => 'activate') as $path => $method) {
            register_rest_route(EVC_Rest_Security::NAMESPACE_V1, self::BASE . '/' . $path, array(
                'methods' => 'POST',
                'callback' => array($this, $method),
                'permission_callback' => array($this, 'permission'),
                'args' => array(),
            ), $override);
        }
    }

    /** @return true|WP_Error */
    public function permission(WP_REST_Request $request) {
        return EVC_Staff_Auth::authorize($request, EVC_Staff_Role::CAP_REDEEM);
    }

    /** One-way reference of the current till session ('' when there is none). */
    private static function session_ref(): string {
        $token = function_exists('wp_get_session_token') ? wp_get_session_token() : '';
        return is_string($token) && $token !== '' ? EVC_Staff_Session::session_ref($token) : '';
    }

    private static function body(WP_REST_Request $request): array {
        $b = $request->get_json_params();
        return is_array($b) ? $b : array();
    }

    public function search(WP_REST_Request $request) {
        $r = $this->service->search(self::session_ref(), self::body($request)['query'] ?? null);
        if ($r['status'] === 'invalid_query') {
            return EVC_Rest_Security::error_response('invalid_request', 422);
        }
        if ($r['status'] === 'rate_limited') {
            return EVC_Rest_Security::error_response('rate_limited', 429);
        }
        if ($r['status'] !== 'ok') {
            return EVC_Rest_Security::error_response('cash_unavailable', 503);
        }
        return new WP_REST_Response(array('results' => $r['results']), 200);
    }

    public function prepare(WP_REST_Request $request) {
        $r = $this->service->prepare(self::session_ref(), self::body($request)['ref'] ?? null);
        if ($r['status'] === 'unavailable') {
            return EVC_Rest_Security::error_response('cash_unavailable', 503);
        }
        return new WP_REST_Response($r, 200);
    }

    public function activate(WP_REST_Request $request) {
        $b = self::body($request);
        $r = $this->service->activate(self::session_ref(), (int) get_current_user_id(), $b['ref'] ?? null, $b['token'] ?? null);
        if ($r['status'] === 'unavailable') {
            return EVC_Rest_Security::error_response('cash_unavailable', 503);
        }
        if ($r['status'] === 'rate_limited') {
            return EVC_Rest_Security::error_response('rate_limited', 429);
        }
        return new WP_REST_Response($r, 200);
    }
}
