<?php
/**
 * STAGE-09 on the REAL stack: WooCommerce 11.2.1 + PMPro 3.8.9 + PMPro WooCommerce 1.11 (HPOS and posts in CI), the
 * Club database, the REAL plugins_loaded boot with EVC_CLUB_CASH_TILL_ENABLED and the flags it stands on (staff,
 * customer, onboarding, WooCommerce completion). The till is driven through its REAL REST routes with a real shared
 * staff session; the money side is the one trusted machinery (the same order, level, provenance and member rows as the
 * manual confirmation). Nothing here is a real payment. CI only.
 */
final class CashTillCommerceTest extends EVC_WP_Test_Case {
    const SEARCH = '/evangelou-club/v1/till/cash/search';
    const PREPARE = '/evangelou-club/v1/till/cash/prepare';
    const ACTIVATE = '/evangelou-club/v1/till/cash/activate';
    const LOOKUP = '/evangelou-club/v1/members/lookup';
    const ME = '/evangelou-club-customer/v1/me';
    const QR = '/evangelou-club-customer/v1/me/qr';

    /** @var EVC_Wc_Completion_Confirmer */
    private $confirmer;
    /** @var array<string,mixed> */
    private $cash;
    /** @var int */
    private $staff;
    /** @var wpdb[] */
    private $connections = array();
    /** @var EVC_Member_Lock[] */
    private $held = array();

    public function set_up() {
        parent::set_up();
        $this->assertTrue(defined('WC_VERSION') && defined('PMPRO_VERSION') && defined('PMPROWC_DIR'), 'run with EVC_TEST_COMMERCE_PLUGINS');
        evc_test_commerce_configure();
        $this->assertTrue(EVC_Cash_Till_Feature::enabled());
        $confirmer = EVC_Wc_Completion_Plugin::confirmer();
        $this->assertInstanceOf(EVC_Wc_Completion_Confirmer::class, $confirmer, 'the real boot built the completion path');
        $this->confirmer = $confirmer;
        $parts = EVC_Cash_Till_Plugin::parts();
        $this->assertIsArray($parts, 'the real boot wired the cash at the till');
        $this->cash = $parts;
        $this->assertTrue(EVC_Cash_Till_Plugin::ready());
        $this->staff = $this->create_staff_user();
        $this->token = $this->login_as($this->staff);
    }

    public function tear_down() {
        foreach ($this->held as $lock) {
            $lock->release();
        }
        foreach ($this->connections as $db) {
            $db->close();
        }
        delete_option(EVC_Cash_Till_Audit::OPTION);
        unset($GLOBALS['current_screen'], $_REQUEST['_wpnonce']);
        wp_set_current_user(0);
        parent::tear_down();
    }

    // ---- helpers ------------------------------------------------------------------------------------

    private function customer(string $last = 'Παπαδοπούλου', bool $terms = true): int {
        $id = (int) self::factory()->user->create(array('role' => 'customer', 'first_name' => 'Μαρία', 'last_name' => $last, 'user_email' => 'cash.' . wp_generate_password(8, false, false) . '@example.org'));
        if ($terms) {
            update_user_meta($id, EVC_Cash_Till_Rules::TERMS_META, array('version' => EVC_Onboarding_Rules::TERMS_VERSION, 'at' => gmdate('c')));
        }
        return $id;
    }

    /** A POST to a till route as the shared staff account (its own session, nonce, cookie). */
    private function till(string $route, array $body): WP_REST_Response {
        $this->use_session($this->staff, (string) $this->session_token(), null);
        return $this->rest('POST', $route, $body, $this->nonce());
    }

    /** @var string|null */
    private $token;

    private function session_token(): string {
        return (string) $this->token;
    }

    /** @return array{ref:string,token:string} */
    private function prepared(int $customer): array {
        $found = $this->till(self::SEARCH, array('query' => get_userdata($customer)->user_email));
        $this->assertSame(200, $found->get_status(), wp_json_encode($found->get_data()));
        $results = $found->get_data()['results'];
        $this->assertCount(1, $results);
        $prepared = $this->till(self::PREPARE, array('ref' => $results[0]['ref']));
        $this->assertSame(200, $prepared->get_status());
        $this->assertSame('ready', $prepared->get_data()['status'], wp_json_encode($prepared->get_data()));
        return array('ref' => $results[0]['ref'], 'token' => $prepared->get_data()['token']);
    }

    private function activate(array $p): WP_REST_Response {
        return $this->till(self::ACTIVATE, array('ref' => $p['ref'], 'token' => $p['token']));
    }

