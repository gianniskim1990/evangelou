<?php
/**
 * STAGE-09: with EVC_CLUB_CASH_TILL_ENABLED undefined (every suite but the cash-till ones) nothing of the cash at the
 * till exists: no route, no hook, no menu, no join route, no session feature, and its classes refuse construction.
 */
final class CashTillOffTest extends EVC_WP_Test_Case {
    public function test_off_by_default_nothing_exists(): void {
        if (defined('EVC_CLUB_CASH_TILL_ENABLED')) {
            $this->markTestSkipped('a cash-till suite defines the constant');
        }
        $this->assertFalse(EVC_Cash_Till_Feature::enabled());
        $this->assertFalse(EVC_Cash_Till_Plugin::ready());
        $log = (string) tempnam(sys_get_temp_dir(), 'evc-log');
        ini_set('error_log', $log);
        try {
            EVC_Cash_Till_Plugin::boot('');
            EVC_Cash_Till_Plugin::boot(array('confirmer' => function () {
                return null;
            }));
        } finally {
            ini_restore('error_log');
        }
        $this->assertSame('', (string) file_get_contents($log), 'returned at the gate: not even a wiring attempt');
        @unlink($log);
        $this->assertNull(EVC_Cash_Till_Plugin::parts());
        $this->assertFalse(has_action('rest_api_init', array('EVC_Cash_Till_Plugin', 'register_routes')));
        global $wp_filter;
        foreach (array('woocommerce_thankyou', 'admin_menu') as $hook) {
            foreach (isset($wp_filter[$hook]) ? $wp_filter[$hook]->callbacks : array() as $callbacks) {
                foreach ($callbacks as $callback) {
                    $fn = $callback['function'];
                    $class = is_array($fn) ? (is_object($fn[0]) ? get_class($fn[0]) : (string) $fn[0]) : '';
                    $this->assertStringStartsNotWith('EVC_Cash_Till', $class, $hook . ' carries nothing of the cash at the till');
                }
            }
        }
        do_action('rest_api_init', rest_get_server());
        foreach (array_keys(rest_get_server()->get_routes()) as $route) {
            $this->assertStringNotContainsString('/till/cash', $route);
            $this->assertStringNotContainsString('/join/cash', $route);
        }
    }

    public function test_the_classes_refuse_construction_while_off(): void {
        if (defined('EVC_CLUB_CASH_TILL_ENABLED')) {
            $this->markTestSkipped('a cash-till suite defines the constant');
        }
        global $wpdb;
        foreach (array(
            function () use ($wpdb) {
                new EVC_Cash_Till_Audit($wpdb);
            },
            function () {
                new EVC_Cash_Till_Search();
            },
        ) as $make) {
            try {
                $make();
                $this->fail('constructed while off');
            } catch (LogicException $e) {
                $this->assertStringContainsString('EVC_CLUB_CASH_TILL_ENABLED', $e->getMessage());
            }
        }
    }

    public function test_the_constant_needs_the_exact_boolean_true(): void {
        foreach (array('true', 1, '1', 'yes', null, 0, false) as $value) {
            $this->assertFalse(EVC_Cash_Till_Feature::is_enabled_value($value), var_export($value, true));
        }
        $this->assertTrue(EVC_Cash_Till_Feature::is_enabled_value(true));
    }
}
