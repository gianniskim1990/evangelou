<?php
defined('ABSPATH') || exit;
/**
 * STAGE-09 safeguard (b): one line for every till-cash attempt that reached the confirmation step (time, the till
 * session as a one-way reference, the customer id, the order id, the outcome). Kept in ONE WordPress option (the
 * newest 300 lines, appended under a MySQL named lock): no new table, no secret, no name, no e-mail, no phone.
 * The confirmation itself is also audited by the Club (event wc_completion_confirmation, channel till_cash).
 */
final class EVC_Cash_Till_Audit {
    const OPTION = 'evc_club_cash_till_audit';
    const KEEP = 300;
    const LOCK = 'evc_cash_till_audit';

    /** @var wpdb */
    private $db;

    public function __construct(wpdb $db) {
        EVC_Cash_Till_Feature::assert_constructible(__CLASS__);
        $this->db = $db;
    }

    /** @param string $session_ref 32-hex one-way reference of the till session (EVC_Staff_Session::session_ref) */
    public function add(int $now, string $session_ref, int $customer, int $order, string $outcome): void {
        $line = array('t' => $now, 's' => substr(preg_replace('/[^0-9a-f]/', '', $session_ref) ?? '', 0, 8), 'c' => $customer, 'o' => $order, 'r' => preg_replace('/[^a-z_]/', '', $outcome) ?? '');
        try {
            $got = $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 2)', self::LOCK));
            try {
                $rows = self::parse(get_option(self::OPTION, array()));
                array_unshift($rows, $line);
                update_option(self::OPTION, array_slice($rows, 0, self::KEEP), false);
            } finally {
                if ((string) $got === '1') {
                    $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', self::LOCK));
                }
            }
        } catch (Throwable $e) {
            // The audit never changes the outcome of an activation.
        }
    }

    /** @return array<int,array{t:int,s:string,c:int,o:int,r:string}> newest first; malformed lines are dropped */
    public static function parse($value): array {
        $out = array();
        foreach (is_array($value) ? $value : array() as $row) {
            if (is_array($row) && isset($row['t'], $row['s'], $row['c'], $row['o'], $row['r']) && is_int($row['t']) && is_string($row['s']) && is_int($row['c']) && is_int($row['o']) && is_string($row['r'])) {
                $out[] = array('t' => $row['t'], 's' => $row['s'], 'c' => $row['c'], 'o' => $row['o'], 'r' => $row['r']);
            }
        }
        return $out;
    }

    /** @return array<int,array{t:int,s:string,c:int,o:int,r:string}> */
    public function recent(int $limit): array {
        return array_slice(self::parse(get_option(self::OPTION, array())), 0, max(0, $limit));
    }
}