    private function rows(int $user_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT id, status, startdate, enddate FROM {$wpdb->pmpro_memberships_users} WHERE user_id = %d AND membership_id = %d ORDER BY id", $user_id, EVC_TEST_CLUB_LEVEL), ARRAY_A);
    }

    /** @return WC_Order[] every Club order of the customer, any status */
    private function orders(int $customer): array {
        return array_values(array_filter(wc_get_orders(array('customer_id' => $customer, 'limit' => -1, 'status' => array_keys(wc_get_order_statuses()))), function ($o) {
            return $o instanceof WC_Order;
        }));
    }

    private function bank_order(int $customer, string $status = 'on-hold'): WC_Order {
        $order = wc_create_order(array('customer_id' => $customer));
        $order->add_product(wc_get_product(EVC_TEST_CLUB_PRODUCT), 1);
        $order->set_payment_method('bacs');
        $order->set_currency('EUR');
        $order->set_billing_email('club.billing@example.org');
        $order->calculate_totals();
        $order->save();
        $order->update_status($status);
        return wc_get_order($order->get_id());
    }

    private function club(): EVC_Club_Db {
        return EVC_Club_Db::connect(EVC_Db_Config::from_constants());
    }

    private function second_connection(): wpdb {
        $db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $db->set_prefix($GLOBALS['wpdb']->prefix);
        $this->connections[] = $db;
        return $db;
    }

    /** The member's QR from the shipped customer backend (real constants). */
    private function issue_qr(int $customer, EVC_Fixed_Clock $clock): string {
        $backend = new EVC_Customer_Qr_Backend(function () {
            return array('customer' => true) + EVC_Customer_Qr_Backend::constants();
        }, null, $clock);
        $r = $backend->issue($customer);
        $this->assertSame('issued', $r['result'], (string) $backend->last_reason());
        return $r['token'];
    }

    private function scan(EVC_Fixed_Clock $clock, string $token): WP_REST_Response {
        (new EVC_Rest_Lookup_Controller(new EVC_Club_Lookup_Backend(null, null, $clock)))->register_routes(true);
        $this->use_session($this->staff, $this->session_token(), null);
        return $this->rest('POST', self::LOOKUP, array('method' => 'qr', 'qr_token' => $token), $this->nonce());
    }

    private function redeem(EVC_Fixed_Clock $clock, string $member): WP_REST_Response {
        (new EVC_Rest_Redeem_Controller(new EVC_Club_Redemption_Backend(new EVC_Approved_Coffee_Catalogue_Source(), null, null, $clock)))->register_routes(true);
        $this->use_session($this->staff, $this->session_token(), null);
        return $this->rest('POST', $this->redeem_route($member), array('request_id' => self::uuid4(), 'coffee_code' => 'espresso'), $this->nonce());
    }

    private function complete_as(int $user, int $order_id): void {
        if (!class_exists('WP_Screen')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
        }
        wp_set_current_user($user);
        $GLOBALS['current_screen'] = WP_Screen::get('dashboard');
        $action = (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'update-order_' : 'update-post_') . $order_id;
        $_REQUEST['_wpnonce'] = wp_create_nonce($action);
        try {
            $this->assertSame(1, check_admin_referer($action));
            wc_get_order($order_id)->update_status('completed', '', true);
        } finally {
            unset($GLOBALS['current_screen'], $_REQUEST['_wpnonce']);
            wp_set_current_user(0);
        }
    }

    /** A customer's bearer reading of /me and /me/qr (state words only). */
    private function card(int $customer): array {
        $this->login_as($customer);
        $me = $this->rest('GET', self::ME, null, $this->nonce());
        $qr = $this->rest('GET', self::QR, null, $this->nonce());
        $out = array('me' => $me->get_status() === 200 ? $me->get_data()['membership']['state'] : 'http' . $me->get_status(), 'qr' => $qr->get_status() === 200 ? $qr->get_data()['qr']['state'] : 'http' . $qr->get_status());
        $this->use_session($this->staff, $this->session_token(), null);
        return $out;
    }

    // ---- the happy path -----------------------------------------------------------------------------

