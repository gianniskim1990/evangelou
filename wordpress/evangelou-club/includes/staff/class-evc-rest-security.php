<?php
defined('ABSPATH') || exit;

/**
 * Namespace-scoped REST hardening for evangelou-club/v1. Installed ONLY when
 * the staff feature flag is enabled, and every callback returns early for
 * routes outside the namespace, so core/WooCommerce/PMPro/FluentCRM REST
 * routes are unaffected.
 *
 * - Errors (ours and core's {code,message,data.status}) become the v1
 *   envelope {error:{code,message[,details]}} with client-safe Greek text;
 *   core messages, SQL text and exception messages are never passed on.
 * - Security headers: no-store caching, nosniff, no-referrer, DENY framing,
 *   a JSON-only CSP.
 * - CORS: WordPress core reflects the request Origin with credentials on
 *   REST responses; for this same-origin-only API those headers are
 *   removed (rest_pre_serve_request, after core added them).
 */
final class EVC_Rest_Security {
    const NAMESPACE_V1 = 'evangelou-club/v1';

    /** CSP for the FUTURE plugin-served /club-admin/ HTML shell (not used yet). */
    const SHELL_CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; media-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    const API_CSP = "default-src 'none'; frame-ancestors 'none'; base-uri 'none'";

    const CORS_HEADERS = array(
        'Access-Control-Allow-Origin',
        'Access-Control-Allow-Credentials',
        'Access-Control-Allow-Methods',
        'Access-Control-Allow-Headers',
        'Access-Control-Expose-Headers',
    );

    const MESSAGES = array(
        'invalid_request' => 'Μη έγκυρο αίτημα.',
        'invalid_coffee' => 'Ο επιλεγμένος καφές δεν είναι διαθέσιμος.',
        'member_not_found' => 'Δεν βρέθηκε μέλος.',
        'membership_inactive' => 'Η συνδρομή δεν είναι ενεργή.',
        'benefit_already_redeemed' => 'Η σημερινή παροχή έχει ήδη χρησιμοποιηθεί.',
        'idempotency_key_reused' => 'Το αίτημα δεν ήταν δυνατό να επαληθευτεί.',
        'unauthorized' => 'Απαιτείται σύνδεση.',
        'forbidden' => 'Δεν επιτρέπεται.',
        'rate_limited' => 'Πολλά αιτήματα. Δοκιμάστε αργότερα.',
        'server_error' => 'Προσωρινό σφάλμα. Δοκιμάστε ξανά.',
        // STAGE-05C (QR).
        'invalid_qr' => 'Ο κωδικός δεν είναι QR του Club.',
        'not_a_member' => 'Δεν υπάρχει ακόμα κάρτα μέλους.',
        'member_disabled' => 'Η κάρτα μέλους δεν είναι διαθέσιμη.',
        'qr_exists' => 'Υπάρχει ήδη QR. Ζητήστε νέο μόνο αν χάθηκε.',
        'concurrent_change' => 'Το QR άλλαξε μόλις τώρα. Ανανεώστε τη σελίδα.',
        // Round 9 (D24): migration 004 is not applied yet; the till records the coffee type only.
        'prepared_unavailable' => 'Η καταγραφή της προετοιμασίας δεν είναι ακόμη διαθέσιμη. Καταχωρήστε μόνο το είδος του καφέ.',
        // Round 12 (D26 part 2): this browser's push subscription belongs to another member's active row.
        'endpoint_in_use' => 'Οι ειδοποιήσεις αυτής της συσκευής ανήκουν σε άλλον λογαριασμό. Δοκιμάστε ξανά.',
        // STAGE-08 round 18 (D30): a message that does not exist or is not this member's (the same answer).
        'message_not_found' => 'Το μήνυμα δεν βρέθηκε.',
        // STAGE-09: cash at the till.
        'cash_unavailable' => 'Η συνδρομή με μετρητά δεν είναι διαθέσιμη αυτή τη στιγμή.',
    );

    public static function register_hooks(): void {
        add_filter('rest_post_dispatch', array(__CLASS__, 'filter_post_dispatch'), 99, 3);
        add_filter('rest_pre_serve_request', array(__CLASS__, 'strip_cors'), 11, 4);
    }

    public static function is_club_route($route): bool {
        $route = (string) $route;
        $base = '/' . self::NAMESPACE_V1;
        return $route === $base || strpos($route, $base . '/') === 0;
    }

