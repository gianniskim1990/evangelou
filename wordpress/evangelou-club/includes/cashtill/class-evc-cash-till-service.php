<?php
defined('ABSPATH') || exit;
/**
 * STAGE-09: the till tablet's three steps (search, prepare, activate). It decides nothing about payments itself:
 * the activation is EVC_Wc_Completion_Confirmer::confirm_till_cash() (the one trusted machinery), under the
 * member lock, with every eligibility rule re-checked inside the lock. This class only adds what the tablet needs:
 * references bound to the till session, a short-lived confirmation token (the second explicit confirmation), the
 * rate limits and the audit line.
 */
final class EVC_Cash_Till_Service {
    const SEARCH = 'search';
    const ACTIVATE = 'activate';
    const SEARCH_MAX = 30;
    const ACTIVATE_MAX = 10;
    const WINDOW = 300;
    const COUNTER_PREFIX = 'evc_ct_rl_';
    const NEXT_VALUE_SQL = "IF(CAST(SUBSTRING_INDEX(option_value, '|', -1) AS UNSIGNED) <= %d, %s, "
        . "CONCAT(CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) + 1, '|', SUBSTRING_INDEX(option_value, '|', -1)))";

    /** @var callable(): ?EVC_Wc_Completion_Confirmer */
    private $confirmer;
    /** @var EVC_Cash_Till_Search */
    private $search;
    /** @var EVC_Cash_Till_Audit */
    private $audit;
    /** @var callable(): int */
    private $now;
    /** @var string */
    private $secret;
    /** @var wpdb */
    private $db;

    /**
     * @param callable(): ?EVC_Wc_Completion_Confirmer $confirmer resolved when used (the completion path may be inert)
     * @param callable(): int $now
     */
    public function __construct(callable $confirmer, EVC_Cash_Till_Search $search, EVC_Cash_Till_Audit $audit, callable $now, string $secret, wpdb $db) {
        EVC_Cash_Till_Feature::assert_constructible(__CLASS__);
        $this->confirmer = $confirmer;
        $this->search = $search;
        $this->audit = $audit;
        $this->now = $now;
        $this->secret = $secret;
        $this->db = $db;
    }

    /** True when the completion path is built and the cash answers can be given at all. */
    public function ready(): bool {
        return $this->secret !== '' && ($this->confirmer)() instanceof EVC_Wc_Completion_Confirmer;
    }

    /**
     * @return array{status:string,results?:array<int,array{ref:string,name:string,email:string,state:string}>}
     *         status: ok | invalid_query | rate_limited | unavailable
     */
    public function search(string $session_ref, $raw_query): array {
        $confirmer = ($this->confirmer)();
        if (!$confirmer instanceof EVC_Wc_Completion_Confirmer || $this->secret === '' || $session_ref === '') {
            return array('status' => 'unavailable');
        }
        $parsed = EVC_Cash_Till_Rules::parse_query($raw_query);
        if (!$parsed['ok']) {
            return array('status' => 'invalid_query');
        }
        if (!$this->allow(self::SEARCH, $session_ref, self::SEARCH_MAX)) {
            return array('status' => 'rate_limited');
        }
        $ready = array();
        $others = array();
        foreach ($this->search->find($parsed) as $found) {
            $state = $this->state_of($confirmer->till_cash_blocker($found['id']));
            if ($state === null) {
                continue;
            }
            $row = array('ref' => EVC_Cash_Till_Rules::make_ref($this->secret, $session_ref, $found['id']), 'name' => $found['name'], 'email' => $found['email'], 'state' => $state);
            if ($state === 'ready') {
                $ready[] = $row;
            } else {
                $others[] = $row;
            }
        }
        // The customers who can be activated come first (newest first inside each group), then those who only need an explanation.
        $results = array_slice(array_merge($ready, $others), 0, EVC_Cash_Till_Rules::MAX_RESULTS);
        return array('status' => 'ok', 'results' => $results);
    }