    public function test_cash_activation_end_to_end_uses_the_one_trusted_machinery(): void {
        $this->setExpectedDeprecated('pmprommpu_addMembershipLevel');
        $customer = $this->customer();
        $p = $this->prepared($customer);
        $this->assertSame(array(), $this->rows($customer));

        $r = $this->activate($p);
        $this->assertSame(200, $r->get_status(), wp_json_encode($r->get_data()));
        $this->assertSame(array('status' => 'activated'), $r->get_data());

        $orders = $this->orders($customer);
        $this->assertCount(1, $orders, 'a REAL WooCommerce order');
        $order = $orders[0];
        $this->assertSame('completed', $order->get_status());
        $this->assertSame(EVC_Cash_Till_Rules::CREATED_VIA, $order->get_created_via());
        $this->assertSame('bacs', $order->get_payment_method());
        $this->assertSame(EVC_Cash_Till_Copy::PAYMENT_TITLE, $order->get_payment_method_title());
        $this->assertSame('20.00', wc_format_decimal($order->get_total(), 2));
        $this->assertSame('EUR', $order->get_currency());
        $this->assertSame(
            EVC_Commerce_Source_Config::from_constants()->ref(EVC_Cash_Till_Rules::MARKER_NAMESPACE, $order->get_id() . ':' . $customer),
            $order->get_meta(EVC_Cash_Till_Rules::ORDER_META),
            'the keyed marker'
        );

        $rows = $this->rows($customer);
        $this->assertCount(1, $rows);
        $this->assertSame('active', $rows[0]['status']);
        $this->assertNotEmpty($rows[0]['enddate']);
        $this->assertNotSame('0000-00-00 00:00:00', $rows[0]['enddate']);

        $club = $this->club();
        $member = $club->fetch_one('SELECT member_public_id FROM evc_members WHERE wp_user_id = ?', array($customer));
        $this->assertNotNull($member, 'the Club member row exists');
        $movements = $club->fetch_all('SELECT authority, evidence_kind, amount_minor, currency FROM evc_pay_movements WHERE wp_user_id = ?', array($customer));
        $this->assertCount(1, $movements);
        $this->assertSame('manual_admin', $movements[0]['authority'], 'no new authority (no migration)');
        $this->assertSame(EVC_Payment_Evidence::KIND_STAFF_CASH_CONFIRMATION, $movements[0]['evidence_kind'], 'distinguishable from a bank-transfer confirmation');
        $this->assertSame(2000, (int) $movements[0]['amount_minor']);
        $this->assertSame('EUR', $movements[0]['currency']);
        $events = $club->fetch_all('SELECT outcome, staff_wp_user_id FROM evc_audit_events WHERE event_type = ? AND details_json LIKE ? ORDER BY id', array(EVC_Wc_Completion_Confirmer::EVENT, '%' . EVC_Commerce_Source_Config::from_constants()->ref('wc_order', (string) $order->get_id()) . '%'));
        $this->assertNotEmpty($events, 'the Club audited the confirmation');

        $lines = (new EVC_Cash_Till_Audit($GLOBALS['wpdb']))->recent(5);
        $this->assertCount(1, $lines);
        $this->assertSame($customer, $lines[0]['c']);
        $this->assertSame($order->get_id(), $lines[0]['o']);
        $this->assertSame('activated', $lines[0]['r']);
        $this->assertStringNotContainsString('@', wp_json_encode(get_option(EVC_Cash_Till_Audit::OPTION)), 'no e-mail in the audit');
    }

    public function test_a_second_activation_for_the_same_customer_is_refused_and_creates_nothing(): void {
        $this->setExpectedDeprecated('pmprommpu_addMembershipLevel');
        $customer = $this->customer();
        $p = $this->prepared($customer);
        $this->assertSame('activated', $this->activate($p)->get_data()['status']);
        // The very same screen submitted again (double click / retry with the same token).
        $again = $this->activate($p);
        $this->assertSame('already_active', $again->get_data()['status']);
        $this->assertCount(1, $this->orders($customer), 'no second order');
        $this->assertCount(1, $this->rows($customer), 'no second membership row');
        $this->assertCount(1, $this->club()->fetch_all('SELECT movement_id FROM evc_pay_movements WHERE wp_user_id = ?', array($customer)));
        // Searching again shows the customer as already active, and prepare no longer hands out a token.
        $found = $this->till(self::SEARCH, array('query' => get_userdata($customer)->user_email))->get_data()['results'];
        $this->assertSame('already_active', $found[0]['state']);
        $prepared = $this->till(self::PREPARE, array('ref' => $found[0]['ref']))->get_data();
        $this->assertSame('already_active', $prepared['status']);
        $this->assertArrayNotHasKey('token', $prepared);
    }

    public function test_an_open_bank_transfer_order_blocks_cash(): void {
        $customer = $this->customer();
        $p = $this->prepared($customer);
        $bank = $this->bank_order($customer);
        $r = $this->activate($p);
        $this->assertSame('open_order', $r->get_data()['status']);
        $this->assertCount(1, $this->orders($customer), 'only the bank-transfer order; none created');
        $this->assertSame($bank->get_id(), $this->orders($customer)[0]->get_id());
        $this->assertSame(array(), $this->rows($customer));
        $this->assertSame('on-hold', wc_get_order($bank->get_id())->get_status());
    }

