<?php
/**
 * STAGE-09 (fix round, M4) on the REAL stack: an existing site (staff, customer, onboarding, WooCommerce completion
 * ON; EVC_CLUB_CASH_TILL_ENABLED NOT defined) after the upgrade. The real boot must build no cash object, and a Club
 * bank-transfer order must carry no «Τι κάνετε τώρα» note.
 */
final class CashTillUpgradeOffCommerceTest extends EVC_WP_Test_Case {
    public function set_up() {
        parent::set_up();
        $this->assertTrue(defined('WC_VERSION') && defined('PMPRO_VERSION'), 'run with EVC_TEST_COMMERCE_PLUGINS');
        $this->assertFalse(defined('EVC_CLUB_CASH_TILL_ENABLED'));
        evc_test_commerce_configure();
    }

    public function test_the_real_boot_builds_nothing_of_the_cash_path(): void {
        $this->assertTrue(EVC_Wc_Completion_Feature::enabled());
        $this->assertInstanceOf(EVC_Wc_Completion_Confirmer::class, EVC_Wc_Completion_Plugin::confirmer(), 'the completion path itself runs');
        $this->assertFalse(EVC_Cash_Till_Feature::enabled());
        $this->assertNull(EVC_Cash_Till_Plugin::parts());
        $this->assertFalse(EVC_Cash_Till_Plugin::ready());
        $this->assertFalse(has_action('woocommerce_thankyou', array('EVC_Cash_Till_Thankyou', 'render')));
        global $wp_filter;
        foreach (isset($wp_filter['woocommerce_thankyou']) ? $wp_filter['woocommerce_thankyou']->callbacks : array() as $callbacks) {
            foreach ($callbacks as $callback) {
                $fn = $callback['function'];
                $this->assertFalse(is_array($fn) && is_object($fn[0]) && strpos(get_class($fn[0]), 'EVC_Cash_Till') === 0, 'no thank-you note');
            }
        }
    }

    public function test_no_cash_route_and_no_session_flag_with_the_real_stack(): void {
        foreach (array_keys(rest_get_server()->get_routes()) as $route) {
            $this->assertStringNotContainsString('/till/cash', $route);
            $this->assertStringNotContainsString('/join/cash', $route);
        }
        $this->login_as($this->create_staff_user());
        $r = $this->rest('GET', '/evangelou-club/v1/session', null, $this->nonce());
        $this->assertSame(200, $r->get_status(), wp_json_encode($r->get_data()));
        $this->assertArrayNotHasKey('cash_till', $r->get_data()['features']);
    }

    public function test_the_join_cash_route_does_not_exist(): void {
        $customer = (int) self::factory()->user->create(array('role' => 'customer'));
        $this->login_as($customer);
        $r = $this->rest('POST', '/evangelou-club-customer/v1/join/cash', array(), $this->nonce());
        $this->assertSame(404, $r->get_status());
    }

    public function test_a_bank_transfer_club_order_gets_no_note_from_the_cash_path(): void {
        $customer = (int) self::factory()->user->create(array('role' => 'customer'));
        $order = wc_create_order(array('customer_id' => $customer));
        $order->add_product(wc_get_product(EVC_TEST_CLUB_PRODUCT), 1);
        $order->set_payment_method('bacs');
        $order->set_currency('EUR');
        $order->calculate_totals();
        $order->save();
        $order->update_status('on-hold');
        wp_set_current_user($customer);
        ob_start();
        do_action('woocommerce_thankyou', $order->get_id());
        $html = (string) ob_get_clean();
        $this->assertStringNotContainsString('Τι κάνετε τώρα', $html);
        $this->assertStringNotContainsString('evc-cash-next', $html);
    }
}
