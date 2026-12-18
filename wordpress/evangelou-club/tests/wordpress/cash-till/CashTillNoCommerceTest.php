<?php
/**
 * STAGE-09 wp-cash-till suite: EVC_CLUB_CASH_TILL_ENABLED and every flag it stands on are ON, but there is no
 * WooCommerce / PMPro and no commerce source: the whole thing must stay INERT and honest (no cash route, no "cash"
 * on the till status, the join page cannot offer cash), and a wiring failure must never leak a name or an e-mail.
 */
final class CashTillNoCommerceTest extends EVC_WP_Test_Case {
    public function test_the_feature_is_on_only_with_every_prerequisite(): void {
        $this->assertTrue(EVC_Cash_Till_Feature::enabled());
        $this->assertSame(array('cash_till_staff' => true, 'cash_till_completion' => true, 'cash_till_onboarding' => true), EVC_Cash_Till_Feature::prerequisites());
    }

    public function test_without_a_commerce_source_the_wiring_stays_inert_and_logs_no_personal_data(): void {
        $log = (string) tempnam(sys_get_temp_dir(), 'evc-log');
        ini_set('error_log', $log);
        try {
            EVC_Cash_Till_Plugin::boot('');
        } finally {
            ini_restore('error_log');
        }
        $text = (string) file_get_contents($log);
        @unlink($log);
        $this->assertNull(EVC_Cash_Till_Plugin::parts());
        $this->assertFalse(EVC_Cash_Till_Plugin::ready());
        $this->assertStringContainsString('stayed inert', $text);
        $this->assertStringNotContainsString('@', $text);
    }

    public function test_no_cash_route_exists_without_the_wiring(): void {
        EVC_Cash_Till_Plugin::boot('');
        do_action('rest_api_init', rest_get_server());
        foreach (array_keys(rest_get_server()->get_routes()) as $route) {
            $this->assertStringNotContainsString('/till/cash', $route);
        }
    }

    public function test_the_till_status_does_not_offer_cash_while_it_cannot_be_taken(): void {
        $staff = $this->create_staff_user();
        $this->login_as($staff);
        $nonce = $this->nonce();
        $response = $this->rest('GET', '/' . EVC_Rest_Security::NAMESPACE_V1 . '/session', null, $nonce);
        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $data = $response->get_data();
        $features = isset($data['features']) && is_array($data['features']) ? $data['features'] : array();
        $this->assertArrayNotHasKey('cash_till', $features);
    }

    public function test_the_service_is_not_ready_without_the_completion_path(): void {
        $service = new EVC_Cash_Till_Service(function () {
            return null;
        }, new EVC_Cash_Till_Search(), new EVC_Cash_Till_Audit($GLOBALS['wpdb']), 'time', 'secret-for-tests-only-0123456789abcdef', $GLOBALS['wpdb']);
        $this->assertFalse($service->ready());
        $this->assertSame(array('status' => 'unavailable'), $service->search('abcdef0123456789abcdef0123456789', 'Παπα'));
        $this->assertSame(array('status' => 'unavailable'), $service->prepare('abcdef0123456789abcdef0123456789', 'x'));
        $this->assertSame(array('status' => 'unavailable'), $service->activate('abcdef0123456789abcdef0123456789', 1, 'x', 'y'));
    }

    public function test_the_surname_rule_is_a_folded_prefix(): void {
        $this->assertTrue(EVC_Cash_Till_Search::surname_starts_with('Παπαδόπουλος', 'Παπαδοπουλος'));
        $this->assertTrue(EVC_Cash_Till_Search::surname_starts_with('Παπαδόπουλος', 'ΠΑΠΑΔΟ'));
        $this->assertFalse(EVC_Cash_Till_Search::surname_starts_with('Παπαδόπουλος', 'πουλος'), 'a prefix, not a part');
        $this->assertFalse(EVC_Cash_Till_Search::surname_starts_with('Παπαδόπουλος', ''));
    }

    public function test_the_followup_words_are_the_ones_of_the_markers(): void {
        $this->assertSame(EVC_Wc_Completion_Markers::FOLLOWUP_KEY, EVC_Cash_Till_Rules::FOLLOWUP_META);
        $this->assertSame(EVC_Wc_Completion_Markers::OPEN_PREFIX, EVC_Cash_Till_Rules::FOLLOWUP_OPEN_PREFIX);
        $this->assertSame(EVC_Wc_Completion_Markers::MANAGER_PREFIX, EVC_Cash_Till_Rules::FOLLOWUP_MANAGER_PREFIX);
    }

    public function test_a_followup_that_the_recovery_will_not_retry_is_never_called_pending(): void {
        $make = function (string $outcome, ?string $followup): EVC_Wc_Completion_Result {
            $r = new EVC_Wc_Completion_Result($outcome, 'x');
            $r->followup = $followup;
            return $r;
        };
        $U = EVC_Wc_Completion_Result::UNAVAILABLE;
        $this->assertSame('pending', EVC_Cash_Till_Service::status_of($make($U, 'open:0')));
        $this->assertSame('pending', EVC_Cash_Till_Service::status_of($make($U, 'open:3')));
        $this->assertSame('pending', EVC_Cash_Till_Service::status_of($make(EVC_Wc_Completion_Result::DEFERRED, null)));
        $this->assertSame('manager_required', EVC_Cash_Till_Service::status_of($make($U, 'manager:order_changed')));
        $this->assertSame('manager_required', EVC_Cash_Till_Service::status_of($make(EVC_Wc_Completion_Result::CONFLICT, 'manager:x')));
        $this->assertSame('manager_required', EVC_Cash_Till_Service::status_of($make($U, 'followup_not_written')), 'an unwritten index is not a retry either');
        $this->assertSame('failed', EVC_Cash_Till_Service::status_of($make($U, null)));
        $this->assertSame('activated', EVC_Cash_Till_Service::status_of($make(EVC_Wc_Completion_Result::RECORDED, null)));
        $refused = new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::REFUSED, 'already_active');
        $this->assertSame('already_active', EVC_Cash_Till_Service::status_of($refused));
    }

    public function test_the_audit_outcomes_are_shown_in_greek(): void {
        foreach (array('activated', 'already_active', 'open_order', 'not_eligible', 'pending', 'manager_required', 'failed') as $code) {
            $label = EVC_Cash_Till_Admin_Page::outcome_label($code);
            $this->assertSame(0, preg_match('/[A-Za-z]/', $label), $code . ' → ' . $label);
        }
        $this->assertSame('Άγνωστο', EVC_Cash_Till_Admin_Page::outcome_label('whatever'));
    }
}