    public function test_a_held_member_lock_creates_nothing_and_a_retry_succeeds(): void {
        $this->setExpectedDeprecated('pmprommpu_addMembershipLevel');
        $customer = $this->customer();
        $p = $this->prepared($customer);
        $lock = EVC_Member_Lock::acquire($this->second_connection(), $customer, 0);
        $this->assertNotNull($lock);
        $this->held[] = $lock;
        $blocked = $this->activate($p);
        $this->assertSame('failed', $blocked->get_data()['status']);
        $this->assertSame(array(), $this->orders($customer), 'nothing was created while another request held the member');
        $this->assertSame(array(), $this->rows($customer));
        array_pop($this->held)->release();
        $this->assertSame('activated', $this->activate($p)->get_data()['status']);
        $this->assertCount(1, $this->rows($customer));
    }

    // ---- who may be found and who may do it ----------------------------------------------------------

    public function test_only_self_registered_customers_with_the_terms_are_found_and_at_most_five(): void {
        $nobody_terms = $this->customer('Ζωγραφάκης', false);
        $this->assertSame(array(), $this->till(self::SEARCH, array('query' => get_userdata($nobody_terms)->user_email))->get_data()['results'], 'terms not accepted: not listed');
        $admin = (int) self::factory()->user->create(array('role' => 'administrator', 'last_name' => 'Ζωγραφάκης', 'user_email' => 'admin.' . wp_generate_password(6, false, false) . '@example.org'));
        update_user_meta($admin, EVC_Cash_Till_Rules::TERMS_META, array('version' => EVC_Onboarding_Rules::TERMS_VERSION));
        $this->assertSame(array(), $this->till(self::SEARCH, array('query' => get_userdata($admin)->user_email))->get_data()['results'], 'an administrator is never listed');
        for ($i = 0; $i < 7; $i++) {
            $this->customer('Ζωγραφάκης');
        }
        $found = $this->till(self::SEARCH, array('query' => 'Ζωγραφ'));
        $this->assertSame(200, $found->get_status());
        $results = $found->get_data()['results'];
        $this->assertCount(5, $results, 'never more than five');
        foreach ($results as $row) {
            $this->assertSame(array('ref', 'name', 'email', 'state'), array_keys($row));
            $this->assertStringNotContainsString('example.org', $row['email'], 'masked e-mail');
            $this->assertSame('ready', $row['state']);
        }
    }

    public function test_a_search_that_is_too_short_is_refused_and_the_budget_is_limited(): void {
        $this->assertContains($this->till(self::SEARCH, array('query' => 'ab'))->get_status(), array(400, 422));
        $this->assertContains($this->till(self::SEARCH, array())->get_status(), array(400, 422));
        $last = 0;
        for ($i = 0; $i < 40; $i++) {
            $last = $this->till(self::SEARCH, array('query' => 'Ζωγραφάκης'))->get_status();
            if ($last === 429) {
                break;
            }
        }
        $this->assertSame(429, $last, 'the session runs out of searches');
    }

    public function test_a_ref_or_token_cannot_be_forged_or_replayed_across_sessions(): void {
        $customer = $this->customer();
        $p = $this->prepared($customer);
        foreach (array('', '1.x', (string) $customer, $customer . '.' . str_repeat('0', 64), 'abc') as $ref) {
            $this->assertSame('not_eligible', $this->till(self::PREPARE, array('ref' => $ref))->get_data()['status'], 'ref ' . $ref);
            $this->assertSame('not_eligible', $this->activate(array('ref' => $ref, 'token' => $p['token']))->get_data()['status']);
        }
        $this->assertSame('not_eligible', $this->activate(array('ref' => $p['ref'], 'token' => 'forged'))->get_data()['status']);
        $this->assertSame('not_eligible', $this->activate(array('ref' => $p['ref'], 'token' => ''))->get_data()['status']);
        // Another till session cannot replay this session's reference.
        $this->token = $this->login_as($this->staff);
        $this->assertSame('not_eligible', $this->activate($p)->get_data()['status']);
        $this->assertSame(array(), $this->orders($customer));
    }

    public function test_only_the_till_account_may_use_the_routes(): void {
        $customer = $this->customer();
        foreach (array(self::SEARCH => array('query' => 'Παπαδοπ'), self::PREPARE => array('ref' => 'x'), self::ACTIVATE => array('ref' => 'x', 'token' => 'y')) as $route => $body) {
            // anonymous
            wp_set_current_user(0);
            unset($_SERVER['HTTP_X_WP_NONCE']);
            $this->assertContains($this->rest('POST', $route, $body)->get_status(), array(401, 403), 'anonymous ' . $route);
            // the customer, an administrator and a shop manager (each with a valid nonce)
            foreach (array($customer, $this->create_user_with_role('administrator'), $this->create_user_with_role('shop_manager')) as $user) {
                $this->login_as($user);
                $this->assertContains($this->rest('POST', $route, $body, $this->nonce())->get_status(), array(401, 403), $route);
            }
        }
        $this->assertSame(array(), $this->orders($customer));
        $this->assertSame(array(), get_option(EVC_Cash_Till_Audit::OPTION, array()));
    }

