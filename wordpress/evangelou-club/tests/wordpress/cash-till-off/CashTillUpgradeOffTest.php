<?php
/**
 * STAGE-09 (fix round, M4): the state of an EXISTING site that upgrades to this build. The staff till, the customer
 * area, the onboarding and the WooCommerce completion are all ON, but EVC_CLUB_CASH_TILL_ENABLED is NOT defined.
 * Nothing of the cash at the till may exist: no route, no hook, no menu, no session flag, no cash option on the join
 * page, no thank-you note, no constructed object.
 */
final class CashTillUpgradeOffTest extends EVC_WP_Test_Case {
    /** @var string */
    private $asset_dir;

    public function set_up() {
        parent::set_up();
        if (defined('EVC_CLUB_CASH_TILL_ENABLED')) {
            $this->markTestSkipped('this suite runs WITHOUT the cash constant');
        }
        if (get_role('customer') === null) {
            add_role('customer', 'Customer', array('read' => true));
        }
        $this->asset_dir = sys_get_temp_dir() . '/evc-join-assets-' . wp_generate_password(8, false, false);
        mkdir($this->asset_dir . '/assets', 0777, true);
        file_put_contents($this->asset_dir . '/assets/customer-Ab12Cd34.js', '/* test asset */');
        file_put_contents($this->asset_dir . '/manifest.json', wp_json_encode(array('customer.html' => array('file' => 'assets/customer-Ab12Cd34.js', 'isEntry' => true))));
    }

    public function tear_down() {
        if (is_string($this->asset_dir) && is_dir($this->asset_dir)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->asset_dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->asset_dir);
        }
        wp_set_current_user(0);
        parent::tear_down();
    }

    public function test_every_prerequisite_is_on_and_the_feature_is_still_off(): void {
        $this->assertTrue(EVC_Staff_Feature::enabled());
        $this->assertTrue(EVC_Customer_Feature::enabled());
        $this->assertTrue(EVC_Onboarding_Feature::enabled());
        $this->assertTrue(EVC_Wc_Completion_Feature::enabled());
        $this->assertSame(array('cash_till_staff' => true, 'cash_till_completion' => true, 'cash_till_onboarding' => true), EVC_Cash_Till_Feature::prerequisites());
        $this->assertFalse(EVC_Cash_Till_Feature::enabled());
        $this->assertFalse(EVC_Cash_Till_Plugin::ready());
        $this->assertNull(EVC_Cash_Till_Plugin::parts());
    }

    public function test_no_route_no_hook_no_menu_exists(): void {
        EVC_Cash_Till_Plugin::boot('');
        $this->assertFalse(has_action('rest_api_init', array('EVC_Cash_Till_Plugin', 'register_routes')));
        global $wp_filter;
        foreach (array('woocommerce_thankyou', 'admin_menu', 'rest_api_init') as $hook) {
            foreach (isset($wp_filter[$hook]) ? $wp_filter[$hook]->callbacks : array() as $callbacks) {
                foreach ($callbacks as $callback) {
                    $fn = $callback['function'];
                    $class = is_array($fn) ? (is_object($fn[0]) ? get_class($fn[0]) : (string) $fn[0]) : '';
                    $this->assertStringStartsNotWith('EVC_Cash_Till', $class, $hook);
                    $this->assertStringStartsNotWith('EVC_Rest_Cash_Till', $class, $hook);
                }
            }
        }
        do_action('rest_api_init', rest_get_server());
        foreach (array_keys(rest_get_server()->get_routes()) as $route) {
            $this->assertStringNotContainsString('/till/cash', $route);
            $this->assertStringNotContainsString('/join/cash', $route);
        }
    }

    public function test_the_till_status_has_no_cash_flag(): void {
        $this->login_as($this->create_staff_user());
        $r = $this->rest('GET', '/evangelou-club/v1/session', null, $this->nonce());
        $this->assertSame(200, $r->get_status(), wp_json_encode($r->get_data()));
        $this->assertArrayNotHasKey('cash_till', $r->get_data()['features']);
        $this->assertSame(array('qr_lookup', 'phone_lookup', 'coffee_redemption', 'history'), array_keys($r->get_data()['features']), 'exactly the features of before');
    }

    public function test_the_join_page_offers_no_cash_option(): void {
        EVC_Onboarding_Plugin::boot(array('assets' => new EVC_Staff_Assets($this->asset_dir, 'https://cdn.example.test/customer-app', EVC_Customer_Shell::ASSET_ENTRY)));
        $parts = EVC_Onboarding_Plugin::parts();
        $this->assertIsArray($parts);
        $customer = self::factory()->user->create(array('role' => 'customer'));
        $page = $parts['shell']->join(get_userdata($customer));
        $this->assertSame(200, $page['status'], $page['body']);
        $this->assertSame(1, preg_match('#<script type="application/json" id="evc-customer-config">(.*?)</script>#s', $page['body'], $m));
        $config = json_decode($m[1], true);
        $this->assertIsArray($config);
        $this->assertArrayNotHasKey('cash', $config);
        $this->assertStringNotContainsString('μετρητά', $page['body']);
    }

    public function test_the_classes_refuse_to_be_built(): void {
        foreach (array('EVC_Cash_Till_Audit', 'EVC_Cash_Till_Search') as $class) {
            try {
                $class === 'EVC_Cash_Till_Audit' ? new EVC_Cash_Till_Audit($GLOBALS['wpdb']) : new EVC_Cash_Till_Search();
                $this->fail($class . ' was built while off');
            } catch (LogicException $e) {
                $this->assertStringContainsString('EVC_CLUB_CASH_TILL_ENABLED', $e->getMessage());
            }
        }
    }
}
