<?php
defined('ABSPATH') || (defined('EVC_STANDALONE_TEST') && EVC_STANDALONE_TEST) || exit;

/**
 * STAGE-09 (owner decisions D35 / D36 / D37): the pure rules of «Νέα συνδρομή με μετρητά» at the till. Definitions
 * only; used by the cash classes behind EVC_CLUB_CASH_TILL_ENABLED. No WordPress, database or clock access here.
 *
 *  - the search query: a whole e-mail address, a phone (digits only, at least MIN_PHONE_DIGITS) or a surname prefix
 *    (at least MIN_SURNAME letters). Anything shorter is refused BEFORE any lookup, so the till can never browse
 *    the customer list;
 *  - the little the tablet may see about a customer: first name + the first letter of the surname, a masked e-mail;
 *  - the references and the confirmation token: keyed HMACs bound to ONE tablet session (the keyed one-way session
 *    reference, never the cookie), so a reference or a token from one session is worthless in another and a request
 *    cannot name a customer the session never found; the token also expires.
 */
final class EVC_Cash_Till_Rules {
    const MIN_SURNAME = 3;
    const MIN_PHONE_DIGITS = 8;
    const MAX_QUERY = 100;
    /** The follow-up index of a Club order (a test pins these to EVC_Wc_Completion_Markers): open:N = the recovery retries, manager:code = stopped for good. */
    const FOLLOWUP_META = '_evc_club_wc_followup';
    const FOLLOWUP_OPEN_PREFIX = 'open:';
    const FOLLOWUP_MANAGER_PREFIX = 'manager:';
    const MAX_RESULTS = 5;
    /** Customers the search class may hand to the service (which lists at most MAX_RESULTS of those that can be activated or explained). */
    const MAX_CANDIDATES = 25;
    /** How long the confirmation token of the «prepare» step stays valid (seconds). */
    const TOKEN_TTL = 180;
    /** The amount shown on the tablet (the Club price; the order itself is checked to be exactly 20.00 EUR). */
    const AMOUNT_TEXT = '20,00';
    /** The user meta the join flow writes when the customer accepts the terms (EVC_Onboarding_Handoff::TERMS_META). */
    const TERMS_META = '_evc_club_terms';

    /** The audit channel of a cash-at-the-till completion (Club audit event wc_completion_confirmation). */
    const CHANNEL = 'till_cash';
    /** Namespace of the keyed order marker (EVC_Commerce_Source_Config::ref) that proves the till-cash path made the order. */
    const MARKER_NAMESPACE = 'till_cash';
    /** Order meta that carries the marker (protected: the leading underscore keeps it off the order screen's custom fields). */
    const ORDER_META = '_evc_club_till_cash';
    /** WooCommerce «created via» of every order this path creates. */
    const CREATED_VIA = 'evangelou_club_till_cash';

    const KIND_EMAIL = 'email';
    const KIND_PHONE = 'phone';
    const KIND_SURNAME = 'surname';

    /** @return array{ok:bool,kind?:string,value?:string,reason?:string} reason: too_short | too_long | invalid */
    public static function parse_query($raw): array {
        if (!is_string($raw)) {
            return array('ok' => false, 'reason' => 'invalid');
        }
        $q = trim((string) preg_replace('/\s+/u', ' ', $raw));
        if ($q === '') {
            return array('ok' => false, 'reason' => 'too_short');
        }
        if (strlen($q) > self::MAX_QUERY || preg_match('/[\x00-\x1F\x7F]/', $q) === 1) {
            return array('ok' => false, 'reason' => strlen($q) > self::MAX_QUERY ? 'too_long' : 'invalid');
        }
        if (strpos($q, '@') !== false) {
            $email = EVC_Onboarding_Rules::normalise_email($q);
            return $email === null ? array('ok' => false, 'reason' => 'too_short') : array('ok' => true, 'kind' => self::KIND_EMAIL, 'value' => $email);
        }
        if (preg_match('/^\+?[\d\s().-]+$/D', $q) === 1) {
            $digits = (string) preg_replace('/\D/', '', $q);
            if (strlen($digits) < self::MIN_PHONE_DIGITS) {
                return array('ok' => false, 'reason' => 'too_short');
            }
            // The last ten digits are what a Greek mobile is (the +30 / 0030 prefix is never compared).
            return array('ok' => true, 'kind' => self::KIND_PHONE, 'value' => substr($digits, -10));
        }
        if (preg_match('/^[\p{L}][\p{L}\' .-]*$/u', $q) !== 1) {
            return array('ok' => false, 'reason' => 'invalid');
        }
        $letters = (string) preg_replace('/[^\p{L}]/u', '', $q);
        if (self::length($letters) < self::MIN_SURNAME) {
            return array('ok' => false, 'reason' => 'too_short');
        }
        return array('ok' => true, 'kind' => self::KIND_SURNAME, 'value' => $q);
    }