    public function test_the_three_routes_are_the_only_cash_routes_and_none_reverses(): void {
        $routes = array_filter(array_keys(rest_get_server()->get_routes()), function ($r) {
            return strpos($r, '/till/cash') !== false;
        });
        sort($routes);
        $this->assertSame(array('/evangelou-club/v1/till/cash/activate', '/evangelou-club/v1/till/cash/prepare', '/evangelou-club/v1/till/cash/search'), array_values($routes));
        $this->assertSame(array(), array_filter(array_keys(rest_get_server()->get_routes()), function ($r) {
            return strpos($r, '/evangelou-club/v1') === 0 && preg_match('#/(cancel|refund|reverse|undo|void)#', $r) === 1;
        }));
    }

    // ---- the shared account stays refused everywhere else -------------------------------------------

    public function test_the_shared_staff_account_still_cannot_confirm_a_bank_transfer_order_or_anything_else(): void {
        $customer = $this->customer();
        $order = $this->bank_order($customer);
        // The old confirmation path, called directly.
        $r = $this->confirmer->confirm($this->staff, $order->get_id(), 'on-hold');
        $this->assertNotContains($r->outcome, array(EVC_Wc_Completion_Result::RECORDED, EVC_Wc_Completion_Result::ALREADY_RECORDED));
        $this->assertSame(array(), $this->rows($customer));
        // The same through the order screen, as the staff account.
        if (!class_exists('WP_Screen')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
        }
        wp_set_current_user($this->staff);
        $GLOBALS['current_screen'] = WP_Screen::get('dashboard');
        $action = (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'update-order_' : 'update-post_') . $order->get_id();
        $_REQUEST['_wpnonce'] = wp_create_nonce($action);
        wc_get_order($order->get_id())->update_status('completed', '', true);
        $this->assertSame(array(), $this->rows($customer), 'the shared account never confirms a bank transfer');
        $this->assertNull($this->club()->fetch_one('SELECT movement_id FROM evc_pay_movements WHERE wp_user_id = ?', array($customer)));
    }

    public function test_a_forged_cash_order_is_not_trusted(): void {
        $customer = $this->customer();
        // A hand-made order that only CLAIMS to be a till order (created_via and a wrong marker).
        $order = wc_create_order(array('customer_id' => $customer, 'created_via' => EVC_Cash_Till_Rules::CREATED_VIA));
        $order->add_product(wc_get_product(EVC_TEST_CLUB_PRODUCT), 1);
        $order->set_payment_method('bacs');
        $order->set_currency('EUR');
        $order->calculate_totals();
        $order->update_meta_data(EVC_Cash_Till_Rules::ORDER_META, str_repeat('a', 64));
        $order->save();
        $order->update_status('on-hold');
        // The window is closed: only confirm_till_cash() opens it.
        $r = $this->confirmer->confirm($this->staff, $order->get_id(), 'on-hold', EVC_Cash_Till_Rules::CHANNEL, null, true);
        $this->assertSame(EVC_Wc_Completion_Result::NOT_ATTESTED, $r->outcome);
        $this->assertSame('till_window_closed', $r->reason);
        wp_set_current_user($this->staff);
        wc_get_order($order->get_id())->update_status('completed');
        wp_set_current_user(0);
        $this->assertSame(array(), $this->rows($customer));
        // The owner list shows only signed orders.
        $this->assertSame(array(), $this->cash['page']->rows());
    }

    public function test_the_customer_cannot_activate_himself_and_a_disabled_till_account_cannot(): void {
        $customer = $this->customer();
        $this->assertSame('customer', $this->confirmer->confirm_till_cash($customer, $customer)->reason);
        $this->assertSame(array(), $this->orders($customer));
        update_user_meta($this->staff, EVC_Staff_Auth::DISABLED_META, '1');
        $r = $this->confirmer->confirm_till_cash($this->staff, $customer);
        $this->assertSame(EVC_Wc_Completion_Result::REFUSED, $r->outcome);
        $this->assertSame(array(), $this->orders($customer));
        $manager = $this->create_user_with_role('shop_manager');
        $this->assertSame(EVC_Wc_Completion_Result::REFUSED, $this->confirmer->confirm_till_cash($manager, $customer)->outcome);
        $this->assertSame(array(), $this->orders($customer));
    }