    /** v1 error envelope response. */
    public static function error_response(string $code, int $status, ?array $details = null): WP_REST_Response {
        $error = array('code' => $code, 'message' => isset(self::MESSAGES[$code]) ? self::MESSAGES[$code] : self::MESSAGES['server_error']);
        if ($details) {
            $error['details'] = $details;
        }
        return new WP_REST_Response(array('error' => $error), $status);
    }

    /**
     * Maps any non-envelope error inside the namespace (core auth/nonce/param
     * errors, permission_callback WP_Errors) to the v1 envelope. 404/405
     * routing errors keep core's shape (the client treats them as
     * invalid_response, never as a business answer).
     */
    public static function filter_post_dispatch($result, $server, $request) {
        if (!($request instanceof WP_REST_Request) || !self::is_club_route($request->get_route())) {
            return $result;
        }
        $response = rest_ensure_response($result);
        $status = (int) $response->get_status();
        $data = $response->get_data();
        if ($status >= 400 && !(is_array($data) && isset($data['error']))) {
            $code = (is_array($data) && isset($data['code']) && is_string($data['code'])) ? $data['code'] : '';
            $mapped = self::map_core_error($code, $status);
            if ($mapped !== null) {
                $headers = $response->get_headers();
                $response = self::error_response($mapped[0], $mapped[1]);
                $response->set_headers($headers);
            }
        }
        foreach (self::security_headers() as $name => $value) {
            $response->header($name, $value);
        }
        return $response;
    }

    /** @return array{0:string,1:int}|null [code, status] or null to keep core's shape. */
    public static function map_core_error(string $code, int $status): ?array {
        if (isset(self::MESSAGES[$code])) {
            return array($code, $status);
        }
        if ($code === 'rest_cookie_invalid_nonce') {
            return array('unauthorized', 401);
        }
        if ($status === 401) {
            return array('unauthorized', 401);
        }
        if ($status === 403) {
            return array('forbidden', 403);
        }
        if ($status === 400) {
            return array('invalid_request', 400);
        }
        if ($status === 429) {
            return array('rate_limited', 429);
        }
        if ($status >= 500) {
            return array('server_error', 500);
        }
        return null;
    }

    /**
     * STAGE-08 round 5: the site's home path ("/" or "/sub/"), sent to the apps as homePath. With plain permalinks
     * the apps accept a REST base only exactly at this path or its index.php (rest_url() uses home_url('index.php'));
     * with pretty permalinks the base must sit under it.
     *
     * Round 6: each segment is percent-encoded (rawurlencode of the decoded segment) the way the browser's
     * URL.pathname spells it, so a non-ASCII home path ("/καφές/") matches: "/%CE%BA%CE%B1%CF%86%CE%AD%CF%82/".
     * The characters the URL parser leaves as they are in a path stay unencoded too.
     */
    public static function home_path(): string {
        $path = wp_parse_url(home_url('/'), PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        // Round 8 (NIT-3): in an http(s) URL the browser reads «\» in a path as «/» (WHATWG special schemes), so
        // URL.pathname of the REST base shows «/a/b/» for a home of «/a\b»: the same here.
        $path = str_replace('\\', '/', $path);
        $path = substr($path, -1) === '/' ? $path : $path . '/';
        // Round 7: exactly what the browser's URL.pathname shows for this path. The WHATWG URL parser keeps every
        // «%» as it is (a valid escape in its own case, e.g. %2F or %ce, and a bare «%» too) and percent-encodes,
        // byte by byte in upper-case hex, only the path percent-encode set: C0 controls, space, «"», «#», «<», «>»,
        // «?», «`», «{», «}», DEL and every non-ASCII byte. Nothing is decoded first, so nothing changes meaning.
        return (string) preg_replace_callback(
            self::PATH_ENCODE,
            static function (array $m): string {
                return sprintf('%%%02X', ord($m[0]));
            },
            $path
        );
    }

    /** The bytes the WHATWG URL parser percent-encodes in a path (byte-wise; no /u flag). */
    private const PATH_ENCODE = '/[\x00-\x20"#<>?`{}\x7F-\xFF]/';

    /** @return array<string,string> */
    public static function security_headers(): array {
        return array(
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => self::API_CSP,
        );
    }

    /** CORS response headers to drop for this request (empty outside the namespace). */
    public static function cors_headers_to_strip($request): array {
        return ($request instanceof WP_REST_Request && self::is_club_route($request->get_route())) ? self::CORS_HEADERS : array();
    }

    public static function strip_cors($served, $result, $request, $server) {
        foreach (self::cors_headers_to_strip($request) as $name) {
            if (!headers_sent()) {
                header_remove($name);
            }
        }
        return $served;
    }
}