    /** "maria.k@gmail.com" -> "m***@g***.com" (first character of the name and of the host, the last label kept). */
    public static function mask_email(string $email): string {
        $at = strrpos($email, '@');
        if ($at === false || $at < 1 || $at === strlen($email) - 1) {
            return '***';
        }
        $local = substr($email, 0, $at);
        $host = substr($email, $at + 1);
        $dot = strrpos($host, '.');
        $label = $dot === false ? $host : substr($host, 0, $dot);
        $tld = $dot === false ? '' : substr($host, $dot);
        return self::first_char($local) . '***@' . self::first_char($label) . '***' . $tld;
    }

    /** First name + the first letter of the surname and a dot: «Μαρία Κ.» (an empty surname shows the first name only). */
    public static function short_name(string $first, string $last): string {
        $first = trim($first);
        $last = trim($last);
        return $last === '' ? $first : $first . ' ' . self::first_char($last) . '.';
    }

    /** True when the stored terms record is the CURRENT acceptance (version equal), as the join flow writes it. */
    public static function terms_accepted($meta): bool {
        return is_array($meta) && ($meta['version'] ?? null) === EVC_Onboarding_Rules::TERMS_VERSION;
    }

    /** A customer-role-only user (never an administrator, shop manager, editor or the till account). */
    public static function customer_only(array $roles): bool {
        return array_values($roles) === array('customer');
    }

    // ---- references and tokens -------------------------------------------------------------------------------------

    /** The reference of a found customer for ONE session: "<user id>.<hmac>". */
    public static function make_ref(string $secret, string $session_ref, int $user_id): string {
        return $user_id . '.' . self::mac($secret, 'ref', $session_ref, (string) $user_id);
    }

    /** The user id of a reference made for THIS session, else 0. */
    public static function parse_ref(string $secret, string $session_ref, $ref): int {
        if (!is_string($ref) || preg_match('/^([1-9]\d{0,17})\.([0-9a-f]{32})$/D', $ref, $m) !== 1) {
            return 0;
        }
        return hash_equals(self::mac($secret, 'ref', $session_ref, $m[1]), $m[2]) ? (int) $m[1] : 0;
    }

    /** The confirmation token of the «prepare» step: "<expiry>.<hmac>" over (session, customer, expiry). */
    public static function make_token(string $secret, string $session_ref, int $user_id, int $now): string {
        $expires = $now + self::TOKEN_TTL;
        return $expires . '.' . self::mac($secret, 'token', $session_ref, $user_id . '|' . $expires);
    }

    public static function token_valid(string $secret, string $session_ref, int $user_id, $token, int $now): bool {
        return self::token_state($secret, $session_ref, $user_id, $token, $now) === self::TOKEN_OK;
    }

    const TOKEN_OK = 'ok';
    const TOKEN_EXPIRED = 'expired';
    const TOKEN_INVALID = 'invalid';

    /**
     * ok | expired (genuine for this session and customer, but older than TOKEN_TTL) | invalid (anything else:
     * malformed, another session, another customer, forged, or dated in the future).
     */
    public static function token_state(string $secret, string $session_ref, int $user_id, $token, int $now): string {
        if (!is_string($token) || preg_match('/^(\d{9,12})\.([0-9a-f]{32})$/D', $token, $m) !== 1) {
            return self::TOKEN_INVALID;
        }
        $expires = (int) $m[1];
        if ($expires > $now + self::TOKEN_TTL) {
            return self::TOKEN_INVALID;
        }
        if (!hash_equals(self::mac($secret, 'token', $session_ref, $user_id . '|' . $expires), $m[2])) {
            return self::TOKEN_INVALID;
        }
        return $expires < $now ? self::TOKEN_EXPIRED : self::TOKEN_OK;
    }

    /**
     * Search folding (M2): lower case, Greek accents and the diaeresis removed, final sigma = sigma, so «Παπαδοπουλος»
     * finds «Παπαδόπουλος» and «ΠΑΠΑΔΟΠΟΥΛΟΣ» finds «Παπαδοπούλου» prefixes alike. Applied to BOTH sides.
     */
    public static function fold(string $s): string {
        $s = trim($s);
        $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        return strtr($s, array(
            'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ϊ' => 'ι', 'ΐ' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ϋ' => 'υ', 'ΰ' => 'υ', 'ώ' => 'ω',
            'ς' => 'σ',
        ));
    }

    /** The secret of the references: derived from a WordPress salt with its own label (never the salt itself). */
    public static function derive_secret(string $salt): string {
        return $salt === '' ? '' : hash_hmac('sha256', 'evangelou-club/cash-till-key/v1', $salt);
    }

    private static function mac(string $secret, string $purpose, string $session_ref, string $subject): string {
        if ($secret === '' || $session_ref === '') {
            return ''; // never equal to a 32-hex value: every comparison below fails closed
        }
        return substr(hash_hmac('sha256', 'evc-cash-till|' . $purpose . '|' . $session_ref . '|' . $subject, $secret), 0, 32);
    }

    private static function first_char(string $s): string {
        $c = function_exists('mb_substr') ? mb_substr($s, 0, 1, 'UTF-8') : substr($s, 0, 1);
        return $c === false ? '' : $c;
    }

    private static function length(string $s): int {
        return function_exists('mb_strlen') ? (int) mb_strlen($s, 'UTF-8') : strlen($s);
    }
}