    public function test_the_activation_itself_refuses_a_customer_without_the_terms_and_any_non_customer(): void {
        $no_terms = $this->customer('Παπαδοπούλου', false);
        $r = $this->confirmer->confirm_till_cash($this->staff, $no_terms);
        $this->assertSame(EVC_Wc_Completion_Result::REFUSED, $r->outcome);
        $this->assertSame('terms_missing', $r->reason);
        $admin = $this->create_user_with_role('administrator');
        update_user_meta($admin, EVC_Cash_Till_Rules::TERMS_META, array('version' => EVC_Onboarding_Rules::TERMS_VERSION));
        $r = $this->confirmer->confirm_till_cash($this->staff, $admin);
        $this->assertSame('not_a_customer', $r->reason);
        $this->assertSame('customer_not_found', $this->confirmer->confirm_till_cash($this->staff, 999999)->reason);
        $this->assertSame(array(), $this->orders($no_terms));
        $this->assertSame(array(), $this->orders($admin));
    }

    // ---- reversal, owner list, thank-you text -------------------------------------------------------

    public function test_the_administrator_reverses_in_wordpress_and_the_card_freezes(): void {
        $this->setExpectedDeprecated('pmprommpu_addMembershipLevel');
        $customer = $this->customer();
        $this->assertSame('activated', $this->activate($this->prepared($customer))->get_data()['status']);
        $order = $this->orders($customer)[0];
        $member = $this->club()->fetch_one('SELECT member_public_id FROM evc_members WHERE wp_user_id = ?', array($customer))['member_public_id'];
        $clock = new EVC_Fixed_Clock(gmdate('Y-m-d\TH:i:s\Z', time() + 60));
        $token = $this->issue_qr($customer, new EVC_Fixed_Clock(gmdate('Y-m-d\TH:i:s\Z')));
        $before = $this->card($customer);
        $this->assertSame('active', $before['me']);
        $this->assertSame('active', $this->scan($clock, $token)->get_data()['status'], 'the card works before the reversal');

        $admin = $this->create_user_with_role('administrator');
        wp_set_current_user($admin);
        wc_get_order($order->get_id())->update_status('cancelled');
        wp_set_current_user(0);
        $c = $this->confirmer->last_result();
        $this->assertNotNull($c);
        $this->assertSame(EVC_Wc_Completion_Result::CORRECTED, $c->outcome, (string) $c->reason);
        $this->assertNotEmpty($this->club()->fetch_all('SELECT movement_id FROM evc_pay_corrections WHERE movement_id IN (SELECT movement_id FROM evc_pay_movements WHERE wp_user_id = ?)', array($customer)), 'the correction is recorded in the Club');

        $after = $this->card($customer);
        $this->assertNotSame('active', $after['me'], 'the member area no longer says active');
        $this->assertNotSame($before['qr'], $after['qr'], 'the card QR state changed');
        $scan = $this->scan($clock, $token);
        $this->assertSame(200, $scan->get_status());
        $this->assertSame('inactive', $scan->get_data()['status'], 'the till scan reads «not active»');
        $this->assertEnvelope($this->redeem($clock, $member), 409, 'membership_inactive');
    }

    public function test_an_expired_confirmation_gets_its_own_answer_and_creates_nothing(): void {
        $customer = $this->customer();
        $p = $this->prepared($customer);
        $secret = EVC_Cash_Till_Rules::derive_secret(wp_salt('auth'));
        $old = EVC_Cash_Till_Rules::make_token($secret, EVC_Staff_Session::session_ref($this->session_token()), $customer, time() - 1000);
        $r = $this->activate(array('ref' => $p['ref'], 'token' => $old));
        $this->assertSame(array('status' => 'token_expired'), $r->get_data());
        $this->assertSame(array(), $this->orders($customer));
        $this->assertSame(array(), get_option(EVC_Cash_Till_Audit::OPTION, array()), 'an expired confirmation is not an activation attempt');
        // A token of another customer is NOT «expired»: it is simply refused.
        $other = $this->customer();
        $foreign = EVC_Cash_Till_Rules::make_token($secret, EVC_Staff_Session::session_ref($this->session_token()), $other, time() - 1000);
        $this->assertSame('not_eligible', $this->activate(array('ref' => $p['ref'], 'token' => $foreign))->get_data()['status']);
    }