    /**
     * @return array{status:string,name?:string,email?:string,amount?:string,token?:string}
     *         status: ready | already_active | open_order | not_eligible | unavailable
     */
    public function prepare(string $session_ref, $ref): array {
        $confirmer = ($this->confirmer)();
        $customer = EVC_Cash_Till_Rules::parse_ref($this->secret, $session_ref, $ref);
        if (!$confirmer instanceof EVC_Wc_Completion_Confirmer || $customer < 1) {
            return array('status' => $confirmer instanceof EVC_Wc_Completion_Confirmer ? 'not_eligible' : 'unavailable');
        }
        $state = $this->state_of($confirmer->till_cash_blocker($customer));
        if ($state === null) {
            return array('status' => 'not_eligible');
        }
        if ($state !== 'ready') {
            return array('status' => $state);
        }
        return array(
            'status' => 'ready',
            'name' => EVC_Cash_Till_Rules::short_name((string) get_user_meta($customer, 'first_name', true), (string) get_user_meta($customer, 'last_name', true)),
            'email' => EVC_Cash_Till_Rules::mask_email((string) get_userdata($customer)->user_email),
            'amount' => EVC_Cash_Till_Rules::AMOUNT_TEXT,
            'token' => EVC_Cash_Till_Rules::make_token($this->secret, $session_ref, $customer, ($this->now)()),
        );
    }

    /**
     * @return array{status:string}
     *         status: activated | already_active | open_order | not_eligible | token_expired | pending | manager_required | failed | rate_limited | unavailable
     */
    public function activate(string $session_ref, int $actor, $ref, $token): array {
        $confirmer = ($this->confirmer)();
        $customer = EVC_Cash_Till_Rules::parse_ref($this->secret, $session_ref, $ref);
        if (!$confirmer instanceof EVC_Wc_Completion_Confirmer || $session_ref === '') {
            return array('status' => 'unavailable');
        }
        if ($customer < 1) {
            return array('status' => 'not_eligible');
        }
        $token_state = EVC_Cash_Till_Rules::token_state($this->secret, $session_ref, $customer, $token, ($this->now)());
        if ($token_state === EVC_Cash_Till_Rules::TOKEN_EXPIRED) {
            return array('status' => 'token_expired'); // M3: the 3 minute confirmation ran out; the tablet asks to choose again
        }
        if ($token_state !== EVC_Cash_Till_Rules::TOKEN_OK) {
            return array('status' => 'not_eligible');
        }
        if (!$this->allow(self::ACTIVATE, $session_ref, self::ACTIVATE_MAX)) {
            return array('status' => 'rate_limited');
        }
        $r = $confirmer->confirm_till_cash($actor, $customer);
        $status = self::status_of($r);
        $this->audit->add(($this->now)(), $session_ref, $customer, (int) ($r->order_id ?? 0), $status);
        return array('status' => $status);
    }

    /** Maps the machinery's answer to what the tablet may say (never an internal reason code). */
    public static function status_of(EVC_Wc_Completion_Result $r): string {
        if (in_array($r->outcome, array(EVC_Wc_Completion_Result::RECORDED, EVC_Wc_Completion_Result::ALREADY_RECORDED), true)) {
            return 'activated';
        }
        if ($r->outcome === EVC_Wc_Completion_Result::REFUSED) {
            if ($r->reason === 'already_active') {
                return 'already_active';
            }
            if ($r->reason === 'open_order') {
                return 'open_order';
            }
            return 'not_eligible';
        }
        if ($r->outcome === EVC_Wc_Completion_Result::DEFERRED || ($r->followup !== null && strpos((string) $r->followup, EVC_Cash_Till_Rules::FOLLOWUP_OPEN_PREFIX) === 0)) {
            return 'pending'; // taken, and the shop's recovery step retries it: never counted twice
        }
        if ($r->followup !== null) {
            return 'manager_required'; // taken, but stopped for good (manager follow-up): recovery will NOT finish it
        }
        return 'failed'; // stopped before anything was claimed: the new order was cancelled, the shop can retry
    }

    /** The tablet's word for a blocker; null = this customer is not listed (not an eligible, self-registered customer). */
    private function state_of(?string $blocker): ?string {
        if ($blocker === null) {
            return 'ready';
        }
        if ($blocker === 'already_active' || $blocker === 'open_order') {
            return $blocker;
        }
        return null;
    }

    /** Counts this event; false once the session spent its budget for the window. ONE atomic statement. */
    private function allow(string $bucket, string $session_ref, int $max): bool {
        $now = ($this->now)();
        $name = self::COUNTER_PREFIX . $bucket . '_' . substr(hash('sha256', $session_ref), 0, 24);
        $fresh = '1|' . $now;
        $this->db->query($this->db->prepare(
            "INSERT INTO {$this->db->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = " . self::NEXT_VALUE_SQL,
            $name,
            $fresh,
            $now - self::WINDOW,
            $fresh
        ));
        $state = EVC_Onboarding_Rules::parse_counter($this->db->get_var($this->db->prepare("SELECT option_value FROM {$this->db->options} WHERE option_name = %s", $name)));
        return $state !== null && $state[0] <= $max;
    }
}
