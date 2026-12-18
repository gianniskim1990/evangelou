<?php
defined('ABSPATH') || exit;
/**
 * STAGE-09: finds the customer who registered himself and now pays at the till. Read only. A query is an e-mail
 * (exact), a phone number (the stored billing phone ends with it) or a surname (starts with it, at least 3 letters).
 * Only a customer-role-only user who accepted the CURRENT Club terms is ever returned (D37: staff never creates
 * accounts or accepts terms), at most MAX_RESULTS of them, and nothing but the first name, the surname's first
 * letter and a masked e-mail leaves this class.
 */
final class EVC_Cash_Till_Search {
    /** Rows read from the user meta table for one search (newest first); the matches are then checked in PHP. */
    const CANDIDATE_ROWS = 400;

    public function __construct() {
        EVC_Cash_Till_Feature::assert_constructible(__CLASS__);
    }

    /**
     * @param array{ok:bool,kind?:string,value?:string} $query from EVC_Cash_Till_Rules::parse_query()
     * @return array<int,array{id:int,name:string,email:string}>
     */
    public function find(array $query): array {
        if (empty($query['ok']) || !isset($query['kind'], $query['value'])) {
            return array();
        }
        $users = array();
        if ($query['kind'] === EVC_Cash_Till_Rules::KIND_EMAIL) {
            $u = get_user_by('email', $query['value']);
            $users = $u instanceof WP_User ? array($u) : array();
        } elseif ($query['kind'] === EVC_Cash_Till_Rules::KIND_PHONE) {
            $users = $this->by_meta('billing_phone', $query['value'], false);
        } elseif ($query['kind'] === EVC_Cash_Till_Rules::KIND_SURNAME) {
            $users = $this->by_meta('last_name', $query['value'], true);
        }
        $out = array();
        foreach ($users as $u) {
            if (!$u instanceof WP_User || !EVC_Cash_Till_Rules::customer_only((array) $u->roles)
                || !EVC_Cash_Till_Rules::terms_accepted(get_user_meta($u->ID, EVC_Cash_Till_Rules::TERMS_META, true))) {
                continue;
            }
            if ($query['kind'] === EVC_Cash_Till_Rules::KIND_PHONE && !self::phone_ends_with((string) get_user_meta($u->ID, 'billing_phone', true), $query['value'])) {
                continue;
            }
            if ($query['kind'] === EVC_Cash_Till_Rules::KIND_SURNAME && !self::surname_starts_with((string) get_user_meta($u->ID, 'last_name', true), $query['value'])) {
                continue;
            }
            $out[(int) $u->ID] = array(
                'id' => (int) $u->ID,
                'name' => EVC_Cash_Till_Rules::short_name((string) get_user_meta($u->ID, 'first_name', true), (string) get_user_meta($u->ID, 'last_name', true)),
                'email' => EVC_Cash_Till_Rules::mask_email((string) $u->user_email),
            );
            if (count($out) >= EVC_Cash_Till_Rules::MAX_CANDIDATES) {
                break;
            }
        }
        return array_values($out);
    }

    /**
     * @param bool $prefix true = the value must START the stored text (surnames); false = it may appear inside (phones)
     * @return WP_User[] a bounded candidate list, the NEWEST accounts first (the exact rule is re-checked in PHP)
     */
    private function by_meta(string $key, string $value, bool $prefix): array {
        global $wpdb;
        $like = ($prefix ? '' : '%') . $wpdb->esc_like($value) . '%';
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s ORDER BY user_id DESC LIMIT %d",
            $key,
            $like,
            self::CANDIDATE_ROWS
        ));
        $users = array();
        foreach (is_array($ids) ? $ids : array() as $id) {
            $u = get_userdata((int) $id);
            if ($u instanceof WP_User) {
                $users[] = $u;
            }
        }
        return $users;
    }

    public static function phone_ends_with(string $stored, string $digits): bool {
        $d = (string) preg_replace('/\D/', '', $stored);
        return $digits !== '' && strlen($d) >= strlen($digits) && substr($d, -strlen($digits)) === $digits;
    }

    public static function surname_starts_with(string $stored, string $typed): bool {
        $a = EVC_Cash_Till_Rules::fold($stored);
        $b = EVC_Cash_Till_Rules::fold($typed);
        return $b !== '' && strpos($a, $b) === 0;
    }
}