    public function test_the_surname_search_finds_the_newest_and_ignores_accents_and_case(): void {
        for ($i = 0; $i < 30; $i++) {
            $this->customer('Παπαδάκης');
        }
        $newest = $this->customer('Παπαδόπουλος');
        $this->assertGreaterThan(0, $newest);
        $r = $this->till(self::SEARCH, array('query' => 'Παπα'));
        $this->assertSame(200, $r->get_status());
        $rows = $r->get_data()['results'];
        $this->assertCount(5, $rows, 'never more than five');
        $this->assertSame('Μαρία Π.', $rows[0]['name']);
        foreach (array('Παπαδοπουλος', 'ΠΑΠΑΔΟΠΟΥΛΟΣ', 'παπαδόπουλος') as $typed) {
            $found = $this->till(self::SEARCH, array('query' => $typed))->get_data()['results'];
            $this->assertCount(1, $found, $typed);
            $prepared = $this->till(self::PREPARE, array('ref' => $found[0]['ref']))->get_data();
            $this->assertSame('ready', $prepared['status']);
        }
        $this->assertCount(0, $this->till(self::SEARCH, array('query' => 'πουλος'))->get_data()['results'], 'a prefix, never a part of the surname');
    }

    public function test_the_owner_list_flags_a_manager_followup_and_shows_greek_outcomes(): void {
        $this->setExpectedDeprecated('pmprommpu_addMembershipLevel');
        $customer = $this->customer();
        $this->assertSame('activated', $this->activate($this->prepared($customer))->get_data()['status']);
        $order = $this->orders($customer)[0];
        $rows = $this->cash['page']->rows();
        $this->assertSame('', $rows[0]['check'], 'a clean activation is not flagged');
        $o = wc_get_order($order->get_id());
        $o->update_meta_data(EVC_Cash_Till_Rules::FOLLOWUP_META, 'manager:order_changed');
        $o->save();
        $rows = $this->cash['page']->rows();
        $this->assertSame(EVC_Cash_Till_Copy::ADMIN_NEEDS_CHECK, $rows[0]['check']);
        $admin = $this->create_user_with_role('administrator');
        get_userdata($admin)->add_cap(EVC_Staff_Role::CAP_MANAGE);
        wp_set_current_user($admin);
        ob_start();
        $this->cash['page']->render();
        $html = (string) ob_get_clean();
        $this->assertStringContainsString(EVC_Cash_Till_Copy::ADMIN_NEEDS_CHECK, $html);
        $this->assertStringContainsString(EVC_Cash_Till_Copy::OUTCOME_ACTIVATED, $html);
        $this->assertStringNotContainsString('>activated<', $html, 'no raw English outcome code');
    }

    public function test_a_stale_pending_cash_order_is_flagged_for_the_owner(): void {
        $customer = $this->customer();
        // The order an interrupted run would leave behind: created by the path, signed, still pending.
        $order = wc_create_order(array('customer_id' => $customer, 'created_via' => EVC_Cash_Till_Rules::CREATED_VIA, 'status' => 'pending'));
        $order->add_product(wc_get_product(EVC_TEST_CLUB_PRODUCT), 1);
        $order->set_payment_method('bacs');
        $order->set_currency('EUR');
        $order->calculate_totals(false);
        $order->update_meta_data(EVC_Cash_Till_Rules::ORDER_META, EVC_Commerce_Source_Config::from_constants()->ref(EVC_Cash_Till_Rules::MARKER_NAMESPACE, $order->get_id() . ':' . $customer));
        $order->save();
        $rows = $this->cash['page']->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(EVC_Cash_Till_Copy::ADMIN_NEEDS_CHECK_STALE, $rows[0]['check']);
        // The customer is blocked by it (one open Club order) until it is cancelled or completed.
        $found = $this->till(self::SEARCH, array('query' => get_userdata($customer)->user_email))->get_data()['results'];
        $this->assertSame('open_order', $found[0]['state']);
        $order->update_status('cancelled');
        $found = $this->till(self::SEARCH, array('query' => get_userdata($customer)->user_email))->get_data()['results'];
        $this->assertSame('ready', $found[0]['state'], 'cancelling the orphan frees the customer');
    }

    public function test_a_hand_forged_cash_order_completed_by_a_manager_is_a_plain_order_confirmation(): void {
        $this->setExpectedDeprecated('pmprommpu_addMembershipLevel');
        $customer = $this->customer();
        $order = wc_create_order(array('customer_id' => $customer, 'created_via' => EVC_Cash_Till_Rules::CREATED_VIA));
        $order->add_product(wc_get_product(EVC_TEST_CLUB_PRODUCT), 1);
        $order->set_payment_method('bacs');
        $order->set_currency('EUR');
        $order->calculate_totals();
        $order->update_meta_data(EVC_Cash_Till_Rules::ORDER_META, str_repeat('a', 64));
        $order->save();
        $order->update_status('on-hold');
        $this->complete_as($this->create_user_with_role('shop_manager'), $order->get_id());
        $this->assertCount(1, $this->rows($customer), 'a shop manager can confirm a real payment');
        $kinds = array_column($this->club()->fetch_all('SELECT evidence_kind FROM evc_pay_movements WHERE wp_user_id = ?', array($customer)), 'evidence_kind');
        $this->assertSame(array(EVC_Payment_Evidence::KIND_WC_ORDER), $kinds, 'a forged marker never earns the cash evidence kind');
    }

    public function test_the_owner_list_shows_the_signed_cash_orders_read_only(): void {
        $this->setExpectedDeprecated('pmprommpu_addMembershipLevel');
        $customer = $this->customer();
        $this->assertSame('activated', $this->activate($this->prepared($customer))->get_data()['status']);
        $order = $this->orders($customer)[0];
        $admin = $this->create_user_with_role('administrator');
        get_userdata($admin)->add_cap(EVC_Staff_Role::CAP_MANAGE);
        wp_set_current_user($admin);
        ob_start();
        $this->cash['page']->render();
        $html = (string) ob_get_clean();
        $this->assertStringContainsString(EVC_Cash_Till_Copy::ADMIN_TITLE, $html);
        $this->assertStringContainsString('#' . $order->get_id(), $html);
        $this->assertStringContainsString(EVC_Cash_Till_Copy::ADMIN_REVERSAL, $html);
        $this->assertStringNotContainsString('<form', $html, 'read only');
        $this->assertStringNotContainsString('@example.org', $html, 'no e-mail on the page');
        $rows = $this->cash['page']->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('20,00 €', $rows[0]['amount']);
    }

    public function test_the_till_account_cannot_view_the_owner_list(): void {
        wp_set_current_user($this->staff);
        $this->assertFalse(EVC_Cash_Till_Admin_Page::may_view(wp_get_current_user()));
        $this->assertFalse(EVC_Cash_Till_Admin_Page::may_view(get_userdata($this->create_user_with_role('shop_manager'))));
    }

    public function test_the_order_received_text_for_a_bank_transfer_club_order(): void {
        $customer = $this->customer();
        $order = $this->bank_order($customer);
        $text = $this->cash['thankyou']->text_for($order->get_id(), $customer);
        $this->assertIsArray($text);
        $this->assertCount(3, $text['steps']);
        $this->assertStringContainsString('#' . $order->get_id(), $text['steps'][0]);
        $this->assertSame(EVC_Cash_Till_Copy::THANKYOU_CASH, $text['cash']);
        $this->assertNull($this->cash['thankyou']->text_for($order->get_id(), $this->customer()), 'only the owner of the order');
        $this->assertNull($this->cash['thankyou']->text_for($order->get_id(), 0));
        $this->assertNull($this->cash['thankyou']->text_for(0, $customer));
        ob_start();
        $this->cash['thankyou']->render($order->get_id());
        $this->assertSame('', (string) ob_get_clean(), 'nobody is signed in: nothing printed');
        wp_set_current_user($customer);
        ob_start();
        $this->cash['thankyou']->render($order->get_id());
        $html = (string) ob_get_clean();
        $this->assertStringContainsString(EVC_Cash_Till_Copy::THANKYOU_TITLE, $html);
        foreach (array('completed', 'cancelled', 'refunded', 'failed') as $status) {
            $order->set_status($status);
            $order->save();
            $this->assertNull($this->cash['thankyou']->text_for($order->get_id(), $customer), 'L6: no deposit text for a ' . $status . ' order');
        }
        $order->set_status('on-hold');
        $order->save();
        $this->assertIsArray($this->cash['thankyou']->text_for($order->get_id(), $customer));
    }

    public function test_the_till_status_reports_cash_only_while_it_is_ready(): void {
        $this->till(self::SEARCH, array('query' => 'Παπαδοπ'));
        $this->use_session($this->staff, $this->session_token(), null);
        $status = $this->rest('GET', '/evangelou-club/v1/session', null, $this->nonce());
        $this->assertSame(200, $status->get_status(), wp_json_encode($status->get_data()));
        $this->assertTrue($status->get_data()['features']['cash_till']);
    }

    public function test_the_join_route_offers_cash_and_creates_no_order(): void {
        $customer = $this->customer();
        $this->login_as($customer);
        $response = $this->rest('POST', '/' . EVC_Customer_Rest_Security::NAMESPACE_V1 . '/join/cash', array(), $this->nonce());
        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame(array('result' => 'ok', 'next' => 'cash'), $response->get_data());
        $this->assertSame(array(), $this->orders($customer), 'choosing cash creates no order');
    }
}
