<?php
/**
 * Mutation tests for the staff authorization layer, run against the REAL
 * WordPress integration suite. Each mutant applies ONE exact source edit and
 * runs the suite in the flag mode whose tests must catch it; the suite must
 * FAIL. Sources are restored in `finally` and verified by SHA-256.
 *
 * A mutant may name KILLER tests (6th element, "Class::method"; STAGE-03B.1): it
 * then counts as killed only if each of them FAILED AN ASSERTION in the JUnit
 * log, so a broken setup or an unrelated exception is reported as INVALID
 * instead of being counted as a kill (tests/mutation/lib-mutation-evidence.php).
 *
 * Usage (plugin dir, WordPress test DB env set): php tests/mutation/run-wp-mutations.php
 */
$root = dirname(__DIR__, 2);
// STAGE-03B.2: undo a mutant left behind by a KILLED earlier run before anything else.
require_once __DIR__ . '/lib-mutation-journal.php';
$evc_journal = evc_mutation_journal_path($root);
try {
    if (evc_mutation_journal_recover($evc_journal) === 'restored') {
        fwrite(STDERR, "Restored a source file left mutated by an interrupted run.\n");
    }
} catch (RuntimeException $e) {
    fwrite(STDERR, 'ABORT: ' . $e->getMessage() . "\n");
    exit(1);
}
require_once __DIR__ . '/lib-mutation-evidence.php';
$staff = 'includes/staff/';

$mutants = array(
    array('W1-capability-check-bypassed', 'enabled', $staff . 'class-evc-staff-auth.php',
        'if (!EVC_Staff_Role::is_restricted_staff_account($user) || ($capability !== null && !user_can($user, $capability))) {', 'if (false) {'),
    array('W2-own-nonce-check-removed', 'enabled', $staff . 'class-evc-staff-auth.php',
        "if (!is_string(\$nonce) || \$nonce === '' || !wp_verify_nonce(\$nonce, 'wp_rest')) {", 'if (false) {'),
    array('W3-flag-enabled-when-undefined', 'disabled', $staff . 'class-evc-staff-feature.php',
        'return defined(self::CONSTANT) && self::is_enabled_value(constant(self::CONSTANT));', 'return true;'),
    array('W4-flag-accepts-truthy-strings', 'enabled', $staff . 'class-evc-staff-feature.php',
        'return $value === true;', 'return (bool) $value;'),
    array('W5-absolute-expiry-ignored', 'enabled', $staff . 'class-evc-staff-session.php',
        'if ($now >= $login + self::ABSOLUTE_SECONDS || $now >= $expiration) {', 'if (false) {'),
    array('W6-inactivity-timeout-ignored', 'enabled', $staff . 'class-evc-staff-session.php',
        'if ($now - $last >= self::IDLE_SECONDS) {', 'if (false) {'),
    array('W7-disabled-account-accepted', 'enabled', $staff . 'class-evc-staff-auth.php',
        'if (self::is_disabled((int) $user->ID)) {', 'if (false) {'),
    array('W8-staff-id-from-client', 'enabled', $staff . 'class-evc-rest-redeem-controller.php',
        'get_current_user_id(),', "isset(\$body['staff_wp_user_id']) ? (int) \$body['staff_wp_user_id'] : get_current_user_id(),"),
    array('W9-unavailable-backend-gate-bypassed', 'enabled', $staff . 'class-evc-rest-redeem-controller.php',
        "            if (\$service === null) {\n                return EVC_Rest_Security::error_response('server_error', 503);\n            }\n", ''),
    array('W10-permission-callback-allows-all', 'enabled', $staff . 'class-evc-rest-redeem-controller.php',
        "    public function permission(WP_REST_Request \$request) {\n        return EVC_Staff_Auth::authorize(\$request, EVC_Staff_Role::CAP_REDEEM);",
        "    public function permission(WP_REST_Request \$request) {\n        return true;"),
    array('W11-activity-shared-across-sessions', 'enabled', $staff . 'class-evc-staff-session.php',
        "hash_hmac('sha256', 'evc-session-activity|' . \$token, wp_salt('auth'))", "hash_hmac('sha256', 'evc-session-activity|', wp_salt('auth'))"),
    array('W12-path-member-overridable-by-body', 'enabled', $staff . 'class-evc-rest-redeem-controller.php',
        "isset(\$url['member_id']) ? (string) \$url['member_id'] : '',", "(string) \$request->get_param('member_id'),"),
    array('W13-login-throttle-disabled', 'enabled', $staff . 'class-evc-login-throttle.php',
        'if (self::is_locked((int) $staff->ID, self::client_ip(), time())) {', 'if (false) {'),
    array('W14-session-check-skipped', 'enabled', $staff . 'class-evc-staff-auth.php',
        'if (EVC_Staff_Session::verify_current((int) $user->ID, null, $touch) !== EVC_Staff_Session::OK) {', 'if (false) {'),
    // Task 1C-C.R1: exclusive least-privilege account policy + safe disable targets.
    array('W15-authorize-uses-lifecycle-role-check', 'enabled', $staff . 'class-evc-staff-auth.php',
        'if (!EVC_Staff_Role::is_restricted_staff_account($user) || ($capability !== null && !user_can($user, $capability))) {',
        'if (!EVC_Staff_Role::has_staff_role($user) || ($capability !== null && !user_can($user, $capability))) {'),
    array('W16-extra-role-guard-removed', 'enabled', $staff . 'class-evc-staff-role.php',
        'if (array_values((array) $user->roles) !== array(self::ROLE)) {', 'if (false) {'),
    array('W17-direct-capability-guard-removed', 'enabled', $staff . 'class-evc-staff-role.php',
        'if ((array) $user->caps !== array(self::ROLE => true)) {', 'if (false) {'),
    array('W18-capability-allowlist-removed', 'enabled', $staff . 'class-evc-staff-role.php',
        'if ($granted && !in_array((string) $cap, $allowed, true)) {', 'if (false) {'),
    array('W19-dynamic-privilege-probe-removed', 'enabled', $staff . 'class-evc-staff-role.php',
        'if (user_can($user, $cap)) {', 'if (false) {'),
    array('W20-disable-target-validation-removed', 'enabled', $staff . 'class-evc-staff-auth.php',
        'if (!($target instanceof WP_User) || !EVC_Staff_Role::has_staff_role($target)) {', 'if (false) {'),
    array('W21-disable-target-accepts-any-user', 'enabled', $staff . 'class-evc-staff-auth.php',
        'if (!($target instanceof WP_User) || !EVC_Staff_Role::has_staff_role($target)) {', 'if (!($target instanceof WP_User)) {'),
    array('W22-throttle-limited-to-strict-accounts', 'enabled', $staff . 'class-evc-login-throttle.php',
        'return EVC_Staff_Role::has_staff_role($user) ? $user : null;', 'return EVC_Staff_Role::is_restricted_staff_account($user) ? $user : null;'),
    // Task 1C-D: protected /club-admin/ shell, assets and session endpoints.
    array('W23-shell-feature-gate-removed', 'disabled', $staff . 'class-evc-staff-shell.php',
        "if (!EVC_Staff_Feature::enabled()) {\n            return self::error_page(404", "if (false) {\n            return self::error_page(404"),
    array('W24-shell-account-check-skipped', 'enabled', $staff . 'class-evc-staff-shell.php',
        '$error = EVC_Staff_Auth::check_account($user, null, true);', '$error = null;'),
    array('W25-shell-anonymous-not-redirected', 'enabled', $staff . 'class-evc-staff-shell.php',
        'if (!$user->exists()) {', 'if (false) {'),
    array('W26-nonce-leaked-on-denied-pages', 'enabled', $staff . 'class-evc-staff-shell.php',
        "'<title>Ευαγγέλου Club</title></head><body><p>'", "'<title>Ευαγγέλου Club</title></head><body><p>' . wp_create_nonce('wp_rest')"),
    array('W27-status-endpoint-extends-inactivity', 'enabled', $staff . 'class-evc-staff-auth.php',
        'return self::authorize_rest($request, null, false);', 'return self::authorize_rest($request, null, true);'),
    array('W28-asset-name-validation-removed', 'enabled', $staff . 'class-evc-staff-assets.php',
        'if (!is_string($relative) || !preg_match(self::ASSET_PATTERN, $relative)) {', 'if (!is_string($relative)) {'),
    array('W29-asset-existence-check-removed', 'enabled', $staff . 'class-evc-staff-assets.php',
        'if ($real === false || $base === false || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) {', 'if (false) {'),
    array('W30-session-end-leaves-session-alive', 'enabled', $staff . 'class-evc-rest-session-controller.php',
        "        EVC_Staff_Session::revoke_current();\n", ''),
    array('W31-rewrite-flushed-on-every-request', 'enabled', $staff . 'class-evc-staff-shell.php',
        "        if (\$current === \$state) {\n            return;\n        }\n", ''),
    // UI-04H v2 boundary WordPress adapter (inactive in production; exercised by the test-only harness).
    array('W32-v2-output-shaping-params-not-read', 'enabled', 'includes/staff/class-evc-rest-v2-security.php',
        "'transport_params' => count(array_intersect(array_keys(\$query), EVC_Rest_V2_Envelope_Policy::TRANSPORT_PARAMS)) > 0,",
        "'transport_params' => false,"),
    array('W33-v2-envelope-decision-not-applied', 'enabled', 'includes/staff/class-evc-rest-v2-security.php',
        "            \$response = EVC_Rest_Security::error_response(\$decision['code'], \$decision['status']);\n",
        ""),
    array('W34-v2-any-response-treated-as-sealed', 'enabled', 'includes/staff/class-evc-rest-v2-security.php',
        "\$sealed = \$response instanceof EVC_Rest_V2_Domain_Response ? \$response->evc_seal() : null;",
        "\$sealed = \$response instanceof EVC_Rest_V2_Domain_Response ? \$response->evc_seal() : (is_array(\$response->get_data()) && \$response->get_matched_route() ? array('route_id' => (string) (EVC_Rest_V2_Routes::designated(\$response->get_matched_route(), \$request->get_method())['id'] ?? ''), 'surface' => (string) (EVC_Rest_V2_Routes::designated(\$response->get_matched_route(), \$request->get_method())['surface'] ?? ''), 'body' => \$response->get_data(), 'status' => (int) \$response->get_status()) : null);"),
    array('W35-domain-response-accepts-any-body', 'enabled', 'includes/staff/class-evc-rest-v2-security.php',
        "        if (\$route === null || !EVC_Contract_Envelope_Rule::is_domain_body_for(\$route['surface'], \$body)) {",
        "        if (\$route === null) {"),
    // STAGE-01 customer surface (mode "customer": customer flag ON, staff flag OFF).
    array('W36-customer-account-check-skipped', 'customer', 'includes/customer/class-evc-customer-auth.php',
        "        \$error = self::check_customer(\$user);", "        \$error = null;"),
    array('W37-customer-nonce-check-removed', 'customer', 'includes/customer/class-evc-customer-auth.php',
        "if (!is_string(\$nonce) || \$nonce === '' || !wp_verify_nonce(\$nonce, 'wp_rest')) {", "if (false) {"),
    array('W38-me-user-taken-from-request', 'customer', 'includes/customer/class-evc-rest-me-controller.php',
        "\$entitlement = \$this->adapter->entitlement_for((int) \$user->ID, \$at);", "\$entitlement = \$this->adapter->entitlement_for((int) (\$request->get_param('user_id') ?: \$user->ID), \$at);"),
    array('W39-unavailable-source-grants-membership', 'customer', 'includes/customer/class-evc-unavailable-membership-adapter.php',
        "        throw new EVC_Membership_Source_Exception('Membership source not configured.');", "        return new EVC_Entitlement(EVC_Entitlement::STATUS_ACTIVE, true, \$at_utc->modify('+1 month'), null, 'pmpro');"),
    array('W40-customer-flag-accepts-truthy-values', 'customer', 'includes/customer/class-evc-customer-feature.php',
        "        return \$value === true;", "        return (bool) \$value;"),
    array('W41-member-page-account-check-skipped', 'customer', 'includes/customer/class-evc-customer-shell.php',
        "        if (EVC_Customer_Auth::check_customer(\$user) instanceof WP_Error) {", "        if (false) {"),
    array('W42-member-page-flag-gate-removed', 'disabled', 'includes/customer/class-evc-customer-shell.php',
        "        if (!EVC_Customer_Feature::enabled()) {\n            return self::error_page(404", "        if (false) {\n            return self::error_page(404"),
    array('W43-privileged-capabilities-accepted', 'customer', 'includes/customer/class-evc-customer-auth.php',
        "            if (user_can(\$user, \$capability)) {", "            if (false) {"),
    // STAGE-02 real commerce source (mode "commerce": REAL WooCommerce 11.2.1 + PMPro 3.8.9 + PMPro
    // WooCommerce 1.11 from EVC_TEST_COMMERCE_PLUGINS; customer flag ON). Run with --mode=commerce.
    // STAGE-03: the customer bound now lives in the (HPOS) SQL; a broken bound must surface as a conflict.
    array('C1-other-customers-orders-counted', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "' o ON o.id = oi.order_id AND o.customer_id = %d';", "' o ON o.id = oi.order_id AND %d > 0';"),
    array('C2-non-bank-transfer-order-accepted', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "            return 'club_order_not_bank_transfer';", "            return null;"),
    array('C3-unknown-order-status-guessed', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "            return 'club_order_unknown_status';", "            return null;"),
    array('C4-processing-not-awaiting', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "    const PENDING_STATUSES = array('pending', 'on-hold', 'processing');", "    const PENDING_STATUSES = array('pending', 'on-hold');"),
    array('C5-on-hold-ignored-like-completed', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "    const NOT_EVIDENCE_STATUSES = array('completed');", "    const NOT_EVIDENCE_STATUSES = array('completed', 'on-hold');"),
    array('C6-site-timezone-assumed', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "        \$timezone = (string) get_option('timezone_string', '');", "        \$timezone = 'Europe/Athens';"),
    array('C7-second-product-granting-the-level-accepted', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "                    \$c[] = 'club_level_granted_by_another_product';", ""),
    array('C8-not-sold-individually-accepted', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "            \$c[] = 'club_product_not_sold_individually';", ""),
    array('C9-recurring-level-accepted', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "            \$c[] = 'club_level_has_recurring_billing';", ""),
    array('C10-autocomplete-accepted', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        "            \$c[] = 'club_product_autocompletes_orders';", ""),
    array('C11-source-config-coerces-types', 'commerce', 'includes/customer/class-evc-commerce-source-config.php',
        "        if (!is_int(\$level_id) || \$level_id < 1 || !is_int(\$product_id) || \$product_id < 1) {",
        "        if ((int) \$level_id < 1 || (int) \$product_id < 1) {"),
    // STAGE-03B.1: must be caught by the wiring ASSERTIONS, not by an "unavailable" exception elsewhere.
    array('C12-configured-source-not-used', 'commerce', 'includes/customer/class-evc-customer-plugin.php',
        "        if (\$config === null) {", "        if (true) {",
        array('CommerceMembershipSourceTest::test_configured_constants_select_the_real_source', 'CommerceMembershipSourceTest::test_configured_source_is_the_one_answering_me')),
    // STAGE-03 trusted BACS confirmation boundary and provenance read adapter.
    array('BC1-capability-not-required', 'commerce', 'includes/customer/class-evc-bacs-payment-confirmation.php',
        "!user_can(\$actor, self::CAPABILITY) || ", ""),
    array('BC2-shared-staff-account-accepted', 'commerce', 'includes/customer/class-evc-bacs-payment-confirmation.php',
        " || EVC_Staff_Role::has_staff_role(\$actor)) {", ") {"),
    array('BC3-own-order-accepted', 'commerce', 'includes/customer/class-evc-bacs-payment-confirmation.php',
        "        if (\$customer_id === \$actor_user_id) {", "        if (false) {"),
    array('BC4-order-status-not-required', 'commerce', 'includes/customer/class-evc-bacs-payment-confirmation.php',
        "        if ((string) \$order->get_status() !== 'completed') {", "        if (false) {"),
    array('BC5-movement-identified-by-order-not-transfer', 'commerce', 'includes/customer/class-evc-bacs-payment-confirmation.php',
        "\$movement_id = \$this->config->ref('bacs_transfer', \$reference);", "\$movement_id = \$this->config->ref('bacs_transfer', (string) \$order->get_id());"),
    array('BC6-retry-uses-a-new-instant', 'commerce', 'includes/customer/class-evc-bacs-payment-confirmation.php',
        "\$existing !== null ? \$existing->verified_at_utc() : \$this->whole_second_now(),", "\$this->whole_second_now(),"),
    array('BC7-statement-amount-not-checked', 'commerce', 'includes/customer/class-evc-bacs-payment-confirmation.php',
        "        if ((\$input['amount_minor'] ?? null) !== self::AMOUNT_MINOR || (\$input['currency'] ?? null) !== EVC_Commerce_Source_Config::CURRENCY) {", "        if (false) {"),
    array('BC8-value-date-window-not-checked', 'commerce', 'includes/customer/class-evc-bacs-payment-confirmation.php',
        "|| \$received_on < \$created->setTimezone(\$zone)->format('Y-m-d') || \$received_on > \$today) {", ") {"),
    array('RA1-recorded-refund-ignored', 'commerce', 'includes/customer/class-evc-store-club-payment-provenance.php',
        "        if (\$history === array()) {\n            return EVC_Pmpro_Payment_Fact::STATUS_CONFIRMED;", "        if (true) {\n            return EVC_Pmpro_Payment_Fact::STATUS_CONFIRMED;"),
    // STAGE-03B.2: order-meta intent store, member lock, read-only recovery inspector.
    array('IS1-duplicate-intent-rows-accepted', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        '            if (count($rows) > 1) {', '            if (false) {'),
    array('IS2-second-reference-replaces-first-intent', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        ": new EVC_Bacs_Intent_Write(EVC_Bacs_Intent_Write::CONFLICT, 'different_intent_stored');", ': $this->write($lock, $intent->order_id(), $intent, $current->raw);'),
    array('IS3-unverifiable-intent-overwritten', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        "            return new EVC_Bacs_Intent_Write(EVC_Bacs_Intent_Write::CONFLICT, 'stored_intent_invalid:' . \$current->reason);", '            return $this->write($lock, $intent->order_id(), $intent, null);'),
    array('IS4-create-without-member-lock', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        '        if ($lock->wp_user_id() !== $intent->customer_id() || !$lock->is_held()) {', '        if (false) {'),
    array('IS5-transition-without-member-lock', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        '        if ($lock->wp_user_id() !== $expected->customer_id() || !$lock->is_held()) {', '        if (false) {'),
    array('IS6-transition-without-compare-and-set', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        '        if ($current->outcome !== EVC_Bacs_Intent_Read::VALID || $current->raw !== $this->codec->encode($expected)) {', '        if ($current->outcome !== EVC_Bacs_Intent_Read::VALID) {'),
    array('IS7-write-reported-without-read-back', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        '        if ($after->outcome === EVC_Bacs_Intent_Read::VALID && $after->raw === $value) {', '        if (true) {'),
    array('IS8-failed-meta-read-taken-as-missing', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        "        if (\$wpdb->last_error !== '') {\n            throw new RuntimeException('Order metadata could not be read.');", "        if (false) {\n            throw new RuntimeException('Order metadata could not be read.');"),
    array('IS9-cached-meta-trusted', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        '        $order->read_meta_data(true);', '        $order->read_meta_data(false);'),
    array('IS10-unknown-write-reported-as-failed', 'commerce', 'includes/customer/class-evc-wc-bacs-intent-store.php',
        "        return new EVC_Bacs_Intent_Write(EVC_Bacs_Intent_Write::OUTCOME_UNKNOWN, \$after->outcome === EVC_Bacs_Intent_Read::UNAVAILABLE ? 'read_back_failed' : 'unexpected_value_after_write');", "        return new EVC_Bacs_Intent_Write(EVC_Bacs_Intent_Write::WRITE_FAILED, 'not_persisted');"),
    array('IL1-busy-lock-reported-as-acquired', 'commerce', 'includes/customer/class-evc-member-lock.php',
        "        if (\$db->last_error !== '' || (string) \$got !== '1') {", "        if (\$db->last_error !== '') {"),
    array('IL2-lock-ownership-assumed', 'commerce', 'includes/customer/class-evc-member-lock.php',
        "            && \$row['owner'] !== null && (string) \$row['owner'] === (string) \$row['me'] && (string) \$row['me'] === \$this->connection_id;", '            && true;'),
    array('IL3-release-does-not-release', 'commerce', 'includes/customer/class-evc-member-lock.php',
        "        \$result = \$this->db->get_var(\$this->db->prepare('SELECT RELEASE_LOCK(%s)', \$this->name));", "        \$result = '1';"),
    array('II1-shared-staff-account-may-recover', 'commerce', 'includes/customer/class-evc-bacs-recovery-inspector.php',
        '            && !EVC_Staff_Role::has_staff_role($actor);', '            ;'),
    array('II2-recovery-ignores-recorded-movement', 'commerce', 'includes/customer/class-evc-bacs-recovery-inspector.php',
        '                $movement = $this->store->movement($i->movement_id());', '                $movement = null;'),
    // STAGE-03B.3a: internal issued -> recorded finalization.
    array('BF1-attestation-not-bound-to-intent', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        '        if (!hash_equals($intent->movement_id(), $attested_movement)) {', '        if (false) {'),
    array('BF2-money-after-confirmation-accepted', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        ' || $received_on > $today || $received_on > $confirmed) {', ' || $received_on > $today) {'),
    array('BF3-finalizer-actor-check-removed', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        '        if (!$actor instanceof WP_User || !user_can($actor, EVC_Bacs_Payment_Confirmation::CAPABILITY) || EVC_Staff_Role::has_staff_role($actor)) {', '        if (!$actor instanceof WP_User) {'),
    array('BF4-attested-amount-not-checked', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        "        if ((\$attestation['amount_minor'] ?? null) !== EVC_Bacs_Payment_Confirmation::AMOUNT_MINOR || (\$attestation['currency'] ?? null) !== EVC_Commerce_Source_Config::CURRENCY) {", '        if (false) {'),
    array('BF5-recorded-without-expected-period', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        '        $outcome = $this->recorder->record_expecting($movement, $intent->as_plan());', '        $outcome = $this->recorder->record($movement);'),
    array('BF6-unknown-commit-not-read-back', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        '        $period = $this->recorded_exactly($movement, $intent);', '        $period = $outcome->period();'),
    array('BF7-lock-not-rechecked-before-recording', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        "        if (!\$lock->is_held()) {\n            return new EVC_Bacs_Finalization_Result(EVC_Bacs_Finalization_Result::UNAVAILABLE, 'lock_lost');\n        }\n        \$movement = \$this->movement_for(\$intent);", '        $movement = $this->movement_for($intent);'),
    // BF8 (issued-only guard removed) dropped as EQUIVALENT: a record_movement decision already implies an
    // issued intent whose row equals the decision's row (EVC_Bacs_Recovery_Policy, RP16), and the remaining
    // row-ref clause still refuses every other step. The guard stays as defense in depth.
    array('BF9-recorded-payment-intent-left-behind', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        '            return $this->finish_intent($lock, $intent, $facts->recorded_period, EVC_Bacs_Finalization_Result::ALREADY_RECORDED);', '            return new EVC_Bacs_Finalization_Result(EVC_Bacs_Finalization_Result::ALREADY_RECORDED, null, $facts->recorded_period, true);'),
    array('BF10-failed-intent-transition-reported-done', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        '        $done = in_array($write->outcome, array(EVC_Bacs_Intent_Write::WRITTEN, EVC_Bacs_Intent_Write::ALREADY), true);', '        $done = true;'),
    array('BF11-blocking-decision-ignored', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        "        if (\$decision->outcome !== EVC_Bacs_Recovery_Decision::RESUME) {\n            return self::from_decision(\$decision);\n        }\n", ''),
    array('BF12-read-back-ignores-signed-period', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        ' || !$intent->as_plan()->matches_recorded($period)', ''),
    // STAGE-03B.3b: issuance orchestrator (Option 2) and its request-scoped guard. Named killers (C12 rule):
    // each must FAIL AN ASSERTION, not error. Not added (documented in memory.md): dropping the start
    // date's single quotes (EQUIVALENT: pmpro_changeMembershipLevel strips single quotes anyway) and
    // PRIORITY = 10, which is NOT equivalent: at 10 the guard still runs after the add-on's extension
    // only because it is registered later (registration order), and it would run BEFORE any third-party
    // callback at 11-999 instead of after it; not killable with the shipped callbacks alone (a later
    // date change would still be caught by the fresh re-read, i.e. fail closed as issuance_mismatch).
    array('IG1-deactivate-filter-unscoped', 'commerce', 'includes/customer/class-evc-bacs-issuance-guard.php',
        '        if ($this->armed && $this->matched && $this->changing === array($this->user_id, $this->level_id)) {', '        if ($this->armed) {',
        array('BacsIssuerTest::test_the_guard_keeps_the_paid_row_only_for_the_armed_change')),
    array('IG2-deactivate-filter-left-on', 'commerce', 'includes/customer/class-evc-bacs-issuance-guard.php',
        "        remove_filter('pmpro_deactivate_old_levels', array(\$this, 'deactivate_old_levels'), self::PRIORITY);\n", '',
        array('BacsIssuerTest::test_disarming_removes_every_guard_callback')),
    array('IG3-customer-match-removed', 'commerce', 'includes/customer/class-evc-bacs-issuance-guard.php',
        '            || (int) $level[\'user_id\'] !== $this->user_id || (int) $level[\'membership_id\'] !== $this->level_id) {', '            || (int) $level[\'membership_id\'] !== $this->level_id) {',
        array('BacsIssuerTest::test_the_guard_changes_dates_only_for_the_armed_customer_and_level')),
    array('IG4-level-match-removed', 'commerce', 'includes/customer/class-evc-bacs-issuance-guard.php',
        '            || (int) $level[\'user_id\'] !== $this->user_id || (int) $level[\'membership_id\'] !== $this->level_id) {', '            || (int) $level[\'user_id\'] !== $this->user_id) {',
        array('BacsIssuerTest::test_the_guard_changes_dates_only_for_the_armed_customer_and_level')),
    array('IG5-priority-before-add-on-extension', 'commerce', 'includes/customer/class-evc-bacs-issuance-guard.php',
        '    const PRIORITY = 1000;', '    const PRIORITY = 9;',
        array('BacsIssuerTest::test_early_renewal_keeps_the_paid_row_active_until_the_new_row_exists')),
    array('IG6-start-quoted-with-wrong-quote', 'commerce', 'includes/customer/class-evc-bacs-issuance-guard.php',
        "        \$level['startdate'] = \"'\" . \$this->startdate . \"'\";", "        \$level['startdate'] = '\"' . \$this->startdate . '\"';",
        array('BacsIssuerTest::test_initial_purchase_is_issued_with_the_exact_athens_period_and_recorded')),
    array('IB1-guard-not-disarmed', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "        } finally {\n            \$this->guard->disarm();\n        }", "        } finally {\n        }",
        array('BacsIssuerTest::test_the_guard_is_disarmed_even_when_completion_throws')),
    array('IB2-issued-before-read-back', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "                \$stop = \$this->armed(\$lock, \$intent, \$order_id, function () use (\$order_id) {\n                    \$current = wc_get_order(\$order_id);\n                    if (\$current instanceof WC_Order) {\n                        \$current->update_status('completed');\n                    }\n                }, \$unguarded);\n                if (\$stop !== null) {\n                    return \$stop;\n                }\n",
        "                \$stop = \$this->armed(\$lock, \$intent, \$order_id, function () use (\$order_id) {\n                    \$current = wc_get_order(\$order_id);\n                    if (\$current instanceof WC_Order) {\n                        \$current->update_status('completed');\n                    }\n                }, \$unguarded);\n                if (\$stop !== null) {\n                    return \$stop;\n                }\n                global \$wpdb;\n                \$newest = \$wpdb->get_var(\$wpdb->prepare(\"SELECT MAX(id) FROM {\$wpdb->pmpro_memberships_users} WHERE user_id = %d AND status = 'active'\", \$intent->customer_id()));\n                \$this->intents->transition(\$lock, \$intent, \$intent->issued(\$this->config->ref('pmpro_membership_row', (string) \$newest)));\n",
        array('BacsIssuerTest::test_a_mismatching_issuance_is_never_confirmed')),
    array('IB3-lock-released-before-finalization', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        '                $done = $this->finalizer->finalize_holding(', "                \$lock->release();\n                \$done = \$this->finalizer->finalize_holding(",
        array('BacsIssuerTest::test_the_member_lock_is_held_through_the_club_commit')),
    array('IB4-reissue-without-guard', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "                \$stop = \$this->armed(\$lock, \$intent, \$order_id, function () use (\$order_id) {\n                    // Called directly (no WooCommerce status change): name the order ourselves.\n                    \$this->guard->completing(\$order_id);\n                    pmprowoo_add_membership_from_order(\$order_id);\n                }, \$unguarded);",
        "                pmprowoo_add_membership_from_order(\$order_id);\n                \$stop = null;",
        array('BacsIssuerTest::test_a_failed_pmpro_insert_keeps_the_paid_membership_and_the_resume_reissues')),
    array('IB5-level-group-not-checked', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "        return \$allow !== null && (int) \$allow === 0 && (int) \$others > 0 ? 'club_level_group_not_exclusive' : null;", '        return null;',
        array('BacsIssuerTest::test_the_club_level_must_not_share_a_single_selection_level_group')),
    array('IB6-unrepresentable-period-planned', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "        if (EVC_Pmpro_Local_Time::exact(\$run_start, EVC_Membership_Calendar::LATEST) === null\n            || EVC_Pmpro_Local_Time::exact(\$plan->end_utc(), EVC_Membership_Calendar::EARLIEST) === null) {",
        '        if (false) {',
        array('BacsIssuerTest::test_a_confirmation_in_the_repeated_autumn_hour_is_refused_before_anything_is_written')),
    array('IB7-second-issuance-in-one-request', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        '                && $intent->state() === EVC_Bacs_Intent::STATE_PLANNED && !$acted) {', '                && $intent->state() === EVC_Bacs_Intent::STATE_PLANNED) {',
        array('BacsIssuerTest::test_a_failed_pmpro_insert_keeps_the_paid_membership_and_the_resume_reissues')),
    array('IB8-attestation-not-bound-on-resume', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        '            if (!hash_equals($intent->movement_id(), $attested_movement)) {', '            if (false) {',
        array('BacsIssuerTest::test_the_attestation_must_be_valid_and_match_the_attempt')),
    array('IB9-paid-row-dates-not-checked', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "                || EVC_Pmpro_Local_Time::instant(\$row->enddate_local, EVC_Membership_Calendar::EARLIEST) != \$plan->start_utc()) {", '                ) {',
        array('BacsIssuerTest::test_an_early_renewal_needs_the_paid_row_exactly_as_recorded')),
    // STAGE-03B.3b review fixes (M1, M2, L1, L2 and the test gaps), each with named killers.
    array('IG7-guard-not-scoped-to-order', 'commerce', 'includes/customer/class-evc-bacs-issuance-guard.php',
        '        if (!$this->armed || $this->current_order_id !== $this->order_id || !is_array($level)', '        if (!$this->armed || !is_array($level)',
        array('BacsIssuerTest::test_the_guard_changes_dates_only_while_the_armed_order_is_processed', 'BacsIssuerTest::test_a_second_club_order_completed_in_the_same_request_never_gets_the_planned_dates')),
    array('IG8-order-recorded-after-add-on', 'commerce', 'includes/customer/class-evc-bacs-issuance-guard.php',
        '    const ORDER_PRIORITY = 1;', '    const ORDER_PRIORITY = 11;',
        array('BacsIssuerTest::test_initial_purchase_is_issued_with_the_exact_athens_period_and_recorded', 'BacsIssuerTest::test_disarming_removes_every_guard_callback')),
    array('IG9-no-shutdown-disarm', 'commerce', 'includes/customer/class-evc-bacs-issuance-guard.php',
        "        add_action('shutdown', array(\$this, 'disarm'), self::SHUTDOWN_PRIORITY, 0);\n", '',
        array('BacsIssuerTest::test_disarming_removes_every_guard_callback')),
    array('IB10-environment-not-checked-in-preflight', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "        \$environment = self::environment_problem(\$config);\n        if (\$environment !== null) {\n            return \$environment;\n        }\n", '',
        array('BacsIssuerTest::test_nothing_is_written_unless_the_commerce_environment_is_the_pinned_one')),
    array('IB11-environment-not-rechecked-before-arming', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "        \$environment = self::environment_problem(\$this->config);\n        if (\$environment !== null) {\n            return new EVC_Bacs_Issuance_Result(EVC_Bacs_Issuance_Result::MANAGER_REQUIRED, \$environment);\n        }\n", '',
        array('BacsIssuerTest::test_the_commerce_environment_is_checked_again_immediately_before_issuing')),
    array('IB12-applied-count-ignored', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        '        $unguarded = $this->guard->applied() !== 1;', '        $unguarded = false;',
        array('BacsIssuerTest::test_an_issuance_not_replaced_exactly_once_is_never_confirmed')),
    array('IB13-reissue-order-not-named', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "                    \$this->guard->completing(\$order_id);\n", '',
        array('BacsIssuerTest::test_a_failed_pmpro_insert_keeps_the_paid_membership_and_the_resume_reissues')),
    array('IB14-lock-customer-not-checked-before-arming', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        '        if ($lock->wp_user_id() !== $intent->customer_id()) {', '        if (false) {',
        array('BacsIssuerTest::test_the_lock_must_be_this_customers_and_held_before_arming')),
    array('IB15-lock-not-rechecked-before-arming', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "        if (!\$lock->is_held()) {\n            return new EVC_Bacs_Issuance_Result(EVC_Bacs_Issuance_Result::UNAVAILABLE, 'lock_lost');\n        }\n        \$start", '        $start',
        array('BacsIssuerTest::test_the_lock_must_be_this_customers_and_held_before_arming')),
    array('IB16-lock-not-rechecked-per-step', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "            if (!\$lock->is_held()) {\n                return new EVC_Bacs_Issuance_Result(EVC_Bacs_Issuance_Result::UNAVAILABLE, 'lock_lost');", "            if (false) {\n                return new EVC_Bacs_Issuance_Result(EVC_Bacs_Issuance_Result::UNAVAILABLE, 'lock_lost');",
        array('BacsIssuerTest::test_a_lock_lost_during_the_request_stops_before_the_next_step')),
    array('IB17-unexpected-error-escapes', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "            \$this->guard->disarm();\n            \$result = new EVC_Bacs_Issuance_Result(EVC_Bacs_Issuance_Result::UNAVAILABLE, 'unexpected_error');", '            throw $e;',
        array('BacsIssuerTest::test_an_unexpected_error_fails_closed_and_is_audited_without_details')),
    array('IB18-site-timezone-not-checked', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "        if ((string) get_option('timezone_string', '') !== EVC_Membership_Calendar::ZONE) {\n            return 'site_timezone_not_athens';", "        if (false) {\n            return 'site_timezone_not_athens';",
        array('BacsIssuerTest::test_the_site_must_run_on_athens_time')),
    array('IB19-level-group-read-error-ignored', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "        if (\$wpdb->last_error !== '') {\n            return 'level_group_unreadable';\n        }\n        if (\$group === null) {", "        if (\$group === null) {",
        array('BacsIssuerTest::test_an_unreadable_level_group_stops_before_anything_is_written')),
    // STAGE-03D: WooCommerce «Completed» in the admin by shop staff = payment confirmation (named killers, C12 rule).
    // Actor and channel checks, add-on withholding and put-back, environment gate, tripwire, lock, idempotency, refund
    // correction, re-completion, exceptions and claims, recovery, constant gate, cron, reader checks, issuer `processing`.
    array('WC1-nobody-attests', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            return \'no_user\'; // REST API keys, cron, automation',
        '            return null;',
        array('WcCompletionTest::test_completion_by_nobody_the_customer_the_club_account_or_without_capability_is_not_a_confirmation')),
    array('WC2-customer-attests-own-order', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            return \'customer\';',
        '            return null;',
        array('WcCompletionTest::test_completion_by_nobody_the_customer_the_club_account_or_without_capability_is_not_a_confirmation')),
    array('WC3-shared-club-account-attests', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            return \'club_staff_account\';',
        '            return null;',
        array('WcCompletionTest::test_completion_by_nobody_the_customer_the_club_account_or_without_capability_is_not_a_confirmation')),
    array('WC4-capability-not-required', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            return \'no_capability\';',
        '            return null;',
        array('WcCompletionTest::test_completion_by_nobody_the_customer_the_club_account_or_without_capability_is_not_a_confirmation')),
    array('WC5-add-on-not-withheld', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $this->hold_add_on($order_id);
            $from =',
        '            $from =',
        array('WcCompletionTest::test_the_add_on_is_withheld_for_a_club_order_and_put_back_for_the_next_one', 'WcCompletionTest::test_a_refused_completion_leaves_nothing_behind_and_a_corrected_order_is_confirmed_later', 'WcCompletionTest::test_initial_purchase_completed_by_shop_staff_is_recorded_with_the_exact_athens_period')),
    array('WC6-add-on-never-put-back', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            add_action(self::ADDON_HOOK, self::ADDON_FUNCTION, self::ADDON_PRIORITY, 1);',
        '            // never put back',
        array('WcCompletionTest::test_the_add_on_is_withheld_for_a_club_order_and_put_back_for_the_next_one')),
    array('WC7-add-on-put-back-before-its-priority', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '    const AFTER_ADDON_PRIORITY = 11;',
        '    const AFTER_ADDON_PRIORITY = 9;',
        array('WcCompletionTest::test_the_add_on_is_withheld_for_a_club_order_and_put_back_for_the_next_one', 'WcCompletionTest::test_initial_purchase_completed_by_shop_staff_is_recorded_with_the_exact_athens_period')),
    array('WC8-nothing-restored-at-shutdown', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        foreach (array_keys($this->held) as $order_id) {
            $this->release_add_on((int) $order_id);
        }',
        '',
        array('WcCompletionTest::test_the_add_on_is_put_back_at_shutdown_even_when_nothing_after_it_ran')),
    array('WC9-withheld-counter-not-counted', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $this->withheld++; // counted for Club-product orders only',
        '',
        array('WcCompletionTest::test_the_add_on_is_withheld_for_a_club_order_and_put_back_for_the_next_one')),
    array('WC10-runs-without-the-members-lock', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        $lock = EVC_Member_Lock::acquire($this->db, $customer_id, $this->lock_wait);',
        '        $lock = EVC_Member_Lock::acquire($this->db, $customer_id, $this->lock_wait) ?? EVC_Member_Lock::acquire($this->db, $customer_id + 1000000, 0);',
        array('WcCompletionTest::test_a_busy_member_lock_defers_and_the_recovery_finishes_it')),
    array('WC11-recorded-payment-not-recognised', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $done = $decision->outcome === EVC_Bacs_Recovery_Decision::ALREADY_COMPLETE;',
        '            $done = false;',
        array('WcCompletionTest::test_completing_an_already_recorded_order_again_never_adds_a_month')),
    array('WC12-movement-not-keyed-by-the-order', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        return $this->config->ref(self::MOVEMENT_NAMESPACE, (string) $order_id);',
        '        return $this->config->ref(self::MOVEMENT_NAMESPACE, $order_id . \':\' . microtime(true));',
        array('WcCompletionTest::test_initial_purchase_completed_by_shop_staff_is_recorded_with_the_exact_athens_period')),
    array('WC13-correction-not-recorded', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '                $outcome = self::recorder_for($store, $this->config)->correct($correction);',
        '                $outcome = EVC_Record_Outcome::recorded(null);',
        array('WcCompletionTest::test_cancelling_a_recorded_order_freezes_the_card', 'WcCompletionTest::test_a_full_refund_of_a_renewal_freezes_the_card_although_pmpro_keeps_the_row')),
    array('WC14-cancellation-not-a-void', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $kind = $status === \'refunded\' ? EVC_Movement_Correction::KIND_REFUNDED : EVC_Movement_Correction::KIND_VOIDED;
        }
        // A later',
        '            $kind = $status === \'refunded\' ? EVC_Movement_Correction::KIND_REFUNDED : EVC_Movement_Correction::KIND_PARTIALLY_REFUNDED;
        }
        // A later',
        array('WcCompletionTest::test_cancelling_a_recorded_order_freezes_the_card')),
    array('WC15-partial-refund-taken-as-full', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ($remaining > 0.004) {',
        '        if (false) {',
        array('WcCompletionTest::test_a_partial_refund_is_only_flagged_for_a_manager')),
    array('WC16-recompletion-after-cancellation-accepted', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if (in_array((string) $from_status, self::ENDED, true) || $this->markers->was_ended($order_id) || (float) $order->get_total_refunded() > 0) {',
        '        if (false) {',
        array('WcCompletionTest::test_completing_again_after_a_cancellation_or_refund_is_never_a_confirmation')),
    array('WC17-ended-flag-ignored', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        ' || $this->markers->was_ended($order_id) || (float)',
        ' || (float)',
        array('WcCompletionTest::test_completing_again_after_a_cancellation_or_refund_is_never_a_confirmation')),
    array('WC18-error-escapes-the-claimed-confirmation', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $this->guard->disarm();
            if (!$claimed) {
                $this->claim($order_id, $customer, $actor, $completed_at); // best effort: the recovery re-reads everything
            }
            $r = new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::UNAVAILABLE, \'unexpected_error\');',
        '            throw $e;',
        array('WcCompletionTest::test_an_exception_inside_the_confirmation_never_aborts_woocommerce', 'WcCompletionTest::test_an_exception_during_an_early_renewal_never_lets_the_add_on_add_a_month')),
    array('WC19-error-escapes-the-callback', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $this->last = new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::UNAVAILABLE, \'unexpected_error\');
            if ($this->is_club_order($order_id) === false) {',
        '            throw $e;
            if ($this->is_club_order($order_id) === false) {',
        array('WcCompletionTest::test_an_error_before_the_completion_is_claimed_never_escapes_into_woocommerce')),
    array('WC20-error-before-the-claim-leaves-no-marker', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $this->flag_after_error($order_id, $transition);',
        '',
        array('WcCompletionTest::test_an_error_before_the_completion_is_claimed_never_escapes_into_woocommerce')),
    array('WC21-claim-not-written-before-the-pipeline', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '                $claimed = true;
                $claim = $this->claim($order_id, $customer, $actor, $completed_at);',
        '                $claimed = true;
                $claim = null;',
        array('WcCompletionTest::test_a_crash_after_the_issuance_is_finished_by_the_recovery_without_a_second_month')),
    array('WC22-add-on-withheld-only-when-environment-unknown', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        } catch (Throwable $e) {
            // Unknown: fail closed, the add-on stays withheld (the recovery re-checks the environment).',
        '        } catch (Throwable $e) {
            return; // unknown: not withheld',
        array('WcCompletionTest::test_an_exception_inside_the_confirmation_never_aborts_woocommerce')),
    array('WC23-late-renewal-before-expiry-not-deferred', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        return $previous !== null && $previous->pmpro_row_ref() === $active[0]->row_ref && $end !== null && $end <= $verified_at;',
        '        return false;',
        array('WcCompletionTest::test_a_late_renewal_before_pmpro_expired_the_old_row_waits_for_that_expiry')),
    array('WC24-retries-unbounded', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '                $value = $used < self::MAX_ATTEMPTS ?',
        '                $value = true ?',
        array('WcCompletionTest::test_automatic_retries_are_bounded')),
    array('WC25-issued-without-the-guard', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '                $stop = $this->armed($lock, $intent, $order_id, function () use ($order_id) {
                    $this->guard->completing($order_id);
                    pmprowoo_add_membership_from_order($order_id);
                }, $unguarded);',
        '                pmprowoo_add_membership_from_order($order_id);
                $stop = null;',
        array('WcCompletionTest::test_initial_purchase_completed_by_shop_staff_is_recorded_with_the_exact_athens_period')),
    array('WC26-guard-not-told-the-order', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '                    $this->guard->completing($order_id);
                    pmprowoo_add_membership_from_order($order_id);',
        '                    pmprowoo_add_membership_from_order($order_id);',
        array('WcCompletionTest::test_initial_purchase_completed_by_shop_staff_is_recorded_with_the_exact_athens_period')),
    array('WC27-constant-gate-open', 'commerce', 'includes/customer/class-evc-wc-completion-feature.php',
        '        return defined(self::CONSTANT) && self::is_enabled_value(constant(self::CONSTANT));',
        '        return true;',
        array('WcCompletionTest::test_with_the_constant_off_nothing_is_hooked_scheduled_or_written')),
    array('WC28-bootstrap-ignores-the-constant', 'commerce', 'includes/customer/class-evc-wc-completion-plugin.php',
        '        if (!EVC_Wc_Completion_Feature::enabled()) {
            return;
        }
',
        '',
        array('WcCompletionTest::test_with_the_constant_off_nothing_is_hooked_scheduled_or_written')),
    array('WC29-reader-ignores-the-order-total', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        '        if ((string) wc_format_decimal($order->get_total(), 2) !== EVC_Commerce_Source_Config::PRICE) {',
        '        if (false) {',
        array('CommerceMembershipSourceTest::test_a_club_order_whose_total_is_not_20_eur_is_a_source_conflict')),
    array('WC30-reader-ignores-an-ended-recorded-order', 'commerce', 'includes/customer/class-evc-wp-commerce-pmpro-reader.php',
        '                if (in_array($status, self::FAILED_STATUSES, true) && $settled[$ref] === EVC_Pmpro_Payment_Fact::STATUS_CONFIRMED) {',
        '                if (false) {',
        array('WcCompletionTest::test_a_correction_that_cannot_be_recorded_now_is_finished_by_the_recovery')),
    array('WC31-issuer-confirms-processing', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        '    const AWAITING = array(\'pending\', \'on-hold\');',
        '    const AWAITING = array(\'pending\', \'on-hold\', \'processing\');',
        array('BacsIssuerTest::test_orders_not_awaiting_payment_are_not_issued')),
    array('WC32-channel-not-required', 'commerce', 'includes/class-evc-wc-completion-context.php',
        '    public static function problem(string $channel, $transition): ?string {
        if (!in_array($channel, self::ATTESTING, true)) {
            return \'channel_\' . $channel;
        }
',
        '    public static function problem(string $channel, $transition): ?string {
',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC33-manual-flag-ignored', 'commerce', 'includes/class-evc-wc-completion-context.php',
        '($transition[\'manual\'] ?? null) !== true',
        'false',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC34-rest-not-detected', 'commerce', 'includes/class-evc-wc-completion-context.php',
        '        $rest = $rest_depth > 0 || (defined(\'REST_REQUEST\') && REST_REQUEST) || (function_exists(\'wp_is_serving_rest_request\') && wp_is_serving_rest_request());',
        '        $rest = false;',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC35-cron-not-detected', 'commerce', 'includes/class-evc-wc-completion-context.php',
        '        $cron = function_exists(\'wp_doing_cron\') && wp_doing_cron();',
        '        $cron = false;',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC36-admin-ajax-not-attested', 'commerce', 'includes/class-evc-wc-completion-context.php',
        '            return $admin ? self::CHANNEL_ADMIN_AJAX : self::CHANNEL_AJAX;',
        '            return self::CHANNEL_AJAX;',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC37-environment-gate-open', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            if (EVC_Bacs_Payment_Issuer::environment_problem($this->config) !== null) {
                return;
            }
        } catch',
        '            if (false) {
                return;
            }
        } catch',
        array('WcCompletionTest::test_outside_the_pinned_environment_the_club_does_not_take_over')),
    array('WC38-tripwire-off', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '                $this->tripwire($order_id, $customer);',
        '',
        array('WcCompletionTest::test_an_endless_active_club_row_after_the_add_on_is_flagged_for_a_manager')),
    array('WC39-tripwire-always-flags', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ($endless === 0) {
            return;
        }',
        '        if (false) {
            return;
        }',
        array('WcCompletionTest::test_initial_purchase_completed_by_shop_staff_is_recorded_with_the_exact_athens_period')),
    array('WC40-cancellation-hook-after-the-add-on', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '    const ENDED_PRIORITY = 5;',
        '    const ENDED_PRIORITY = 15;',
        array('WcCompletionTest::test_a_cancellation_is_recorded_even_when_a_later_cancellation_handler_fails')),
    array('WC41-refund-arithmetic', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        $remaining = (float) $order->get_total() - (float) $order->get_total_refunded();',
        '        $remaining = (float) $order->get_total() + (float) $order->get_total_refunded();',
        array('WcCompletionTest::test_a_full_refund_of_a_renewal_freezes_the_card_although_pmpro_keeps_the_row')),
    array('WC42-open-follow-ups-include-manager-flags', 'commerce', 'includes/customer/class-evc-wc-completion-markers.php',
        '            $wpdb->esc_like(self::OPEN_PREFIX) . \'%\',',
        '            \'%\',',
        array('WcCompletionTest::test_automatic_retries_are_bounded')),
    array('WC43-audit-without-the-channel', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            \'channel\' => $channel,
',
        '',
        array('WcCompletionTest::test_completion_by_nobody_the_customer_the_club_account_or_without_capability_is_not_a_confirmation', 'WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC44-payment-method-not-checked', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ((string) $order->get_payment_method() !== EVC_Commerce_Source_Config::PAYMENT_METHOD) {',
        '        if (false) {',
        array('WcCompletionTest::test_a_refused_completion_leaves_nothing_behind_and_a_corrected_order_is_confirmed_later')),
    array('WC45-quantity-not-checked', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        ' || (int) $items[0]->get_quantity() !== 1) {',
        ') {',
        array('WcCompletionTest::test_a_refused_completion_leaves_nothing_behind_and_a_corrected_order_is_confirmed_later')),
    array('WC46-channel-problem-ignored', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        'self::actor_problem($actor, $customer) ?? $channel_problem;',
        'self::actor_problem($actor, $customer);',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC47-from-status-ignored', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if (in_array((string) $from_status, self::ENDED, true) || ',
        '        if (',
        array('WcCompletionTest::test_a_completion_right_after_a_cancellation_the_club_did_not_see_is_not_a_confirmation')),
    array('WC48-partial-refund-not-considered-on-recompletion', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        ' || (float) $order->get_total_refunded() > 0) {',
        ') {',
        array('WcCompletionTest::test_a_partial_refund_followed_by_a_second_completion_is_flagged_and_adds_nothing')),
    array('WC53-recovery-confirms-an-ended-order', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        } elseif ($this->markers->was_ended($order_id)) {',
        '        } elseif (false) {',
        array('WcCompletionTest::test_a_claim_whose_order_ended_while_the_club_database_was_down_is_never_confirmed')),
    array('WC54-recovery-confirms-a-refunded-order', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        } elseif ((float) $order->get_total_refunded() > 0) {',
        '        } elseif (false) {',
        array('WcCompletionTest::test_a_partial_refund_of_a_deferred_completion_is_never_recorded_as_20_eur')),
    array('WC55-cancelled-claim-stays-open', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ($r->outcome === EVC_Wc_Completion_Result::NOT_RECORDED && EVC_Wc_Completion_Markers::open_attempts(',
        '        if (false && EVC_Wc_Completion_Markers::open_attempts(',
        array('WcCompletionTest::test_a_deferred_completion_cancelled_then_completed_again_is_never_confirmed')),
    array('WC56-ended-refusal-leaves-the-claim-open', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $this->close_or_flag($r, $order_id); // an open claim of this order is never finished by the recovery
',
        '',
        array('WcCompletionTest::test_a_deferred_completion_cancelled_then_completed_again_is_never_confirmed')),
    array('WC57-recovery-closes-an-ended-claim-silently', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            if ($r->outcome === EVC_Wc_Completion_Result::NOT_RECORDED && $this->markers->read($order_id)->outcome !== EVC_Wc_Completion_Marker_Read::MISSING) {',
        '            if (false) {',
        array('WcCompletionTest::test_a_claim_whose_order_ended_while_the_club_database_was_down_is_never_confirmed')),
    array('WC58-stale-hold-not-released', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '                $this->release_stale();
',
        '',
        array('WcCompletionTest::test_a_later_callback_that_throws_never_leaves_the_add_on_removed_for_the_next_orders')),
    array('WC59-nested-completion-not-withheld', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        $shared = $registered === false && $this->held !== array();',
        '        $shared = false;',
        array('WcCompletionTest::test_a_completion_nested_inside_another_shares_the_withheld_add_on')),
    array('WC60-add-on-back-while-another-completion-holds-it', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ($this->held === array() && has_action(',
        '        if (has_action(',
        array('WcCompletionTest::test_a_completion_nested_inside_another_shares_the_withheld_add_on')),
    array('WC61-error-keeps-the-add-on-from-an-ordinary-order', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            if ($this->is_club_order($order_id) === false) {
                $this->release_add_on($order_id); // not a Club order: the add-on as shipped
            }
',
        '',
        array('WcCompletionTest::test_an_error_before_the_club_check_of_an_ordinary_order_gives_it_the_add_on_as_shipped')),
    array('WC62-every-completion-taken-as-outermost', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        return $running <= 1;',
        '        return true;',
        array('WcCompletionTest::test_a_completion_nested_inside_another_shares_the_withheld_add_on')),
    array('WC63-admin-entry-point-not-required', 'commerce', 'includes/class-evc-wc-completion-context.php',
        '        return \'not_a_woocommerce_admin_action\';
    }

    /** @return int[] */',
        '        return null;
    }

    /** @return int[] */',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC64-ajax-action-not-checked', 'commerce', 'includes/class-evc-wc-completion-context.php',
        '            $ok = ($request[\'action\'] ?? null) === self::AJAX_ACTION
',
        '            $ok = true
',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC65-another-orders-edit-screen-accepted', 'commerce', 'includes/class-evc-wc-completion-context.php',
        '        if (in_array(\'update-order_\' . $order_id, $verified, true) ||',
        '        if (preg_grep(\'/^update-order_/\', $verified) ||',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC66-bulk-order-ids-not-checked', 'commerce', 'includes/class-evc-wc-completion-context.php',
        '        if (in_array(\'bulk-orders\', $verified, true) && in_array($order_id, self::ids($request[\'id\'] ?? null), true)) {',
        '        if (in_array(\'bulk-orders\', $verified, true)) {',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC67-busy-lock-leaves-no-claim', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '                $r = $this->claim($order_id, $customer, $actor, $completed_at) ?? new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::UNAVAILABLE, \'member_locked\');',
        '                $r = new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::UNAVAILABLE, \'member_locked\');',
        array('WcCompletionTest::test_a_busy_member_lock_defers_and_the_recovery_finishes_it')),
    array('WC68-claim-race-flagged-although-recorded', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            if ($read->outcome === EVC_Bacs_Intent_Read::VALID && $read->intent !== null && $read->intent->state() === EVC_Bacs_Intent::STATE_RECORDED',
        '            if (false && $read->intent !== null && $read->intent->state() === EVC_Bacs_Intent::STATE_RECORDED',
        array('WcCompletionTest::test_a_claim_that_loses_a_race_with_the_recorded_confirmation_is_not_a_false_alarm')),
    array('WC69-tripwire-read-error-fails-open', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            return $this->db->last_error === \'\' && $n !== null ? (int) $n : -1;',
        '            return $this->db->last_error === \'\' && $n !== null ? (int) $n : 0;',
        array('WcCompletionTest::test_a_tripwire_that_cannot_read_the_rows_flags_a_manager')),
    array('WC70-lock-not-rechecked-each-step', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            if (!$lock->is_held()) {
                return new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::UNAVAILABLE, \'lock_lost\');
            }
            $facts = $inspector->facts',
        '            $facts = $inspector->facts',
        array('WcCompletionTest::test_a_member_lock_lost_after_the_issuance_stops_the_pipeline_and_the_recovery_finishes_it')),
    array('WC71-issued-without-the-lock', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '\'lock_not_for_intent_customer\');
        }
        if (!$lock->is_held()) {
            return new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::UNAVAILABLE, \'lock_lost\');
        }',
        '\'lock_not_for_intent_customer\');
        }',
        array('WcCompletionTest::test_a_member_lock_lost_before_the_issuance_or_before_the_record_stops_there')),
    array('WC72-recorded-without-the-lock', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '\'intent_not_issued\');
        }
        if (!$lock->is_held()) {
            return new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::UNAVAILABLE, \'lock_lost\');
        }',
        '\'intent_not_issued\');
        }',
        array('WcCompletionTest::test_a_member_lock_lost_before_the_issuance_or_before_the_record_stops_there')),
    array('WC73-rest-depth-not-reset-at-the-end-of-the-request', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '    public function forget(): void {
        $this->rest_depth = 0;
',
        '    public function forget(): void {
',
        array('WcCompletionTest::test_the_rest_depth_survives_nested_requests_and_an_exception_fails_closed_until_the_request_ends')),
    array('WC74-rest-depth-not-decremented', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        $this->rest_depth = max(0, $this->rest_depth - 1);',
        '        $this->rest_depth = max(0, $this->rest_depth);',
        array('WcCompletionTest::test_the_rest_depth_survives_nested_requests_and_an_exception_fails_closed_until_the_request_ends')),
    array('WC75-referer-not-recorded', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $this->referers[] = $action;',
        '            $action = \'\';',
        array('WcCompletionTest::test_only_a_manual_completion_in_the_woocommerce_admin_is_a_confirmation')),
    array('WC49-cron-not-scheduled', 'commerce_on', 'includes/customer/class-evc-wc-completion-plugin.php',
        '            add_action(\'init\', array(__CLASS__, \'schedule\'));',
        '',
        array('WcCompletionOnTest::test_the_constant_is_on_and_boot_hooks_schedules_and_runs_the_recovery')),
    array('WC50-recovery-not-run-by-cron', 'commerce_on', 'includes/customer/class-evc-wc-completion-plugin.php',
        '                self::$recovery->run();',
        '',
        array('WcCompletionOnTest::test_the_constant_is_on_and_boot_hooks_schedules_and_runs_the_recovery')),
    array('WC51-deactivation-keeps-the-schedule', 'commerce_on', 'includes/customer/class-evc-wc-completion-plugin.php',
        '        wp_clear_scheduled_hook(self::CRON_HOOK);
    }
}',
        '    }
}',
        array('WcCompletionOnTest::test_deactivation_clears_the_schedule')),
    array('WC52-lock-not-released', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        } finally {
            $lock->release();
        }',
        '        } finally {
        }',
        array('WcCompletionTest::test_an_exception_inside_the_confirmation_never_aborts_woocommerce')),
    // STAGE-04A Club-DB migrations page / CLI (mode "migrations": EVC_CLUB_MIGRATIONS_ENABLED = true, wp-migrations
    // suite; the OFF-gate mutants run in mode "disabled", whose wp-common suite holds ClubMigrationsOffTest).
    array('MG1-capability-not-required', 'migrations', 'includes/admin/class-evc-club-migrations-admin-page.php',
        'return $user instanceof WP_User && $user->exists() && user_can($user, self::CAPABILITY) && !EVC_Staff_Role::has_staff_role($user)',
        'return $user instanceof WP_User && $user->exists() && !EVC_Staff_Role::has_staff_role($user)',
        array('ClubMigrationsTest::test_users_without_manage_options_or_club_staff_get_no_access')),
    array('MG2-club-staff-not-excluded', 'migrations', 'includes/admin/class-evc-club-migrations-admin-page.php',
        'return $user instanceof WP_User && $user->exists() && user_can($user, self::CAPABILITY) && !EVC_Staff_Role::has_staff_role($user)',
        'return $user instanceof WP_User && $user->exists() && user_can($user, self::CAPABILITY)',
        array('ClubMigrationsTest::test_club_staff_with_manage_options_is_refused', 'ClubMigrationsTest::test_users_without_manage_options_or_club_staff_get_no_access')),
    array('MG3-capability-not-rechecked-after-nonce', 'migrations', 'includes/admin/class-evc-club-migrations-admin-page.php',
        '        if (!self::may_manage($user)) {', '        if (false) {',
        array('ClubMigrationsTest::test_capability_is_checked_again_after_the_nonce')),
    array('MG4-nonce-not-checked', 'migrations', 'includes/admin/class-evc-club-migrations-admin-page.php',
        "        check_admin_referer(self::NONCE_ACTION);\n", '',
        array('ClubMigrationsTest::test_missing_or_wrong_nonce_never_applies')),
    array('MG5-typed-word-not-checked', 'migrations', 'includes/admin/class-evc-club-migrations-admin-page.php',
        '        if (!EVC_Club_Migrations_Service::confirmation_matches($typed)) {', '        if (false) {',
        array('ClubMigrationsTest::test_wrong_typed_word_never_applies')),
    array('MG6-typed-word-case-insensitive', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        'return is_string($typed) && trim($typed) === self::CONFIRM_WORD;',
        "return is_string(\$typed) && mb_strtolower(trim(\$typed), 'UTF-8') === mb_strtolower(self::CONFIRM_WORD, 'UTF-8');",
        array('ClubMigrationsTest::test_wrong_typed_word_never_applies')),
    array('MG7-configured-wordpress-database-not-refused', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "        if (\$config->database() === \$this->wordpress['name']", "        if (false",
        array('ClubMigrationsTest::test_the_wordpress_database_itself_is_refused_before_connecting')),
    array('MG8-server-identity-not-compared', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                && self::same_schema_name((string) \$club['d'], (string) \$wordpress['d'], (int) \$club['l'])) {", '                && false) {',
        array('ClubMigrationsTest::test_the_same_server_database_is_refused_even_under_another_configured_name')),
    array('MG9-unknown-wordpress-identity-accepted', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                \$report['refusals'][] = self::WORDPRESS_IDENTITY_UNKNOWN;\n", '',
        array('ClubMigrationsTest::test_unknown_wordpress_identity_is_refused')),
    array('MG10-wordpress-tables-not-classified', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                if (\$kind === 'wordpress') {", '                if (false) {',
        array('ClubMigrationsTest::test_wordpress_tables_are_refused')),
    array('MG11-wordpress-prefix-ignored', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "        if (\$prefix !== '' && strpos(\$name, \$prefix) === 0) {", '        if (false) {',
        array('ClubMigrationsTest::test_wordpress_tables_are_refused')),
    array('MG12-core-wordpress-names-ignored', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "            if (\$name === \$core || substr(\$name, -strlen('_' . \$core)) === '_' . \$core) {", '            if (false) {',
        array('ClubMigrationsTest::test_wordpress_tables_are_refused')),
    array('MG13-unknown-tables-accepted', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                    \$report['refusals'][] = self::UNKNOWN_TABLES_PRESENT;\n", '',
        array('ClubMigrationsTest::test_unknown_tables_are_refused')),
    array('MG14-unrecorded-club-tables-accepted', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                    \$report['refusals'][] = self::UNRECORDED_CLUB_TABLES;\n", '',
        array('ClubMigrationsTest::test_unrecorded_club_tables_are_refused')),
    array('MG15-missing-club-tables-accepted', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                        \$report['refusals'][] = self::MISSING_CLUB_TABLES;\n", '',
        array('ClubMigrationsTest::test_missing_club_tables_are_refused')),
    array('MG16-checksum-drift-ignored', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "\$checksum_ok = \$file !== null && hash_equals(\$file['checksum'], (string) \$row['checksum']) && \$file['name'] === (string) \$row['name'];",
        '$checksum_ok = $file !== null;',
        array('ClubMigrationsTest::test_checksum_drift_is_refused')),
    array('MG17-out-of-order-ignored', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        '                if ($version < $latest) {', '                if (false) {',
        array('ClubMigrationsTest::test_out_of_order_history_is_refused')),
    array('MG18-applies-despite-refusals', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "            if (\$report['refusals'] !== array() || !\$report['inspected']) {", "            if (!\$report['inspected']) {",
        array('ClubMigrationsTest::test_wordpress_tables_are_refused', 'ClubMigrationsTest::test_unknown_tables_are_refused')),
    array('MG19-lock-not-required', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "        if (\$lock === null || (int) \$lock['acquired'] !== 1) {", '        if (false) {',
        array('ClubMigrationsTest::test_lock_held_by_another_connection_is_refused')),
    array('MG20-nothing-pending-still-migrates', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "            if (\$approved === array()) {", '            if (false) {',
        array('ClubMigrationsTest::test_a_second_apply_changes_nothing')),
    array('MG21-database-name-unmasked', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "        return \$value[0] . '•••' . \$value[\$length - 1] . ' (' . \$length . ')';", '        return $value;',
        array('ClubMigrationsTest::test_output_never_contains_connection_secrets')),
    array('MG22-audit-event-skipped', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "            if (\$exists === null || (int) \$exists['n'] !== 1) {", '            if (true) {',
        array('ClubMigrationsTest::test_fresh_database_applies_001_then_002_with_checksums_and_an_audit_event')),
    array('MG23-cli-apply-without-yes', 'migrations', 'includes/admin/class-evc-club-migrations-cli.php',
        "        if (!is_array(\$assoc_args) || !array_key_exists('yes', \$assoc_args) || (\$assoc_args['yes'] !== true && \$assoc_args['yes'] !== '')) {", '        if (false) {',
        array('ClubMigrationsTest::test_cli_status_and_apply')),
    array('MG24-off-gate-always-on', 'disabled', 'includes/admin/class-evc-club-migrations-feature.php',
        '        return defined(self::CONSTANT) && self::is_enabled_value(constant(self::CONSTANT));', '        return true;',
        array('ClubMigrationsOffTest::test_nothing_exists_while_the_constant_is_off')),
    array('MG25-off-gate-accepts-truthy-values', 'disabled', 'includes/admin/class-evc-club-migrations-feature.php',
        '        return $value === true;', '        return (bool) $value;',
        array('ClubMigrationsOffTest::test_only_the_boolean_true_enables_it')),
    array('MG26-boot-gate-removed', 'disabled', 'includes/admin/class-evc-club-migrations-plugin.php',
        "        if (!EVC_Club_Migrations_Feature::enabled()) {\n            return;\n        }\n", '',
        array('ClubMigrationsOffTest::test_nothing_exists_while_the_constant_is_off')),
    array('MG27-construction-allowed-while-off', 'disabled', 'includes/admin/class-evc-club-migrations-feature.php',
        '        if (!self::enabled()) {', '        if (false) {',
        array('ClubMigrationsOffTest::test_the_classes_refuse_construction_while_off')),
    // STAGE-04A review fixes.
    array('MG28-loopback-spellings-not-one-host', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "        if (\$host === '' || \$host === 'localhost' || \$host === '::1' || strpos(\$host, '127.') === 0) {", '        if (false) {',
        array('ClubMigrationsTest::test_loopback_spellings_are_one_host')),
    array('MG29-ambiguous-wordpress-prefix-accepted', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                \$report['refusals'][] = self::WORDPRESS_PREFIX_AMBIGUOUS;\n", '',
        array('ClubMigrationsTest::test_a_wordpress_prefix_that_looks_like_evc_is_refused')),
    array('MG30-failed-version-not-named', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                            \$outcome['failed_version'] = (int) \$pending['version'];", "                            \$outcome['failed_version'] = null;",
        array('ClubMigrationsTest::test_a_migration_failing_half_way_is_reported_audited_and_blocks_the_next_apply')),
    array('MG31-failure-reported-as-success', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                \$outcome['result'] = self::RESULT_FAILED;", "                \$outcome['result'] = self::RESULT_APPLIED;",
        array('ClubMigrationsTest::test_a_migration_failing_half_way_is_reported_audited_and_blocks_the_next_apply')),
    array('MG32-unreadable-state-not-flagged', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "                    \$outcome['state_unknown'] = true;\n", '',
        array('ClubMigrationsTest::test_an_unreadable_state_after_a_failure_is_reported_as_unknown')),
    array('MG33-result-shown-again-on-refresh', 'migrations', 'includes/admin/class-evc-club-migrations-admin-page.php',
        "            delete_transient(\$key);\n", '',
        array('ClubMigrationsTest::test_post_redirect_get_never_reapplies_on_refresh')),
    array('MG34-cli-status-refusal-exits-zero', 'migrations', 'includes/admin/class-evc-club-migrations-cli.php',
        "            (\$this->io['error'])('Η εφαρμογή ΔΕΝ επιτρέπεται", "            (\$this->io['line'])('Η εφαρμογή ΔΕΝ επιτρέπεται",
        array('ClubMigrationsTest::test_cli_refuses_with_the_same_checks')),
    // STAGE-05C review (MINOR 5): migration 003 is never applied unless EVC_CLUB_MIGRATIONS_TARGET allows it.
    array('MG37-default-target-allows-003', 'migrations', 'includes/admin/class-evc-club-migrations-feature.php',
        '    const DEFAULT_TARGET = 2;', '    const DEFAULT_TARGET = 3;',
        array('ClubMigrationsTest::test_by_default_migration_003_is_shown_as_not_approved_and_never_applied')),
    array('MG38-migrator-ignores-the-target', 'migrations', 'includes/class-evc-migrator.php',
        "                if (\$version > \$up_to) {\n                    break;\n                }\n", '',
        array('ClubMigrationsTest::test_fresh_database_applies_001_then_002_with_checksums_and_an_audit_event')),
    array('MG39-apply-without-the-target', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "(\$this->migrator)(\$db)->migrate(\$report['target'])", "(\$this->migrator)(\$db)->migrate(PHP_INT_MAX)",
        array('ClubMigrationsTest::test_fresh_database_applies_001_then_002_with_checksums_and_an_audit_event')),
    array('MG40-unapproved-migration-offers-apply', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "            return is_int(\$target) && (int) \$row['version'] <= \$target;", '            return true;',
        array('ClubMigrationsTest::test_by_default_migration_003_is_shown_as_not_approved_and_never_applied')),
    array('MG41-loose-target-accepted', 'migrations', 'includes/admin/class-evc-club-migrations-feature.php',
        '        return is_int($value) && $value >= 1 ? $value : null;', '        return (int) $value >= 1 ? (int) $value : null;',
        array('ClubMigrationsTest::test_an_invalid_target_is_refused_and_nothing_is_created')),
    array('MG42-invalid-target-not-refused', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        "        if (\$report['target'] === null) {\n            \$report['refusals'][] = self::TARGET_INVALID;", "        if (false) {\n            \$report['refusals'][] = self::TARGET_INVALID;",
        array('ClubMigrationsTest::test_an_invalid_target_is_refused_and_nothing_is_created')),
    array('MG35-multisite-supported', 'migrations', 'includes/admin/class-evc-club-migrations-plugin.php',
        '        return !$multisite;', '        return true;',
        array('ClubMigrationsTest::test_multisite_is_never_supported')),
    array('MG36-schema-names-always-case-insensitive', 'migrations', 'includes/admin/class-evc-club-migrations-service.php',
        '        return $lower_case_table_names === 0 ? $a === $b : strtolower($a) === strtolower($b);', '        return strtolower($a) === strtolower($b);',
        array('ClubMigrationsTest::test_a_schema_differing_only_in_case_is_another_schema_when_the_server_says_so')),
    // STAGE-05A staff redemption backend on real memberships (EVC_CLUB_REDEMPTION_SOURCE = 'club_db_v1'). Mode "enabled":
    // staff flag ON, constant undefined (ClubRedemptionBackendTest, through the backend's test seams); "redemption":
    // constant ON (RedemptionSourceOnTest); "commerce_redeem": constant ON on the real commerce site (CI only).
    array('RB1-provenance-check-dropped', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '        if (($env[\'provenance\'] ?? null) !== self::PAYMENT_PROVENANCE) {', '        if (false) {',
        array('ClubRedemptionBackendTest::test_recorded_payment_provenance_is_required_and_never_falls_back')),
    array('RB2-falls-back-to-unrecorded-provenance', 'commerce_redeem', 'includes/staff/class-evc-club-redemption-backend.php',
        'new EVC_Wp_Commerce_Pmpro_Reader($commerce, $provenance)', 'new EVC_Wp_Commerce_Pmpro_Reader($commerce, new EVC_Unrecorded_Club_Payment_Provenance())',
        array('CommerceRedemptionTest::test_the_configured_route_redeems_a_paid_member_through_the_real_sources')),
    array('RB3-provenance-value-not-exact', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '        if (($env[\'provenance\'] ?? null) !== self::PAYMENT_PROVENANCE) {', '        if (strtolower(trim((string) ($env[\'provenance\'] ?? \'\'))) !== self::PAYMENT_PROVENANCE) {',
        array('ClubRedemptionBackendTest::test_recorded_payment_provenance_is_required_and_never_falls_back')),
    array('RB4-shipped-catalogue-null', 'enabled', 'includes/staff/class-evc-redemption-catalogue-source.php',
        '        return new EVC_Coffee_Catalog(self::ITEMS);', '        return null;',
        array('ClubRedemptionBackendTest::test_the_approved_v1_catalogue_is_exactly_the_owner_list')),
    array('RB5-shipped-catalogue-emptied', 'enabled', 'includes/staff/class-evc-redemption-catalogue-source.php',
        '        return new EVC_Coffee_Catalog(self::ITEMS);', '        return new EVC_Coffee_Catalog(array());',
        array('ClubRedemptionBackendTest::test_the_approved_v1_catalogue_is_exactly_the_owner_list')),
    array('RB6-catch-all-coffee-removed', 'enabled', 'includes/staff/class-evc-redemption-catalogue-source.php',
        "        'other_coffee' => 'Άλλος καφές',\n", '',
        array('ClubRedemptionBackendTest::test_the_approved_v1_catalogue_is_exactly_the_owner_list')),
    array('RB7-shipped-label-altered', 'enabled', 'includes/staff/class-evc-redemption-catalogue-source.php',
        '        \'greek_coffee\' => \'Ελληνικός\',', '        \'greek_coffee\' => \'Greek coffee\',',
        array('ClubRedemptionBackendTest::test_the_approved_v1_catalogue_is_exactly_the_owner_list')),
    array('RB8-unapproved-code-added', 'enabled', 'includes/staff/class-evc-redemption-catalogue-source.php',
        '        \'filter_coffee\' => \'Φίλτρου\',', "        'filter_coffee' => 'Φίλτρου',\n        'mocha_latte' => 'Mocha',",
        array('ClubRedemptionBackendTest::test_the_approved_v1_catalogue_is_exactly_the_owner_list')),
    array('RB9-empty-catalogue-accepted', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '        if (!$catalog instanceof EVC_Coffee_Catalog || $catalog->codes() === array()) {', '        if (!$catalog instanceof EVC_Coffee_Catalog) {',
        array('ClubRedemptionBackendTest::test_a_null_or_empty_catalogue_is_unavailable')),
    array('RB10-null-catalogue-not-checked', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '        if (!$catalog instanceof EVC_Coffee_Catalog || $catalog->codes() === array()) {', '        if (false) {',
        array('ClubRedemptionBackendTest::test_a_null_or_empty_catalogue_is_unavailable')),
    array('RB11-staff-gate-skipped', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '        if (!EVC_Staff_Feature::is_enabled_value($env[\'staff\'] ?? null)) {', '        if (false) {',
        array('ClubRedemptionBackendTest::test_staff_flag_must_be_exactly_true')),
    array('RB12-redemption-constant-not-rechecked', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '        if (!EVC_Club_Redemption_Feature::is_enabled_value($env[\'redemption\'] ?? null)) {', '        if (false) {',
        array('ClubRedemptionBackendTest::test_redemption_constant_must_be_exactly_club_db_v1')),
    array('RB13-constant-accepts-non-exact-spelling', 'enabled', 'includes/staff/class-evc-club-redemption-feature.php',
        '        return $value === self::VALUE;', '        return is_string($value) && strtolower(trim($value)) === self::VALUE;',
        array('ClubRedemptionBackendTest::test_only_the_exact_string_enables_the_constant', 'ClubRedemptionBackendTest::test_redemption_constant_must_be_exactly_club_db_v1')),
    array('RB14-constant-accepts-truthy-values', 'enabled', 'includes/staff/class-evc-club-redemption-feature.php',
        '        return $value === self::VALUE;', '        return (bool) $value;',
        array('ClubRedemptionBackendTest::test_only_the_exact_string_enables_the_constant', 'ClubRedemptionBackendTest::test_redemption_constant_must_be_exactly_club_db_v1')),
    array('RB15-constant-always-on', 'enabled', 'includes/staff/class-evc-club-redemption-feature.php',
        '        return defined(self::CONSTANT) && self::is_enabled_value(constant(self::CONSTANT));', '        return true;',
        array('ClubRedemptionBackendTest::test_without_the_constant_the_route_keeps_the_unavailable_backend_and_the_old_503')),
    array('RB16-route-always-uses-club-backend', 'enabled', 'includes/staff/class-evc-staff-plugin.php',
        '$backend = EVC_Club_Redemption_Feature::enabled() ?', '$backend = true ?',
        array('ClubRedemptionBackendTest::test_without_the_constant_the_route_keeps_the_unavailable_backend_and_the_old_503')),
    array('RB17-route-never-uses-club-backend', 'redemption', 'includes/staff/class-evc-staff-plugin.php',
        '$backend = EVC_Club_Redemption_Feature::enabled() ?', '$backend = false ?',
        array('RedemptionSourceOnTest::test_the_exact_constant_selects_the_club_backend')),
    array('RB18-eager-build-at-route-registration', 'redemption', 'includes/staff/class-evc-staff-plugin.php',
        '        (new EVC_Rest_Redeem_Controller($backend))->register_routes();', "        \$backend->service();\n        (new EVC_Rest_Redeem_Controller(\$backend))->register_routes();",
        array('RedemptionSourceOnTest::test_registering_the_routes_builds_and_connects_nothing')),
    array('RB19-eager-build-at-construction', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        "        \$this->clock = \$clock;\n", "        \$this->clock = \$clock;\n        \$this->service();\n",
        array('ClubRedemptionBackendTest::test_constructing_the_backend_reads_and_connects_nothing')),
    array('RB20-schema-read-failure-treated-as-success', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '            return $this->refuse(self::REASON_SCHEMA, $e);', '            $row = array(\'v\' => self::MIN_SCHEMA_VERSION);',
        array('ClubRedemptionBackendTest::test_the_club_db_must_hold_migration_002')),
    array('RB21-migration-002-not-required', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '(int) $row[\'v\'] < self::MIN_SCHEMA_VERSION', '(int) $row[\'v\'] < 1',
        array('ClubRedemptionBackendTest::test_the_club_db_must_hold_migration_002')),
    array('RB22-connects-before-the-checks', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        "        \$commerce = \$env['commerce'] ?? null;\n", "        if ((\$env['db'] ?? null) instanceof EVC_Db_Config) {\n            (\$this->connect)(\$env['db']);\n        }\n        \$commerce = \$env['commerce'] ?? null;\n",
        array('ClubRedemptionBackendTest::test_commerce_source_must_be_configured', 'ClubRedemptionBackendTest::test_recorded_payment_provenance_is_required_and_never_falls_back')),
    array('RB23-log-carries-the-exception-message', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        'self::safe_token(get_class($e))', '$e->getMessage()',
        array('ClubRedemptionBackendTest::test_an_unreachable_club_db_is_unavailable_and_logs_no_secret')),
    array('RB24-commerce-source-not-required', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '        if (!$commerce instanceof EVC_Commerce_Source_Config) {', '        if (false) {',
        array('ClubRedemptionBackendTest::test_commerce_source_must_be_configured')),
    array('RB25-club-db-config-not-required', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '        if (!$db_config instanceof EVC_Db_Config) {', '        if (false) {',
        array('ClubRedemptionBackendTest::test_club_db_constants_are_required')),
    array('RB26-connection-type-not-checked', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        '        if (!$db instanceof EVC_Club_Db) {', '        if (false) {',
        array('ClubRedemptionBackendTest::test_an_unreachable_club_db_is_unavailable_and_logs_no_secret')),
    array('RB27-injected-clock-ignored', 'commerce_redeem', 'includes/staff/class-evc-club-redemption-backend.php',
        '            $this->clock ?? new EVC_System_Clock(),', '            new EVC_System_Clock(),',
        array('CommerceRedemptionTest::test_one_coffee_per_athens_day_across_midnight_and_the_autumn_dst_change')),
    array('RB28-environment-failure-not-caught', 'enabled', 'includes/staff/class-evc-club-redemption-backend.php',
        "        } catch (Throwable \$e) {\n            return \$this->refuse(self::REASON_ENVIRONMENT, \$e);", "        } catch (RuntimeException \$e) {\n            return \$this->refuse(self::REASON_ENVIRONMENT, \$e);",
        array('ClubRedemptionBackendTest::test_an_unreadable_environment_is_unavailable')),
    // STAGE-05A review: end to end through the real route (CI commerce job only).
    array('RB29-paid-run-end-inclusive', 'commerce_redeem', 'includes/class-evc-pmpro-entitlement-mapper.php',
        "        if (\$at >= \$last['end']) {", "        if (\$at > \$last['end']) {",
        array('CommerceRedemptionTest::test_one_coffee_per_athens_day_across_midnight_and_the_autumn_dst_change')),
    array('RB30-recorded-corrections-ignored', 'commerce_redeem', 'includes/customer/class-evc-store-club-payment-provenance.php',
        '        if ($history === array()) {', '        if (true) {',
        array('CommerceRedemptionTest::test_a_recorded_refund_or_reversal_freezes_the_card')),
    // STAGE-05B Club member rows after a recorded payment confirmation. Mode "disabled": the account directory
    // (wp-common, local); "commerce" / "commerce_redeem": the real commerce site (CI only).
    array('MS10-account-roles-not-checked', 'disabled', 'includes/customer/class-evc-club-member-sync.php',
        '            if (!in_array($role, self::CUSTOMER_ROLES, true)) {', '            if (false) {',
        array('ClubAccountDirectoryTest::test_an_extra_role_or_a_privileged_capability_makes_a_customer_restricted')),
    array('MS11-privileged-capabilities-not-checked', 'disabled', 'includes/customer/class-evc-club-member-sync.php',
        '            if (user_can($user, $cap)) {', '            if (false) {',
        array('ClubAccountDirectoryTest::test_an_extra_role_or_a_privileged_capability_makes_a_customer_restricted')),
    array('MS12-super-admin-not-restricted', 'disabled', 'includes/customer/class-evc-club-member-sync.php',
        '        if (is_super_admin($wp_user_id) || EVC_Staff_Role::has_staff_role($user)) {', '        if (EVC_Staff_Role::has_staff_role($user)) {',
        array('ClubAccountDirectoryTest::test_a_super_admin_is_restricted')),
    array('MS13-account-without-role-is-a-customer', 'disabled', 'includes/customer/class-evc-club-member-sync.php',
        '        if ($roles === array()) {', '        if (false) {',
        array('ClubAccountDirectoryTest::test_an_extra_role_or_a_privileged_capability_makes_a_customer_restricted')),
    array('MS15-confirmation-skips-the-member-row', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        "        \$this->sync_member(\$r, \$customer);\n        return \$r;\n    }\n\n    /**\n     * STAGE-05B: once", "        return \$r;\n    }\n\n    /**\n     * STAGE-05B: once",
        array('MemberSyncCommerceTest::test_a_recorded_completion_gives_the_customer_exactly_one_enabled_member_row')),
    array('MS16-member-row-for-unrecorded-outcomes', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ($this->members === null || !in_array($r->outcome, array(EVC_Wc_Completion_Result::RECORDED, EVC_Wc_Completion_Result::ALREADY_RECORDED), true)) {', '        if ($this->members === null) {',
        array('MemberSyncCommerceTest::test_a_claimed_completion_that_is_not_recorded_yet_runs_no_member_step')),
    array('MS17-recovery-run-skips-reconcile', 'commerce', 'includes/customer/class-evc-wc-completion-recovery.php',
        "        \$this->members = \$this->confirmer->reconcile_members();\n", '',
        array('MemberSyncCommerceTest::test_a_member_row_failure_never_touches_the_recorded_payment_and_the_recovery_run_creates_it')),
    array('MS18-reconcile-selects-existing-members', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        "                . ' WHERE m.id IS NULL AND p.end_utc > ?'", "                . ' WHERE p.end_utc > ?'",
        array('MemberSyncCommerceTest::test_a_member_row_failure_never_touches_the_recorded_payment_and_the_recovery_run_creates_it', 'MemberSyncCommerceTest::test_replays_a_double_submit_and_an_early_renewal_keep_exactly_one_row')),
    array('MS19-reconcile-ignores-the-period-end', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        "                . ' WHERE m.id IS NULL AND p.end_utc > ?'", "                . ' WHERE m.id IS NULL AND p.end_utc > ? - INTERVAL 100 YEAR'",
        array('MemberSyncCommerceTest::test_a_member_row_failure_never_touches_the_recorded_payment_and_the_recovery_run_creates_it')),
    array('MS20-member-row-from-unrecorded-provenance', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        'new EVC_Wp_Commerce_Pmpro_Reader($config, $provenance)', 'new EVC_Wp_Commerce_Pmpro_Reader($config, new EVC_Unrecorded_Club_Payment_Provenance())',
        array('MemberSyncCommerceTest::test_a_recorded_completion_gives_the_customer_exactly_one_enabled_member_row')),
    array('MS21-member-failure-escapes', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        "            \$outcome = self::UNAVAILABLE;\n            \$this->log_line('unavailable', get_class(\$e));", '            throw $e;',
        array('MemberSyncCommerceTest::test_the_member_step_logs_only_a_fixed_reason_and_an_exception_class')),
    array('MS22-log-carries-the-exception-message', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        "            \$this->log_line('unavailable', get_class(\$e));", "            \$this->log_line('unavailable', \$e->getMessage());",
        array('MemberSyncCommerceTest::test_the_member_step_logs_only_a_fixed_reason_and_an_exception_class')),
    array('MS23-wiring-drops-the-member-sync', 'commerce', 'includes/customer/class-evc-wc-completion-plugin.php',
        '$open_audit_db, $lock_wait_seconds, $members);', '$open_audit_db, $lock_wait_seconds, null);',
        array('MemberSyncCommerceTest::test_a_recorded_completion_gives_the_customer_exactly_one_enabled_member_row')),
    array('MS24-issuer-skips-the-member-row', 'commerce', 'includes/customer/class-evc-bacs-payment-issuer.php',
        "        \$this->finalizer->sync_member(\$result, \$order_id);\n", '',
        array('MemberSyncCommerceTest::test_the_manager_issuer_path_creates_the_row_after_recording_and_survives_a_member_failure')),
    array('MS25-finalizer-member-row-for-any-outcome', 'commerce', 'includes/customer/class-evc-bacs-payment-finalizer.php',
        '        if ($this->members === null || !in_array($result->outcome, array(EVC_Bacs_Finalization_Result::RECORDED, EVC_Bacs_Finalization_Result::ALREADY_RECORDED), true)) {', '        if ($this->members === null) {',
        array('MemberSyncCommerceTest::test_the_manager_issuer_path_creates_the_row_after_recording_and_survives_a_member_failure')),
    array('MS26-legacy-confirmation-member-row-when-refused', 'commerce', 'includes/customer/class-evc-bacs-payment-confirmation.php',
        '        if ($this->members !== null && $result->funded()) {', '        if ($this->members !== null) {',
        array('MemberSyncCommerceTest::test_the_legacy_manager_confirmation_runs_the_member_step_only_after_recording')),
    array('MS27-member-row-for-a-deferred-completion', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ($this->members === null || !in_array($r->outcome, array(EVC_Wc_Completion_Result::RECORDED, EVC_Wc_Completion_Result::ALREADY_RECORDED), true)) {', '        if ($this->members === null || in_array($r->outcome, array(EVC_Wc_Completion_Result::IGNORED, EVC_Wc_Completion_Result::NOT_ATTESTED), true)) {',
        array('MemberSyncCommerceTest::test_a_claimed_completion_that_is_not_recorded_yet_runs_no_member_step')),
    array('MS29-member-failure-changes-the-confirmation', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            $r->member = $this->members->after_payment($customer);', "            \$r->member = \$this->members->after_payment(\$customer);\n            if (\$r->member === EVC_Club_Member_Sync::UNAVAILABLE) {\n                \$r->outcome = EVC_Wc_Completion_Result::UNAVAILABLE;\n            }",
        array('MemberSyncCommerceTest::test_a_member_row_failure_never_touches_the_recorded_payment_and_the_recovery_run_creates_it')),
    // STAGE-05B review: the recovery scan's keyset cursor, batch limit and audit condition.
    array('MS30-scan-newest-first', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        "                . ' ORDER BY h.updated_at_utc ASC, h.wp_user_id ASC LIMIT ?',", "                . ' ORDER BY h.updated_at_utc DESC, h.wp_user_id DESC LIMIT ?',",
        array('MemberSyncCommerceTest::test_the_recovery_scan_reaches_an_older_eligible_customer_behind_many_hopeless_candidates')),
    array('MS31-cursor-never-advanced', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        "        self::write_cursor(count(\$rows) < \$limit || \$last === null ? null : \$last);\n", '',
        array('MemberSyncCommerceTest::test_the_recovery_scan_reaches_an_older_eligible_customer_behind_many_hopeless_candidates')),
    array('MS32-batch-clamp-removed', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        '            $limit = max(1, min(self::RECONCILE_BATCH, $limit));', '            $limit = max(1, $limit);',
        array('MemberSyncCommerceTest::test_the_recovery_scan_reaches_an_older_eligible_customer_behind_many_hopeless_candidates')),
    array('MS33-limit-not-applied', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        "                array(\$this->now()->format('Y-m-d H:i:s.u'), \$cursor[0], \$cursor[0], \$cursor[1], \$limit)", "                array(\$this->now()->format('Y-m-d H:i:s.u'), \$cursor[0], \$cursor[0], \$cursor[1], 1000)",
        array('MemberSyncCommerceTest::test_the_recovery_scan_reaches_an_older_eligible_customer_behind_many_hopeless_candidates')),
    array('MS34-every-reconcile-attempt-audited', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        '        if ($db !== null && ($trigger === self::TRIGGER_CONFIRMATION || $outcome === EVC_Member_Sync_Result::PROVISIONED)) {', '        if ($db !== null) {',
        array('MemberSyncCommerceTest::test_the_recovery_scan_reaches_an_older_eligible_customer_behind_many_hopeless_candidates')),
    array('MS35-cursor-never-wraps', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        '        self::write_cursor(count($rows) < $limit || $last === null ? null : $last);', '        self::write_cursor($last === null ? null : $last);',
        array('MemberSyncCommerceTest::test_the_recovery_scan_reaches_an_older_eligible_customer_behind_many_hopeless_candidates')),
    array('MS36-cursor-ignored-when-read', 'commerce', 'includes/customer/class-evc-club-member-sync.php',
        "        if (is_string(\$value) && preg_match(self::CURSOR_PATTERN, \$value, \$m)) {", '        if (false) {',
        array('MemberSyncCommerceTest::test_the_recovery_scan_reaches_an_older_eligible_customer_behind_many_hopeless_candidates')),
    array('MS37-privileged-capability-dropped', 'disabled', 'includes/customer/class-evc-club-member-sync.php',
        "'manage_options', 'list_users', 'edit_users',", "'manage_options', 'edit_users',",
        array('ClubAccountDirectoryTest::test_a_customer_role_that_gains_a_privileged_capability_makes_its_users_restricted')),
    // ---- STAGE-05C: staff QR scan / administrator revocation (mode redemption) and customer QR (mode customer) ----
    array('QL1-lookup-route-without-the-opt-in', 'enabled', 'includes/staff/class-evc-staff-plugin.php',
        "        if (EVC_Club_Redemption_Feature::enabled()) {\n            (new EVC_Rest_Lookup_Controller(", "        if (true) {\n            (new EVC_Rest_Lookup_Controller(",
        array('ClubRedemptionBackendTest::test_without_the_constant_no_qr_route_is_registered')),
    array('QL2-scan-without-staff-auth', 'redemption', 'includes/staff/class-evc-rest-lookup-controller.php',
        "        return EVC_Staff_Auth::authorize(\$request, EVC_Staff_Role::CAP_LOOKUP);\n    }\n\n    public function lookup(WP_REST_Request \$request) {\n        \$auth = EVC_Staff_Auth::authorize(\$request, EVC_Staff_Role::CAP_LOOKUP);",
        "        return true;\n    }\n\n    public function lookup(WP_REST_Request \$request) {\n        \$auth = true;",
        array('StaffQrLookupTest::test_only_the_staff_account_with_a_nonce_may_scan')),
    array('QL3-frozen-card-shown-active', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "if (\$membership->entitlement_for(\$member['wp_user_id'], \$now)->denial_reason(\$now) !== null) {", 'if (false) {',
        array('StaffQrLookupTest::test_frozen_expired_and_unverified_cards_are_not_active_and_todays_coffee_shows_as_taken')),
    array('QL4-todays-coffee-ignored', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "return \$today === null ? 'active' : 'used_today';", "return 'active';",
        array('StaffQrLookupTest::test_frozen_expired_and_unverified_cards_are_not_active_and_todays_coffee_shows_as_taken')),
    array('QL5-utc-day-instead-of-athens-day', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "EVC_Redemption_Service::BENEFIT_FREE_COFFEE, EVC_Clock::business_date(\$now));", "EVC_Redemption_Service::BENEFIT_FREE_COFFEE, \$now->format('Y-m-d'));",
        array('StaffQrLookupTest::test_frozen_expired_and_unverified_cards_are_not_active_and_todays_coffee_shows_as_taken')),
    array('QL6-whole-first-name-shown-to-staff', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "\$words = preg_split('/\\s+/u', (string) get_user_meta(\$wp_user_id, \$key, true), -1, PREG_SPLIT_NO_EMPTY);",
        "\$words = array((string) get_user_meta(\$wp_user_id, \$key, true));",
        array('StaffQrLookupTest::test_only_the_first_word_of_the_first_name_and_any_key_order')),
    array('QL15-leading-space-loses-the-first-word', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "\$key, true), -1, PREG_SPLIT_NO_EMPTY);", "\$key, true));",
        array('StaffQrLookupTest::test_a_leading_unicode_space_or_invalid_utf8_never_shows_the_whole_name')),
    array('QL16-invalid-utf8-shown-whole', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "            if (!is_array(\$words) || \$words === array()) {\n                continue;\n            }\n",
        "            if (!is_array(\$words)) {\n                return (string) get_user_meta(\$wp_user_id, \$key, true);\n            }\n            if (\$words === array()) {\n                continue;\n            }\n",
        array('StaffQrLookupTest::test_a_leading_unicode_space_or_invalid_utf8_never_shows_the_whole_name')),
    // STAGE-05D: GET /session features.qr_lookup / coffee_redemption.
    array('QL17-session-always-reports-qr-lookup', 'redemption', 'includes/staff/class-evc-rest-session-controller.php',
        "            'qr_lookup' => \$qr,", "            'qr_lookup' => true,",
        array('StaffQrLookupTest::test_the_session_reports_qr_lookup_only_when_every_gate_is_ready')),
    array('QL18-session-coffee-redemption-always-on', 'redemption', 'includes/staff/class-evc-rest-session-controller.php',
        "            'coffee_redemption' => \$qr,", "            'coffee_redemption' => true,",
        array('StaffQrLookupTest::test_the_session_reports_qr_lookup_only_when_every_gate_is_ready')),
    array('QL19-ready-without-the-gates', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "            return \$this->open(true) !== null;", "            return true;",
        array('StaffQrLookupTest::test_the_session_reports_qr_lookup_only_when_every_gate_is_ready')),
    array('QL20-ready-check-logs-every-refusal', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "        if (\$this->quiet) {", "        if (false) {",
        array('StaffQrLookupTest::test_the_session_reports_qr_lookup_only_when_every_gate_is_ready')),
    array('QL21-lookup-ready-means-registered', 'redemption', 'includes/staff/class-evc-rest-lookup-controller.php',
        "            return self::\$registered !== null && self::\$registered->ready() === true;", "            return self::\$registered !== null;",
        array('StaffQrLookupTest::test_the_session_reports_qr_lookup_only_when_every_gate_is_ready')),
    array('QL22-quiet-leaks-into-the-lookup', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "        \$this->quiet = \$quiet;", "        \$this->quiet = true;",
        array('StaffQrLookupTest::test_a_ready_check_reads_no_member_data_and_a_lookup_still_logs_its_refusal')),
    array('QL23-ready-outage-not-throttled', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "            if (get_transient(\$key) !== false) {\n                return;\n            }\n", '',
        array('StaffQrLookupTest::test_the_session_reports_qr_lookup_only_when_every_gate_is_ready')),
    array('QL24-ready-outage-not-logged', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "            if (\$reason === self::REASON_CONNECT || \$reason === self::REASON_SCHEMA) {\n                \$this->log_not_ready(\$reason, \$e);\n            }\n", '',
        array('StaffQrLookupTest::test_the_session_reports_qr_lookup_only_when_every_gate_is_ready')),
    array('QL7-rate-limit-answered-as-not-found', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "                case EVC_Member_Lookup_Result::RATE_LIMITED:\n                    return array('result' => 'rate_limited');", "                case EVC_Member_Lookup_Result::RATE_LIMITED:\n                    return array('result' => 'not_found');",
        array('StaffQrLookupTest::test_ten_failed_scans_block_this_tablet_for_the_window_but_not_another_tablet')),
    array('QL8-migration-003-not-required', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "    const MIN_SCHEMA_VERSION = 3;", "    const MIN_SCHEMA_VERSION = 2;",
        array('StaffQrLookupTest::test_every_missing_piece_is_unavailable_without_a_connection')),
    array('QL9-short-lookup-key-accepted', 'redemption', 'includes/class-evc-club-qr-services.php',
        "return is_string(\$secret) && strlen(\$secret) >= EVC_Lookup_Key_Ring::MIN_SECRET_BYTES;", 'return is_string($secret);',
        array('StaffQrLookupTest::test_every_missing_piece_is_unavailable_without_a_connection')),
    array('QL10-provenance-not-required', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "        if ((\$env['provenance'] ?? null) !== self::PROVENANCE) {\n            return \$this->refuse(self::REASON_PROVENANCE);", "        if (false) {\n            return \$this->refuse(self::REASON_PROVENANCE);",
        array('StaffQrLookupTest::test_every_missing_piece_is_unavailable_without_a_connection')),
    array('QL11-authorizer-answers-any-capability', 'redemption', 'includes/class-evc-club-qr-services.php',
        "return in_array(\$capability, self::ALLOWED, true) && user_can(\$actor->wp_user_id(), \$capability);", 'return user_can($actor->wp_user_id(), $capability);',
        array('StaffQrLookupTest::test_the_wordpress_authorizer_answers_only_the_two_qr_capabilities')),
    array('QL12-revocation-does-nothing', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "                ->revoke(EVC_Qr_Issuance_Requester::administrator(\$admin), \$member['member_public_id']);", "                ->issue(EVC_Qr_Issuance_Requester::administrator(\$admin), 'mem_0');",
        array('StaffQrLookupTest::test_an_administrator_revokes_a_customers_qr_and_the_old_qr_stops_working')),
    // STAGE-05C review (MINOR 2): the revoke route's own refusals are NOT re-checked by the service (an
    // administrator who also carries the staff role holds evc_manage_club), so each has its own mutant. Only the
    // route's evc_manage_club test is backed by the service's re-check through the authorizer (QL11).
    array('QL13-revocation-by-a-staff-role-administrator', 'redemption', 'includes/staff/class-evc-rest-lookup-controller.php',
        "        if (EVC_Staff_Role::has_staff_role(\$user) || !user_can(\$user, EVC_Staff_Role::CAP_MANAGE)) {", "        if (!user_can(\$user, EVC_Staff_Role::CAP_MANAGE)) {",
        array('StaffQrLookupTest::test_revocation_refuses_a_staff_role_administrator_and_an_application_password_call')),
    array('QL14-revocation-by-application-password', 'redemption', 'includes/staff/class-evc-rest-lookup-controller.php',
        "        if (!\$user || !\$user->exists() || did_action('application_password_did_authenticate') > 0) {", "        if (!\$user || !\$user->exists()) {",
        array('StaffQrLookupTest::test_revocation_refuses_a_staff_role_administrator_and_an_application_password_call')),
    array('QC1-new-token-on-every-call', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "                        if (!hash_equals(\$active, EVC_Qr_Token::digest(\$token))) {\n                            continue;", "                        if (true) {\n                            continue;",
        array('CustomerQrTest::test_d22_the_same_token_on_every_device_and_never_read_back_by_get')),
    array('QC2-revocation-keeps-the-old-generation', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        '                $next = self::next_generation($store, $secret, $member[\'member_public_id\'], $generation);', '                $next = max(1, $generation);',
        array('CustomerQrTest::test_d22_only_an_administrators_revocation_gives_a_new_token_and_it_then_stays')),
    array('QD1-secret-not-required', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        '        if ($needs_secret && !EVC_Qr_Token::is_derivation_secret($env[\'qr_secret\'] ?? null, $env[\'lookup_key\'] ?? null)) {', '        if (false) {',
        array('CustomerQrTest::test_d22_without_a_valid_secret_the_route_fails_closed_before_any_connection')),
    array('QD2-lookup-key-accepted-as-qr-secret', 'customer', 'includes/class-evc-qr-token.php',
        '        return !(is_string($lookup_secret) && hash_equals($lookup_secret, $secret));', '        return true;',
        array('CustomerQrTest::test_d22_without_a_valid_secret_the_route_fails_closed_before_any_connection')),
    array('QD3-short-qr-secret-accepted', 'customer', 'includes/class-evc-qr-token.php',
        '        if (!is_string($secret) || strlen($secret) < self::MIN_SECRET_BYTES) {', '        if (!is_string($secret) || strlen($secret) < 1) {',
        array('CustomerQrTest::test_d22_without_a_valid_secret_the_route_fails_closed_before_any_connection')),
    array('QD4-token-not-bound-to-the-member', 'customer', 'includes/class-evc-qr-token.php',
        'self::DERIVATION_CONTEXT . $member_public_id . \'|\' . $generation', 'self::DERIVATION_CONTEXT . \'|\' . $generation',
        array('CustomerQrTest::test_d22_a_member_never_receives_another_members_token')),
    array('QD5-older-random-token-kept', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        '                    $store->rotate($member[\'id\'], $active, EVC_Qr_Token::digest($token), $now);', '                    if ($active !== null) { return array(\'result\' => \'concurrent_change\'); }
                    $store->rotate($member[\'id\'], $active, EVC_Qr_Token::digest($token), $now);',
        array('CustomerQrTest::test_d22_an_older_random_token_is_replaced_by_the_stable_one_exactly_once')),
    array('QC3-provenance-not-required', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "        if ((\$env['provenance'] ?? null) !== self::PROVENANCE) {\n            return \$this->refuse(self::REASON_PROVENANCE);", "        if (false) {\n            return \$this->refuse(self::REASON_PROVENANCE);",
        array('CustomerQrTest::test_every_missing_piece_is_unavailable_without_a_connection')),
    array('QC4-schema-not-required', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "    const MIN_SCHEMA_VERSION = 2;", "    const MIN_SCHEMA_VERSION = 1;",
        array('CustomerQrTest::test_every_missing_piece_is_unavailable_without_a_connection')),
    array('QC5-disabled-member-shown-without-qr', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "            if (\$member['status'] !== 'enabled') {\n                return array('state' => 'member_disabled');\n            }\n            \$hash", "            if (false) {\n                return array('state' => 'member_disabled');\n            }\n            \$hash",
        array('CustomerQrTest::test_only_an_existing_enabled_member_and_only_their_own_qr')),
    array('QC6-replace-not-validated', 'customer', 'includes/customer/class-evc-rest-me-qr-controller.php',
        " || (array_key_exists('replace', \$body) && !is_bool(\$body['replace']))) {", ') {',
        array('CustomerQrTest::test_only_an_existing_enabled_member_and_only_their_own_qr')),
    array('QC7-customer-route-without-the-provenance-gate', 'customer', 'includes/customer/class-evc-customer-plugin.php',
        "        if (EVC_Customer_Qr_Backend::provenance_recorded()) {", '        if (true) {',
        array('CustomerQrTest::test_without_the_provenance_constant_no_qr_route_exists')),
    array('MS28-end-to-end-without-the-member-row', 'commerce_redeem', 'includes/customer/class-evc-wc-completion-confirmer.php',
        "        \$this->sync_member(\$r, \$customer);\n        return \$r;\n    }\n\n    /**\n     * STAGE-05B: once", "        return \$r;\n    }\n\n    /**\n     * STAGE-05B: once",
        array('MemberSyncRedeemTest::test_a_completion_confirmed_in_woocommerce_lets_staff_redeem_once_per_athens_day')),
    // STAGE-06 (FW1-FW16): FluentCRM tag sync wiring - flag, gate, construction guard, end-of-request sync, request cap,
    // reconcile lock / bound, held-back gate, class-name-only logging, administrator-only notice, gateway surface.
    array('FW1-flag-accepts-truthy-values', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-feature.php',
        '        return $value === true;', '        return (bool) $value;',
        array('FluentcrmTagSyncWpTest::test_the_flag_is_on_only_for_boolean_true')),
    array('FW2-flag-on-when-undefined', 'disabled', 'includes/fluentcrm/class-evc-fluentcrm-feature.php',
        '        return defined(self::CONSTANT) && self::is_enabled_value(constant(self::CONSTANT));', '        return true;',
        array('FluentcrmOffTest::test_off_by_default_nothing_is_hooked_or_scheduled')),
    array('FW3-boot-gate-removed', 'disabled', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '        if (!EVC_Fluentcrm_Feature::enabled()) {
            return;
        }
        $seams', '        $seams',
        array('FluentcrmOffTest::test_off_by_default_nothing_is_hooked_or_scheduled')),
    array('FW4-gateway-constructible-when-off', 'disabled', 'includes/fluentcrm/class-evc-fluentcrm-api-gateway.php',
        '        EVC_Fluentcrm_Feature::assert_constructible(__CLASS__);
', '',
        array('FluentcrmOffTest::test_the_gateway_refuses_construction_while_off')),
    array('FW5-synced-inside-the-event', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '            self::$queue[$wp_user_id] = true; // beyond the cap', '            self::$queue[$wp_user_id] = true; self::flush(); // beyond the cap',
        array('FluentcrmTagSyncWpTest::test_a_level_change_is_synced_at_the_end_of_the_request')),
    array('FW6-request-cap-removed', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        'if ($wp_user_id > 0 && count(self::$queue) < self::MAX_PER_REQUEST) {', 'if ($wp_user_id > 0) {',
        array('FluentcrmTagSyncWpTest::test_a_request_syncs_at_most_twenty_members')),
    array('FW7-end-of-request-sync-not-hooked', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '        add_action(\'shutdown\', array(__CLASS__, \'flush\'), self::EVENT_PRIORITY, 0);
', '',
        array('FluentcrmTagSyncWpTest::test_the_hooks_are_the_lifecycle_events')),
    array('FW8-lock-ignored', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '            if (!is_string($old) || (int) strstr($old . \'|\', \'|\', true) > $now) {', '            if (!is_string($old)) {',
        array('FluentcrmTagSyncWpTest::test_reconcile_is_lock_protected')),
    array('FW9-reconcile-unbounded', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '            while ($done < self::MAX_PER_RUN) {', '            while (true) {',
        array('FluentcrmTagSyncWpTest::test_reconcile_is_batched_bounded_resumable_and_idempotent')),
    array('FW10-reconcile-runs-when-held-back', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '        if (self::$sync->verify() !== null) {
            self::log_problem(); // held back: no FluentCRM write, the cursor', '        if (false) {
            self::log_problem(); // held back: no FluentCRM write, the cursor',
        array('FluentcrmTagSyncWpTest::test_a_renamed_tag_holds_every_write_back_with_a_notice_and_a_class_name_log')),
    array('FW11-lock-not-released', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '            self::release_lock($lock);
', '',
        array('FluentcrmTagSyncWpTest::test_reconcile_is_batched_bounded_resumable_and_idempotent')),
    array('FW12-log-carries-the-message', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '        self::log_once(get_class($e));', '        self::log_once($e->getMessage());',
        array('FluentcrmTagSyncWpTest::test_reconcile_survives_a_failing_member_list')),
    array('FW13-notice-for-every-user', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '    public static function notice(): void {
        if (!current_user_can(self::CAPABILITY)) {', '    public static function notice(): void {
        if (false) {',
        array('FluentcrmTagSyncWpTest::test_without_the_membership_source_nothing_is_hooked_and_the_administrator_is_told')),
    array('FW14-gateway-reads-numeric-strings-as-ids', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-api-gateway.php',
        '        if (strpos($email, \'@\') === false) {', '        if (false) {',
        array('FluentcrmTagSyncWpTest::test_the_gateway_uses_only_the_documented_surface')),
    array('FW15-gateway-version-unchecked', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-api-gateway.php',
        ' && version_compare($version, self::MIN_VERSION, \'>=\');', ';',
        array('FluentcrmTagSyncWpTest::test_the_gateway_uses_only_the_documented_surface')),
    array('FW16-source-not-required', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '            if ($commerce === null || !defined(\'EVC_CLUB_PAYMENT_PROVENANCE\') || constant(\'EVC_CLUB_PAYMENT_PROVENANCE\') !== \'club_db_v1\' || EVC_Db_Config::from_constants() === null) {
                return array(\'sync\' => null, \'problem\' => self::PROBLEM_SOURCE', '            if (false) {
                return array(\'sync\' => null, \'problem\' => self::PROBLEM_SOURCE',
        array('FluentcrmTagSyncWpTest::test_without_the_membership_source_nothing_is_hooked_and_the_administrator_is_told')),
    // STAGE-06 round 2 (FW17-FW21): the atomic, token-owned reconcile lock and the retry after a failure;
    // (FC1-FC2, mode commerce_fluentcrm): the default member query and the order events on the real stack.
    array('FW17-stale-takeover-unconditional', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        'SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine, self::LOCK_OPTION, $old));', 'SET option_value = %s WHERE option_name = %s", $mine, self::LOCK_OPTION));',
        array('FluentcrmTagSyncWpTest::test_two_runs_racing_for_a_stale_lock_cannot_both_win')),
    array('FW18-release-not-owner-checked', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        'DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, $mine));', 'DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION));',
        array('FluentcrmTagSyncWpTest::test_two_acquirers_never_both_hold_the_lock')),
    array('FW19-insert-result-ignored', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '        $won = (int) $wpdb->rows_affected === 1;
        if (!$won) {', '        $won = true;
        if (!$won) {',
        array('FluentcrmTagSyncWpTest::test_two_acquirers_never_both_hold_the_lock')),
    array('FW20-retries-unbounded', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '        if ($n > self::MAX_RETRIES || wp_next_scheduled(self::CONTINUE_HOOK)) {', '        if (wp_next_scheduled(self::CONTINUE_HOOK)) {',
        array('FluentcrmTagSyncWpTest::test_retries_after_failures_are_bounded_with_backoff')),
    array('FW21-failure-drops-the-counts', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '            update_option(self::STATUS_OPTION, $status, false);
            self::schedule_retry();', '            self::schedule_retry();',
        array('FluentcrmTagSyncWpTest::test_a_failure_midway_keeps_the_counts_and_the_cursor')),
    array('FC1-member-query-misses-order-only-customers', 'commerce_fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        'WHERE membership_id = %d UNION {$customers}) x', 'WHERE membership_id = %d AND %s <> \'\') x',
        array('FluentcrmCommerceTest::test_the_reconcile_finds_order_only_customers_and_paying_members')),
    array('FC2-order-status-events-not-hooked', 'commerce_fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '            add_action(\'woocommerce_order_status_\' . $status, array(__CLASS__, \'note_order\'), self::EVENT_PRIORITY, 1);
', '',
        array('FluentcrmCommerceTest::test_an_on_hold_bacs_order_is_pending_and_its_cancellation_leaves_inactive_not_pending')),
    // STAGE-06 round 3 (FW23-FW28): bounded retries with backoff, the per-batch lock refresh; (FC3) retiring only on the voided evidence, real stack.
    array('FW23-failure-not-retried', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '            self::schedule_retry();
', '',
        array('FluentcrmTagSyncWpTest::test_reconcile_survives_a_failing_member_list')),
    array('FW24-retries-without-backoff', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        'self::CONTINUE_DELAY * (1 << ($n - 1))', 'self::CONTINUE_DELAY',
        array('FluentcrmTagSyncWpTest::test_retries_after_failures_are_bounded_with_backoff')),
    array('FW25-daily-run-keeps-the-spent-budget', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '        delete_option(self::RETRY_OPTION);
        return self::reconcile();', '        return self::reconcile();',
        array('FluentcrmTagSyncWpTest::test_retries_after_failures_are_bounded_with_backoff')),
    array('FW26-lock-never-refreshed', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '                $lock = self::refresh_lock($lock);
', '',
        array('FluentcrmTagSyncWpTest::test_the_lock_is_refreshed_after_every_batch_and_a_lost_lock_stops_the_run')),
    array('FW27-lost-lock-ignored', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '                if ($lock === null) {
                    break;
                }
', '',
        array('FluentcrmTagSyncWpTest::test_the_lock_is_refreshed_after_every_batch_and_a_lost_lock_stops_the_run')),
    array('FW28-refresh-takes-any-lock', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        'SET option_value = %s WHERE option_name = %s AND option_value = %s", $next, self::LOCK_OPTION, $mine));', 'SET option_value = %s WHERE option_name = %s", $next, self::LOCK_OPTION));',
        array('FluentcrmTagSyncWpTest::test_the_lock_is_refreshed_after_every_batch_and_a_lost_lock_stops_the_run')),
    array('FC3-retires-without-the-voided-evidence', 'commerce_fluentcrm', 'includes/class-evc-fluentcrm-tags.php',
        '                if (!in_array(self::VOIDED_FLAG, $entitlement->diagnostic_flags(), true)) {', '                if (false) {',
        array('FluentcrmCommerceTest::test_an_outsider_tagged_by_hand_who_buys_something_else_is_never_touched')),
    // STAGE-07 (FW29-FW30): accepted STAGE-06 nits - no writes after a lost lock; a refresh DB error is a failed run.
    array('FW29-lost-lock-still-writes-status', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '                return $done;
            }
            if ($finished) {', '            }
            if ($finished) {',
        array('FluentcrmTagSyncWpTest::test_the_lock_is_refreshed_after_every_batch_and_a_lost_lock_stops_the_run')),
    array('FW30-refresh-db-error-taken-as-lost-lock', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '        if ($wpdb->last_error !== \'\') {
            self::forget_cached_lock();
            // STAGE-07 nit', '        if (false) {
            self::forget_cached_lock();
            // STAGE-07 nit',
        array('FluentcrmTagSyncWpTest::test_a_database_error_while_refreshing_the_lock_schedules_one_bounded_follow_up')),
    // STAGE-07 round 2 (FW31): the cursor is written only AFTER the lock was refreshed (never after a lost lock).
    array('FW31-cursor-written-before-the-refresh', 'fluentcrm', 'includes/fluentcrm/class-evc-fluentcrm-plugin.php',
        '                $lock = self::refresh_lock($lock);
                if ($lock === null) {
                    break;
                }
                $status[\'current\'] = self::add_counts($status[\'current\'], $counts);
                update_option(self::CURSOR_OPTION, $cursor, false);', '                update_option(self::CURSOR_OPTION, $cursor, false);
                $lock = self::refresh_lock($lock);
                if ($lock === null) {
                    break;
                }
                $status[\'current\'] = self::add_counts($status[\'current\'], $counts);',
        array('FluentcrmTagSyncWpTest::test_the_lock_is_refreshed_after_every_batch_and_a_lost_lock_stops_the_run')),
    // STAGE-07 (OB1-OB18, mode onboarding / disabled; OC1-OC5, mode commerce_onboarding): in-store onboarding.
    array('OB1-flag-accepts-truthy-values', 'onboarding', 'includes/onboarding/class-evc-onboarding-feature.php',
        '        return $value === true;', '        return (bool) $value;',
        array('OnboardingTest::test_the_flag_needs_both_constants_as_boolean_true')),
    array('OB3-boot-gate-removed', 'disabled', 'includes/onboarding/class-evc-onboarding-plugin.php',
        '        if (!EVC_Onboarding_Feature::enabled()) {
            return;
        }
        $seams', '        $seams',
        array('OnboardingOffTest::test_off_by_default_nothing_exists')),
    array('OB4-registration-constructible-when-off', 'disabled', 'includes/onboarding/class-evc-onboarding-registration.php',
        '        EVC_Onboarding_Feature::assert_constructible(__CLASS__);
', '',
        array('OnboardingOffTest::test_the_classes_refuse_construction_while_off')),
    array('OB5-honeypot-ignored', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '        if (!is_string($honeypot) || $honeypot !== \'\') {', '        if (false) {',
        array('OnboardingTest::test_the_honeypot_creates_nothing')),
    array('OB6-email-taken-as-user-name-not-checked', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        ' || username_exists($email) !== false', '',
        array('OnboardingTest::test_an_existing_email_is_never_attached_or_revealed')),
    array('OB7-rate-limit-not-enforced', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        'if (EVC_Onboarding_Rules::blocked($this->read(\'f\', $key), $now, self::WINDOW_SECONDS, self::MAX_FAILURES)', 'if (false',
        array('OnboardingTest::test_ten_failures_in_five_minutes_block_the_address')),
    array('OB8-invalid-input-not-counted', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '            $this->count_failure_of($key, $network, $now);
            return array(\'outcome\' => self::INVALID', '            return array(\'outcome\' => self::INVALID',
        array('OnboardingTest::test_ten_failures_in_five_minutes_block_the_address')),
    array('OB9-origin-not-checked', 'onboarding', 'includes/onboarding/class-evc-rest-join-controller.php',
        '        if (!self::same_origin($request)) {', '        if (false) {',
        array('OnboardingTest::test_a_bad_nonce_or_another_origin_is_refused')),
    array('OB11-signed-in-may-register-again', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '        if (is_user_logged_in()) {
            return array(\'outcome\' => self::SIGNED_IN);', '        if (false) {
            return array(\'outcome\' => self::SIGNED_IN);',
        array('OnboardingTest::test_a_new_account_is_a_signed_in_customer_with_exactly_what_was_typed')),
    array('OB12-terms-accepted-without-true', 'onboarding', 'includes/onboarding/class-evc-rest-join-controller.php',
        '($body[\'accept\'] ?? null) !== true', 'empty($body[\'accept\'])',
        array('OnboardingTest::test_terms_are_recorded_with_their_version_only_for_the_customer_themself')),
    array('OB13-terms-version-not-checked', 'onboarding', 'includes/onboarding/class-evc-onboarding-handoff.php',
        '        return is_array($meta) && ($meta[\'version\'] ?? null) === EVC_Onboarding_Rules::TERMS_VERSION;', '        return is_array($meta);',
        array('OnboardingTest::test_terms_are_recorded_with_their_version_only_for_the_customer_themself')),
    array('OB14-poster-for-any-account', 'onboarding', 'includes/onboarding/class-evc-onboarding-shell.php',
        '        if (!self::may_show_poster($user)) {', '        if (false) {',
        array('OnboardingTest::test_the_poster_is_for_the_shop_only_and_encodes_only_the_join_url')),
    array('OB15-poster-carries-a-nonce', 'onboarding', 'includes/onboarding/class-evc-onboarding-shell.php',
        '        $config = array(\'mode\' => \'poster\', \'joinUrl\' => self::join_url(true), \'appVersion\' => EVC_CLUB_VERSION);', '        $config = array(\'mode\' => \'poster\', \'joinUrl\' => self::join_url(true), \'appVersion\' => EVC_CLUB_VERSION, \'nonce\' => wp_create_nonce(\'wp_rest\'));',
        array('OnboardingTest::test_the_poster_is_for_the_shop_only_and_encodes_only_the_join_url')),
    array('OB16-other-hosts-are-same-site', 'onboarding', 'includes/onboarding/class-evc-onboarding-shell.php',
        ' || strtolower($parts[\'host\']) !== strtolower($site[\'host\'])', '',
        array('OnboardingTest::test_redirect_parameters_are_never_used')),
    array('OB17-staff-account-may-join', 'onboarding', 'includes/onboarding/class-evc-onboarding-shell.php',
        '        if (EVC_Customer_Auth::check_customer($user) !== null) {
            return \'not_customer\';', '        if (false) {
            return \'not_customer\';',
        array('OnboardingTest::test_the_steps_of_a_signed_in_account')),
    array('OB18-store-marker-dropped', 'onboarding', 'includes/onboarding/class-evc-onboarding-shell.php',
        '        return $from_store ? add_query_arg(\'src\', self::STORE_MARKER, $url) : $url;', '        return $url;',
        array('OnboardingTest::test_the_poster_is_for_the_shop_only_and_encodes_only_the_join_url')),
    // STAGE-07 round 2 (OB19-OB27): success caps, atomic counters, the nonce rule, IPv6 /64, never page-cached.
    // Round 3: no counting call exists any more for a refused request, so OB19 now drops the missing-nonce refusal.
    array('OB19-missing-nonce-accepted', 'onboarding', 'includes/onboarding/class-evc-rest-join-controller.php',
        '        if (!self::anonymous_nonce_ok($request)) {', '        if (false) {',
        array('OnboardingTest::test_a_bad_nonce_or_another_origin_is_refused')),
    // OB20 retired in round 3 (R4): an origin refusal is no longer counted, so there is no counting call to remove;
    // the test asserts 0 failures after two origin refusals.
    array('OB21-client-success-cap-ignored', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        ' > self::max_per_client_hour()', ' > 1000',
        array('OnboardingTest::test_successes_are_capped_per_client_and_in_total')),
    array('OB22-total-success-cap-ignored', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        ' > self::max_per_hour()', ' > 1000',
        array('OnboardingTest::test_successes_are_capped_per_client_and_in_total')),
    array('OB23-counter-window-never-ends', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        'IF(CAST(SUBSTRING_INDEX(option_value, \'|\', -1) AS UNSIGNED) <= %d, %s, ', 'IF(0 AND %d, %s, ',
        array('OnboardingTest::test_ten_failures_in_five_minutes_block_the_address')),
    array('OB24-counter-read-modify-write', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '        $fresh = \'1|\' . $now;
        $wpdb->query(', '        $fresh = \'1|\' . $now;
        $old = $this->read($bucket, $key);
        if ($old !== null) {
            $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", ($old[0] + 1) . \'|\' . $old[1], $name));
            return $old[0] + 1;
        }
        $wpdb->query(',
        array('OnboardingTest::test_each_counted_event_is_one_atomic_statement_never_a_transient')),
    array('OB25-ipv6-counted-per-address', 'onboarding', 'includes/class-evc-onboarding-rules.php',
        '\'v6|\' . bin2hex(substr($packed, 0, 8))', '\'v6|\' . bin2hex($packed)',
        array('OnboardingTest::test_an_ipv6_client_counts_by_its_64_network')),
    array('OB26-page-cache-not-told', 'onboarding', 'includes/onboarding/class-evc-onboarding-shell.php',
        '        self::no_page_cache();
', '',
        array('OnboardingTest::test_the_pages_are_never_page_cached')),
    array('OB27-no-cache-headers-dropped', 'onboarding', 'includes/onboarding/class-evc-onboarding-shell.php',
        '        foreach (wp_get_nocache_headers() as $name => $value) {', '        foreach (array() as $name => $value) {',
        array('OnboardingTest::test_the_pages_are_never_page_cached')),
    // STAGE-07 round 3 (OB29-OB34): the /48 cap, the total-cap alert, the bounded counter rows.
    array('OB29-ipv6-48-cap-ignored', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        ' > self::max_per_network_hour()', ' > 1000',
        array('OnboardingTest::test_an_ipv6_48_has_its_own_aggregate_cap')),
    array('OB30-total-cap-never-alerted', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '            $this->alert_total_cap($now);
', '',
        array('OnboardingTest::test_successes_are_capped_per_client_and_in_total')),
    array('OB31-alert-on-every-refusal', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '\'total-cap\', self::SUCCESS_WINDOW_SECONDS, $now) !== 1) {', '\'total-cap\', self::SUCCESS_WINDOW_SECONDS, $now) !== 1 && false) {',
        array('OnboardingTest::test_successes_are_capped_per_client_and_in_total')),
    array('OB32-failure-rows-unbounded', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '        if (!$existing_only) {', '        if (true) {',
        array('OnboardingTest::test_the_failure_rows_are_bounded_and_never_close_sign_up')),
    // Round 4 (B1): the ceiling must never close sign-up (the round-3 behaviour is now the mutant).
    array('OB33-sign-up-closed-at-the-ceiling', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '        // The failure-row ceiling is deliberately NOT consulted here (round 4, B1).
', '        if ($this->failure_rows_full($now)) {
            return array(\'outcome\' => self::TRY_LATER);
        }
',
        array('OnboardingTest::test_the_failure_rows_are_bounded_and_never_close_sign_up')),
    array('OB34-cleanup-errors-logged', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '$was = $wpdb->suppress_errors(true);', '$was = $wpdb->suppress_errors(false);',
        array('OnboardingTest::test_the_failure_rows_are_bounded_and_never_close_sign_up')),
    // STAGE-07 round 4 (OB35-OB38, B1): /48 failures, expired failure rows, the row-ceiling alert.
    array('OB35-ipv6-48-failures-not-blocking', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        ' || ($network !== \'\' && EVC_Onboarding_Rules::blocked(', ' || (false && EVC_Onboarding_Rules::blocked(',
        array('OnboardingTest::test_failures_are_also_limited_per_ipv6_48')),
    array('OB36-ipv6-48-failures-not-counted', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '            $this->count_in(\'m\', $network, $now, $full);
', '',
        array('OnboardingTest::test_failures_are_also_limited_per_ipv6_48')),
    array('OB37-expired-failure-rows-kept', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        'foreach (array(\'f_\', \'m_\') as $bucket) {', 'foreach (array() as $bucket) {',
        array('OnboardingTest::test_the_failure_rows_are_bounded_and_never_close_sign_up')),
    array('OB38-row-ceiling-never-alerted', 'onboarding', 'includes/onboarding/class-evc-onboarding-registration.php',
        '            $this->alert_rows_full($now);
', '',
        array('OnboardingTest::test_the_failure_rows_are_bounded_and_never_close_sign_up')),
    array('OB28-guard-constructible-when-off', 'disabled', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        EVC_Onboarding_Feature::assert_constructible(__CLASS__);
', '',
        array('OnboardingOffTest::test_the_checkout_guard_refuses_construction_while_off')),
    array('OC1-open-order-not-checked', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-handoff.php',
        '            if ($this->has_open_club_order($user_id)) {
                return self::NEXT_MEMBER;', '            if (false) {
                return self::NEXT_MEMBER;',
        array('OnboardingCommerceTest::test_an_ended_membership_with_a_waiting_renewal_order_is_not_sent_to_pay_twice')),
    array('OC2-active-member-sent-to-pay', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-handoff.php',
        'const MEMBER_STATES = array(EVC_Customer_Membership::ACTIVE, ', 'const MEMBER_STATES = array(',
        array('OnboardingCommerceTest::test_a_signed_in_active_member_goes_straight_to_the_member_area')),
    // Round 2: OC3 restored (the order query is the ONLY customer filter now), OC6 (every open order is read).
    array('OC3-any-customers-order-counts', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-handoff.php',
        '\'customer_id\' => $user_id, \'status\' => self::OPEN_STATUSES', '\'status\' => self::OPEN_STATUSES',
        array('OnboardingCommerceTest::test_another_customers_open_order_never_counts')),
    array('OC6-only-fifty-open-orders-read', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-handoff.php',
        '\'limit\' => -1, \'return\' => \'ids\'', '\'limit\' => 50, \'return\' => \'ids\'',
        array('OnboardingCommerceTest::test_a_waiting_renewal_behind_fifty_open_orders_of_other_products_is_found')),
    array('OC4-any-product-counts', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-handoff.php',
        ' && (int) $item->get_product_id() === $this->config->product_id', '',
        array('OnboardingCommerceTest::test_a_cancelled_order_or_an_order_of_something_else_leaves_the_offer_open')),
    array('OC5-checkout-without-terms', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-handoff.php',
        '        return self::terms_accepted($user_id) ? self::NEXT_CHECKOUT : self::NEXT_TERMS;', '        return self::NEXT_CHECKOUT;',
        array('OnboardingCommerceTest::test_from_the_tablet_qr_to_the_member_qr')),
    // STAGE-07 round 2 (OG1-OG13, mode commerce_onboarding): the Club rules on WooCommerce's own cart and checkout.
    array('OG1-every-gateway-for-the-club', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        return isset($gateways[self::GATEWAY]) ? array(self::GATEWAY => $gateways[self::GATEWAY]) : array();', '        return $gateways;',
        array('OnboardingCommerceTest::test_bank_transfer_is_the_only_gateway_for_the_club_and_none_without_it')),
    array('OG2-other-gateways-when-bacs-is-off', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        ' ? array(self::GATEWAY => $gateways[self::GATEWAY]) : array();', ' ? array(self::GATEWAY => $gateways[self::GATEWAY]) : $gateways;',
        array('OnboardingCommerceTest::test_bank_transfer_is_the_only_gateway_for_the_club_and_none_without_it')),
    array('OG3-no-greek-reason-without-bacs', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        return $this->club_in_cart() ? self::NO_BACS : $message;', '        return $message;',
        array('OnboardingCommerceTest::test_bank_transfer_is_the_only_gateway_for_the_club_and_none_without_it')),
    array('OG4-club-into-a-mixed-cart', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '(($adding_club && $cart_has_other) || ', '((false) || ',
        array('OnboardingCommerceTest::test_the_cart_takes_the_club_product_alone_and_never_twice')),
    array('OG5-other-products-into-a-club-cart', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        ' || (!$adding_club && $cart_has_club)) {', ') {',
        array('OnboardingCommerceTest::test_the_cart_takes_the_club_product_alone_and_never_twice')),
    array('OG6-second-order-into-the-cart', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        if ($adding_club && is_user_logged_in() && $this->handoff->blocks_new_order(get_current_user_id())) {', '        if (false) {',
        array('OnboardingCommerceTest::test_the_cart_takes_the_club_product_alone_and_never_twice')),
    array('OG7-mixed-checkout-accepted', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '            $errors->add(\'evc_club_mixed_cart\', self::MIXED);
', '',
        array('OnboardingCommerceTest::test_the_checkout_refuses_a_mixed_cart_a_guest_and_a_second_order')),
    array('OG8-guest-club-checkout-accepted', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '            if (!$creating) {', '            if (false) {',
        array('OnboardingCommerceTest::test_the_checkout_refuses_a_mixed_cart_a_guest_and_a_second_order')),
    array('OG9-second-order-at-the-checkout', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        if ($this->handoff->blocks_new_order($user)) {', '        if (false) {',
        array('OnboardingCommerceTest::test_the_checkout_refuses_a_mixed_cart_a_guest_and_a_second_order', 'OnboardingCommerceTest::test_the_block_checkout_refuses_a_mixed_cart_a_second_order_and_a_guest_without_an_account')),
    array('OG10-active-member-may-not-renew', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-handoff.php',
        '        return in_array($state, array(EVC_Customer_Membership::PENDING_PAYMENT, EVC_Customer_Membership::UNVERIFIED), true);', '        return true;',
        array('OnboardingCommerceTest::test_the_cart_takes_the_club_product_alone_and_never_twice')),
    array('OG11-guard-never-hooked', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-plugin.php',
        '        self::$parts[\'guard\']->register();
', '',
        array('OnboardingCommerceTest::test_the_cart_takes_the_club_product_alone_and_never_twice', 'OnboardingCommerceTest::test_bank_transfer_is_the_only_gateway_for_the_club_and_none_without_it')),
    array('OG12-cart-lines-not-read', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '                $ids[] = (int) ($line[\'product_id\'] ?? 0);', '                $ids[] = 0;',
        array('OnboardingCommerceTest::test_the_guard_reads_the_real_woocommerce_cart')),
    // STAGE-07 round 3 (OG14-OG17, R1): the Block Checkout through the real Store API.
    array('OG14-store-api-cart-rules-ignored', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        if ($errors instanceof WP_Error && $this->club_in_cart()) {', '        if (false) {',
        array('OnboardingCommerceTest::test_the_block_checkout_refuses_a_mixed_cart_a_second_order_and_a_guest_without_an_account')),
    array('OG15-store-api-guest-accepted', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        if (!$creates) {', '        if (false) {',
        array('OnboardingCommerceTest::test_the_block_checkout_refuses_a_mixed_cart_a_second_order_and_a_guest_without_an_account')),
    array('OG16-store-api-create-account-ignored', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        ' || filter_var($request[\'create_account\'], FILTER_VALIDATE_BOOLEAN));', ');',
        array('OnboardingCommerceTest::test_the_block_checkout_refuses_a_mixed_cart_a_second_order_and_a_guest_without_an_account')),
    // STAGE-07 round 4 (OG18, G1): paying an existing order through the Store API reads that order. (Not ending the
    // context in rest_request_after_callbacks is not a mutant: the next request's rest_request_before_callbacks resets it.)
    array('OG18-pay-for-order-reads-the-cart', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        if ($this->paying !== null) {', '        if (false) {',
        array('OnboardingCommerceTest::test_paying_an_existing_club_order_through_the_store_api_is_bank_transfer_only')),
    // STAGE-08 (AT1-AT17, modes disabled / admin_tools; ATC1-ATC2, mode commerce_admin_tools): the Club admin pages.
    array('AT1-flag-accepts-truthy-values', 'disabled', 'includes/admin/class-evc-admin-tools-feature.php',
        '        return $value === true;', '        return (bool) $value;',
        array('AdminToolsOffTest::test_off_by_default_nothing_exists')),
    array('AT2-boot-gate-removed', 'disabled', 'includes/admin/class-evc-admin-tools-plugin.php',
        '        if (!EVC_Admin_Tools_Feature::enabled()) {
            return;
        }
', '',
        array('AdminToolsOffTest::test_off_by_default_nothing_exists')),
    array('AT3-service-constructible-when-off', 'disabled', 'includes/admin/class-evc-staff-account-service.php',
        '        EVC_Admin_Tools_Feature::assert_constructible(__CLASS__);
', '',
        array('AdminToolsOffTest::test_the_classes_refuse_construction_while_off')),
    array('AT4-club-capability-not-required', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        ' && user_can($user, EVC_Staff_Role::CAP_MANAGE)', '',
        array('StaffAccountAdminTest::test_nobody_but_a_club_administrator_may_act')),
    array('AT6-second-shared-account-created', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '        if ($this->accounts() !== array()) {', '        if (false) {',
        array('StaffAccountAdminTest::test_the_shared_account_is_created_once_with_the_staff_role_only')),
    array('AT7-nonce-not-checked', 'admin_tools', 'includes/admin/class-evc-staff-account-page.php',
        '        if (wp_verify_nonce($nonce, self::nonce_action($action, $user)) === false) {', '        if (false) {',
        array('StaffAccountAdminTest::test_a_missing_or_wrong_nonce_changes_nothing')),
    array('AT8-new-password-keeps-sessions', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '        wp_set_password($password, $user_id);
        WP_Session_Tokens::get_instance($user_id)->destroy_all();
', '        wp_set_password($password, $user_id);
',
        array('StaffAccountAdminTest::test_a_new_password_is_strong_shown_once_and_signs_the_tablet_out')),
    array('AT9-password-for-any-account', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '        if (!$this->is_staff($user_id)) {
            return $this->done(\'password\'', '        if (false) {
            return $this->done(\'password\'',
        array('StaffAccountAdminTest::test_only_staff_accounts_can_be_targeted')),
    array('AT10-over-privileged-account-left-enabled', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '            update_user_meta($user_id, EVC_Staff_Auth::DISABLED_META, \'1\');
', '',
        array('StaffAccountAdminTest::test_an_account_given_more_than_the_staff_role_stays_disabled')),
    array('AT11-refusals-not-audited', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '        $this->audit($action, $target, self::FORBIDDEN);
', '',
        array('StaffAccountAdminTest::test_nobody_but_a_club_administrator_may_act')),
    array('AT12-weak-password-accepted', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        'strlen($password) >= 20 && ', '',
        array('StaffAccountAdminTest::test_the_shared_account_is_created_once_with_the_staff_role_only')),
    array('AT13-schema-behind-target-reads-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '$applied >= $target ? self::OK : self::WRONG', 'self::OK',
        array('ReadinessTest::test_the_club_database_missing_unreachable_or_at_the_target_schema')),
    array('AT14-proxy-header-values-shown', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '                $headers[] = substr($h, 5);', '                $headers[] = substr($h, 5) . \'=\' . $this->server[$h];',
        array('ReadinessTest::test_the_server_checks_show_names_never_values')),
    array('AT15-any-timezone-reads-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '\'Ζώνη ώρας του ιστότοπου\', $zone === EVC_Membership_Calendar::ZONE ? self::OK : self::WRONG,', '\'Ζώνη ώρας του ιστότοπου\', self::OK,',
        array('ReadinessTest::test_the_server_checks_show_names_never_values')),
    array('AT16-duplicate-accounts-read-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '        if (count($accounts) > 1) {
            return array(self::row(\'staff_account\'', '        if (false) {
            return array(self::row(\'staff_account\'',
        array('StaffAccountAdminTest::test_more_than_one_shared_account_is_a_warning_and_nothing_is_deleted')),
    array('AT17-last-login-of-anyone', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '        if (EVC_Staff_Role::has_staff_role($user)) {
            update_user_meta((int) $user->ID, self::LAST_LOGIN_META', '        if (true) {
            update_user_meta((int) $user->ID, self::LAST_LOGIN_META',
        array('StaffAccountAdminTest::test_the_last_sign_in_time_is_recorded_without_any_address')),
    // STAGE-08 round 2 (AT18-AT30, mode admin_tools): readiness provenance / lookup key / unreadable ledger, the
    // not-restricted refusals, the bound nonce, the no-store header and the bounded password generator.
    array('AT18-provenance-any-value-reads-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '        return $value === self::PROVENANCE_VALUE ? self::OK : self::WRONG;', '        return self::OK;',
        array('ReadinessTest::test_the_payment_provenance_reads_ok_only_for_the_exact_value')),
    array('AT19-provenance-undefined-not-missing', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '        if (!$defined) {
            return self::MISSING;
        }
        return $value === self::PROVENANCE_VALUE', '        return $value === self::PROVENANCE_VALUE',
        array('ReadinessTest::test_the_payment_provenance_reads_ok_only_for_the_exact_value')),
    array('AT20-short-lookup-key-reads-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '        return EVC_Club_Qr_Services::is_lookup_secret($value) ? self::OK : self::WRONG;', '        return is_string($value) && $value !== \'\' ? self::OK : self::WRONG;',
        array('ReadinessTest::test_the_lookup_key_reads_ok_only_when_valid_and_is_never_shown')),
    array('AT21-unreadable-ledger-reads-as-nothing-applied', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '            $unreadable = get_class($e);
', '',
        array('ReadinessTest::test_an_unreadable_migrations_ledger_is_not_read_as_nothing_applied')),
    array('AT22-password-for-an-over-privileged-account', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '        if (!EVC_Staff_Role::is_restricted_staff_account(get_userdata($user_id))) {
            // More than the staff role', '        if (false) {
            // More than the staff role',
        array('StaffAccountAdminTest::test_an_account_with_more_than_the_staff_role_gets_no_password_and_is_not_enabled')),
    array('AT23-enable-an-over-privileged-account', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '        if (!$disabled && !EVC_Staff_Role::is_restricted_staff_account(', '        if (false && !EVC_Staff_Role::is_restricted_staff_account(',
        array('StaffAccountAdminTest::test_an_account_with_more_than_the_staff_role_gets_no_password_and_is_not_enabled')),
    array('AT24-nonce-not-bound', 'admin_tools', 'includes/admin/class-evc-staff-account-page.php',
        '        return self::NONCE_ACTION . \'|\' . $action . \'|\' . $user_id;', '        return self::NONCE_ACTION;',
        array('StaffAccountAdminTest::test_a_nonce_is_bound_to_its_action_and_its_account', 'StaffAccountAdminTest::test_a_missing_or_wrong_nonce_changes_nothing')),
    array('AT25-nonce-not-bound-to-the-account', 'admin_tools', 'includes/admin/class-evc-staff-account-page.php',
        '        return self::NONCE_ACTION . \'|\' . $action . \'|\' . $user_id;', '        return self::NONCE_ACTION . \'|\' . $action;',
        array('StaffAccountAdminTest::test_a_nonce_is_bound_to_its_action_and_its_account')),
    array('AT26-password-answer-without-no-store', 'admin_tools', 'includes/admin/class-evc-staff-account-page.php',
        '            ($this->header)(self::NO_STORE_HEADER);
', '',
        array('StaffAccountAdminTest::test_the_answer_with_a_password_is_sent_no_store')),
    array('AT27-weak-generated-password-accepted', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '            if (is_string($password) && self::strong($password)) {', '            if (is_string($password)) {',
        array('StaffAccountAdminTest::test_a_weakened_password_generator_fails_closed_after_ten_attempts')),
    array('AT28-create-ignores-a-failed-generator', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '        if ($password === null) {
            return $this->done(\'create\', 0, self::FAILED);
        }
', '',
        array('StaffAccountAdminTest::test_a_weakened_password_generator_fails_closed_after_ten_attempts')),
    array('AT29-new-password-ignores-a-failed-generator', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '        if ($password === null) {
            return $this->done(\'password\', $user_id, self::FAILED);
        }
', '',
        array('StaffAccountAdminTest::test_a_weakened_password_generator_fails_closed_after_ten_attempts')),
    array('AT30-one-generator-attempt-only', 'admin_tools', 'includes/admin/class-evc-staff-account-service.php',
        '    const PASSWORD_ATTEMPTS = 10;', '    const PASSWORD_ATTEMPTS = 1;',
        array('StaffAccountAdminTest::test_a_weakened_password_generator_fails_closed_after_ten_attempts')),
    // STAGE-08 round 4 (W44-W46, mode enabled; AT31-AT34, mode admin_tools): plain permalinks (staging 2026-11-18) and
    // the readiness hints.
    array('W44-staff-shell-url-ignores-plain-permalinks', 'enabled', $staff . 'class-evc-staff-shell.php',
        "        if ((string) get_option('permalink_structure') === '') {\n            return add_query_arg(self::QUERY_VAR, '1', home_url('/'));\n        }\n        return home_url('/' . self::SLUG . '/');",
        "        return home_url('/' . self::SLUG . '/');",
        array('StaffShellTest::test_the_shell_url_follows_the_permalink_setting')),
    array('W45-admin-guard-targets-the-pretty-path', 'enabled', $staff . 'class-evc-staff-admin-guard.php',
        "        return EVC_Staff_Shell::shell_url();\n    }\n\n    public static function maybe_redirect",
        "        return home_url(self::STAFF_PATH);\n    }\n\n    public static function maybe_redirect",
        array('StaffShellTest::test_the_shell_url_follows_the_permalink_setting')),
    array('W46-login-redirect-to-the-pretty-path', 'enabled', $staff . 'class-evc-staff-admin-guard.php',
        'has_staff_role($user) ? EVC_Staff_Shell::shell_url() : $redirect_to;', 'has_staff_role($user) ? home_url(self::STAFF_PATH) : $redirect_to;',
        array('StaffShellTest::test_the_shell_url_follows_the_permalink_setting')),
    array('AT31-plain-permalinks-read-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        "        if (\$structure === '') {\n            return self::row('permalinks'", "        if (false) {\n            return self::row('permalinks'",
        array('ReadinessTest::test_plain_permalinks_read_wrong_with_the_greek_fix')),
    array('AT32-index-php-permalinks-read-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        "        if (strpos(\$structure, 'index.php') !== false) {", "        if (false) {",
        array('ReadinessTest::test_plain_permalinks_read_wrong_with_the_greek_fix')),
    array('AT33-db-hint-ignores-the-driver-code', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '            $code = $e instanceof EVC_Db_Exception ? $e->driver_code() : null;', '            $code = null;',
        array('ReadinessTest::test_a_failed_connection_names_what_to_check_without_values')),
    array('AT34-db-hint-unknown-database-read-as-generic', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        "            case 1049:\n                return 'Η βάση δεν υπάρχει: ελέγξτε στο wp-config.php το EVC_CLUB_DB_NAME.' . \$values;\n", '',
        array('ReadinessTest::test_a_failed_connection_names_what_to_check_without_values')),
    // STAGE-08 round 7 (D22 readiness row; NIT-5 home path keeps every «%» as the browser does).
    array('AT35-qr-secret-always-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '        return EVC_Qr_Token::is_derivation_secret($value, $lookup_key) ? self::OK : self::WRONG;', '        return self::OK;',
        array('ReadinessTest::test_the_qr_secret_reads_ok_only_when_valid_distinct_from_the_lookup_key_and_is_never_shown')),
    array('W47-home-path-re-encodes-percent', 'enabled', 'includes/staff/class-evc-rest-security.php',
        '    private const PATH_ENCODE = \'/[\\x00-\\x20"#<>?`{}\\x7F-\\xFF]/\';', '    private const PATH_ENCODE = \'/[\\x00-\\x20"#%<>?`{}\\x7F-\\xFF]/\';',
        array('StaffShellTest::test_the_home_path_of_a_subfolder_install_is_sent_as_a_fixed_value')),
    // STAGE-08 round 8: LOW-1 (concurrent first issue), LOW-2 (deleted rows), NIT-1 / NIT-2 / NIT-3, owner decision D23.
    array('QC8-one-stable-try', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        '    const STABLE_TRIES = 2;', '    const STABLE_TRIES = 1;',
        array('CustomerQrTest::test_round8_a_concurrent_first_issue_by_another_device_gives_this_device_the_same_token')),
    array('QC9-row-of-another-member-handed-out', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        " && \$row['member_id'] === \$member['id']) {", ') {',
        array('CustomerQrTest::test_round8_an_active_row_that_is_not_the_members_own_is_never_handed_out')),
    array('QC10-status-keeps-the-secret', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "        \$db = \$this->open();\n        // Round 8 (NIT-2): status() never needs the secret; it is not kept a moment longer than issue() keeps it.\n        \$this->secret = null;\n", "        \$db = \$this->open();\n",
        array('CustomerQrTest::test_round8_the_secret_is_not_kept_after_a_get_or_a_post')),
    array('QG1-no-probe-above-the-row-count', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        '$g <= $generation + self::GENERATION_PROBE; $g++) {', '$g <= $generation; $g++) {',
        array('CustomerQrTest::test_round8_deleted_rows_neither_change_the_stable_token_nor_bring_back_a_revoked_code')),
    array('QG2-revoked-generation-reissued', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "            if (\$row === null || \$row['status'] === 'active') {\n                return \$g;", "            if (true) {\n                return \$g;",
        array('CustomerQrTest::test_round8_deleted_rows_neither_change_the_stable_token_nor_bring_back_a_revoked_code')),
    array('QG3-stuck-state-not-detected', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "        return null;\n    }\n\n    /**\n     * Owner decision D23", "        return \$generation + 1;\n    }\n\n    /**\n     * Owner decision D23",
        array('CustomerQrTest::test_round8_too_many_deleted_rows_are_reported_as_the_stuck_state')),
    array('QD6-docs-placeholder-accepted', 'customer', 'includes/class-evc-qr-token.php',
        "        if (strpos(\$secret, '...') !== false || count(", '        if (count(',
        array('CustomerQrTest::test_d22_without_a_valid_secret_the_route_fails_closed_before_any_connection')),
    array('QD7-repeated-character-accepted', 'customer', 'includes/class-evc-qr-token.php',
        'count(count_chars($secret, 1)) < self::MIN_DISTINCT_BYTES', 'false',
        array('CustomerQrTest::test_d22_without_a_valid_secret_the_route_fails_closed_before_any_connection')),
    array('W48-home-path-backslash-kept', 'enabled', 'includes/staff/class-evc-rest-security.php',
        "        \$path = str_replace('\\\\', '/', \$path);\n", '',
        array('StaffShellTest::test_the_home_path_of_a_subfolder_install_is_sent_as_a_fixed_value')),
    array('CF1-month-not-bounded-below', 'customer', 'includes/class-evc-redemption-store.php',
        ' AND business_date >= ? AND business_date <= ?', ' AND ? IS NOT NULL AND business_date <= ?',
        array('CustomerQrTest::test_d23_the_members_own_coffees_of_this_athens_day_and_month')),
    array('CF2-another-members-coffees', 'customer', 'includes/class-evc-redemption-store.php',
        ' FROM evc_redemptions WHERE member_id = ? AND benefit_type', ' FROM evc_redemptions WHERE ? > 0 AND benefit_type',
        array('CustomerQrTest::test_d23_the_members_own_coffees_of_this_athens_day_and_month')),
    array('CF3-utc-day-not-athens', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        '            $today = EVC_Clock::business_date($this->clock->now());', "            \$today = EVC_Clock::to_utc(\$this->clock->now())->format('Y-m-d');",
        array('CustomerQrTest::test_d23_the_members_own_coffees_of_this_athens_day_and_month')),
    array('CF4-taken-today-is-any-coffee-this-month', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "'taken_today' => \$counts['today'] > 0,", "'taken_today' => \$counts['month'] > 0,",
        array('CustomerQrTest::test_d23_the_members_own_coffees_of_this_athens_day_and_month')),
    array('CF5-other-benefits-counted', 'customer', 'includes/class-evc-redemption-store.php',
        ' AND benefit_type = ? AND business_date >= ?', ' AND ? IS NOT NULL AND business_date >= ?',
        array('CustomerQrTest::test_d23_the_members_own_coffees_of_this_athens_day_and_month')),
    array('CF6-coffees-need-the-qr-secret', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        '        if ($needs_secret && !EVC_Qr_Token::', '        if (!EVC_Qr_Token::',
        array('CustomerQrTest::test_d23_not_a_member_disabled_signed_out_and_fail_soft')),
    array('CF7-month-not-bounded-above', 'customer', 'includes/class-evc-redemption-store.php',
        ' AND business_date <= ?', ' AND ? IS NOT NULL',
        array('CustomerQrTest::test_d23_the_members_own_coffees_of_this_athens_day_and_month')),
    array('CF8-coffees-of-a-disabled-member', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "                return array('state' => 'member_disabled');\n            }\n            \$today", "            }\n            \$today",
        array('CustomerQrTest::test_d23_not_a_member_disabled_signed_out_and_fail_soft')),
    // Round 9, owner decision D24: prepared redemption route, lookup history, member card history, readiness row.
    array('PW1-schema-below-4-answers-503', 'redemption', 'includes/staff/class-evc-rest-prepared-redeem-controller.php',
        '                return $this->backend->last_reason() === EVC_Club_Prepared_Redemption_Backend::REASON_SCHEMA', "                return \$this->backend->last_reason() === 'never'",
        array('PreparedRedemptionTest::test_below_schema_4_the_route_answers_prepared_unavailable_and_writes_nothing')),
    array('PW2-schema-3-accepted', 'redemption', 'includes/staff/class-evc-club-prepared-redemption-backend.php',
        '    const MIN_SCHEMA_VERSION = EVC_Coffee_History::PREPARED_SCHEMA_VERSION;', '    const MIN_SCHEMA_VERSION = 3;',
        array('PreparedRedemptionTest::test_below_schema_4_the_route_answers_prepared_unavailable_and_writes_nothing')),
    array('PW4-history-flag-truthy', 'redemption', 'includes/staff/class-evc-rest-lookup-controller.php',
        "|| (\$history && \$body['history'] !== true)", "|| (\$history && !\$body['history'])",
        array('PreparedRedemptionTest::test_the_lookup_with_history_shows_only_this_members_coffees_and_the_old_reply_is_unchanged')),
    array('PW5-old-tills-get-the-new-reply', 'redemption', 'includes/staff/class-evc-rest-lookup-controller.php',
        "                    if (\$history) {\n                        \$reply['prepared']", "                    if (true) {\n                        \$reply['prepared']",
        array('PreparedRedemptionTest::test_the_lookup_with_history_shows_only_this_members_coffees_and_the_old_reply_is_unchanged')),
    array('PW6-prepared-ignores-the-schema', 'redemption', 'includes/staff/class-evc-club-lookup-backend.php',
        "\$found['prepared'] = \$prepared && EVC_Club_Prep_Catalogue_Authority::is_authorised();", "\$found['prepared'] = EVC_Club_Prep_Catalogue_Authority::is_authorised();",
        array('PreparedRedemptionTest::test_below_schema_4_the_lookup_says_not_prepared_and_shows_coffee_names_only')),
    array('PW7-card-history-ignores-the-schema', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        '$this->schema >= EVC_Coffee_History::PREPARED_SCHEMA_VERSION', 'true',
        array('CustomerQrTest::test_d24_history_states_auth_and_schema_below_4')),
    array('PW8-card-history-carries-the-staff-view', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "'items' => EVC_Coffee_History::for_customer(\$items)", "'items' => EVC_Coffee_History::for_staff(\$items)",
        array('CustomerQrTest::test_d24_the_card_history_is_the_members_own_newest_first_without_the_note_or_staff')),
    array('PW9-card-history-of-a-disabled-member', 'customer', 'includes/customer/class-evc-customer-qr-backend.php',
        "                return array('state' => 'member_disabled');\n            }\n            \$items", "            }\n            \$items",
        array('CustomerQrTest::test_d24_history_states_auth_and_schema_below_4')),
    array('PW10-readiness-prepared-ok-below-4', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '        if ($applied < EVC_Coffee_History::PREPARED_SCHEMA_VERSION) {', '        if (false) {',
        array('ReadinessTest::test_the_prepared_redemption_row_follows_migration_004')),
    array('PW11-prepared-routes-without-the-opt-in', 'enabled', 'includes/staff/class-evc-staff-plugin.php',
        "        if (EVC_Club_Redemption_Feature::enabled()) {\n            (new EVC_Rest_Prepared_Redeem_Controller", "        if (true) {\n            (new EVC_Rest_Prepared_Redeem_Controller",
        array('ClubRedemptionBackendTest::test_without_the_constant_no_prepared_redemption_route_is_registered')),
    array('ATC1-shop-conflicts-ignored', 'commerce_admin_tools', 'includes/admin/class-evc-readiness.php',
        '$conflicts === array() ? self::OK : self::WRONG', 'self::OK',
        array('ReadinessCommerceTest::test_a_wrong_price_a_shared_cart_or_no_bank_transfer_read_wrong')),
    array('ATC2-bank-transfer-off-reads-ok', 'commerce_admin_tools', 'includes/admin/class-evc-readiness.php',
        '($bacs[\'enabled\'] ?? \'\') === \'yes\'', 'true',
        array('ReadinessCommerceTest::test_a_wrong_price_a_shared_cart_or_no_bank_transfer_read_wrong')),
    array('OG17-add-to-cart-after-other-validators', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        'array($this, \'add_to_cart\'), 5, 3);', 'array($this, \'add_to_cart\'), 20, 3);',
        array('OnboardingCommerceTest::test_the_cart_takes_the_club_product_alone_and_never_twice')),
    array('OG13-open-order-does-not-block-the-cart', 'commerce_onboarding', 'includes/onboarding/class-evc-onboarding-handoff.php',
        '            if ($this->has_open_club_order($user_id)) {
                return true;', '            if (false) {
                return true;',
        array('OnboardingCommerceTest::test_a_waiting_renewal_behind_fifty_open_orders_of_other_products_is_found')),    // STAGE-08 round 10: «Γίνετε μέλος» join URL on the member page (A); readiness rights on the table of 004 (LOW-1).
    array('R10W1-join-url-sent-without-the-join-flow', 'customer', 'includes/customer/class-evc-customer-shell.php',
        "        if (EVC_Onboarding_Feature::enabled()) {\n            \$config['joinUrl']", "        if (true) {\n            \$config['joinUrl']",
        array('CustomerShellTest::test_a_customer_gets_the_page_with_the_customer_rest_base_and_a_nonce')),
    array('R10W2-join-url-never-sent', 'onboarding', 'includes/customer/class-evc-customer-shell.php',
        "            \$config['joinUrl'] = EVC_Onboarding_Shell::join_url();\n", "",
        array('OnboardingTest::test_the_member_page_carries_the_join_url_while_the_join_flow_is_on')),
    array('R10W3-join-url-is-the-member-page', 'onboarding', 'includes/customer/class-evc-customer-shell.php',
        "            \$config['joinUrl'] = EVC_Onboarding_Shell::join_url();", "            \$config['joinUrl'] = self::shell_url();",
        array('OnboardingTest::test_the_member_page_carries_the_join_url_while_the_join_flow_is_on')),
    array('R10W4-join-url-with-the-poster-marker', 'onboarding', 'includes/customer/class-evc-customer-shell.php',
        "            \$config['joinUrl'] = EVC_Onboarding_Shell::join_url();", "            \$config['joinUrl'] = EVC_Onboarding_Shell::join_url(true);",
        array('OnboardingTest::test_the_member_page_carries_the_join_url_while_the_join_flow_is_on')),
    array('AT36-preparation-grants-not-read', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        "            \$grants = self::preparation_grants(\$db);", "            \$grants = array('state' => EVC_Db_Grants::OK, 'missing' => array());",
        array('ReadinessTest::test_the_prepared_redemption_row_reads_the_users_rights_on_the_preparation_table_without_writing')),
    array('AT37-missing-grants-read-as-manual', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        "        if (\$state === EVC_Db_Grants::MISSING) {\n            return self::row('prepared_redemption'", "        if (false) {\n            return self::row('prepared_redemption'",
        array('ReadinessTest::test_the_prepared_redemption_row_reads_the_users_rights_on_the_preparation_table_without_writing')),
    array('AT38-unknown-grants-read-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        "        if (\$state !== EVC_Db_Grants::OK) {\n            return self::row('prepared_redemption'", "        if (\$state === EVC_Db_Grants::UNKNOWN) {\n            return self::row('prepared_redemption'",
        array('ReadinessTest::test_the_prepared_redemption_row_reads_the_users_rights_on_the_preparation_table_without_writing')),
    array('AT39-unchecked-grants-read-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        "        \$state = \$grants['state'] ?? EVC_Db_Grants::UNKNOWN;\n        \$names = implode(', ', self::PREPARATIONS_PRIVILEGES);", "        \$state = \$grants['state'] ?? EVC_Db_Grants::OK;\n        \$names = implode(', ', self::PREPARATIONS_PRIVILEGES);",
        array('ReadinessTest::test_the_prepared_redemption_row_reads_the_users_rights_on_the_preparation_table_without_writing')),
    array('AT40-grants-read-of-another-table', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        "        return self::table_grants(\$db, self::PREPARATIONS_TABLE, self::PREPARATIONS_PRIVILEGES);", "        return self::table_grants(\$db, 'evc_redemptions', self::PREPARATIONS_PRIVILEGES);",
        array('ReadinessTest::test_the_prepared_redemption_row_reads_the_users_rights_on_the_preparation_table_without_writing')),
    // STAGE-08 round 11: home-screen app (D26: R11W1-W12), checkout race lock (R11W13-W22), SHOW GRANTS failure (C3: AT41-AT42).
    array('R11W1-worker-on-plain-permalinks', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        '        if (!self::pretty() || $request_path !== self::scope() . self::WORKER_FILE) {', '        if ($request_path !== self::scope() . self::WORKER_FILE) {',
        array('CustomerShellTest::test_round11_the_worker_is_served_only_at_its_pretty_path_with_its_configuration')),
    array('R11W2-worker-at-any-path', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        '        if (!self::pretty() || $request_path !== self::scope() . self::WORKER_FILE) {', '        if (!self::pretty()) {',
        array('CustomerShellTest::test_round11_the_worker_is_served_only_at_its_pretty_path_with_its_configuration')),
    array('R11W3-worker-offered-with-plain-permalinks', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        '        return self::pretty() ? home_url(\'/\' . EVC_Customer_Shell::SLUG . \'/\' . self::WORKER_FILE) : null;', '        return home_url(\'/\' . EVC_Customer_Shell::SLUG . \'/\' . self::WORKER_FILE);',
        array('CustomerShellTest::test_round11_the_service_worker_is_offered_only_with_pretty_permalinks_and_only_for_the_member_path')),
    array('R11W4-manifest-scope-the-whole-site', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        '            \'scope\' => self::pretty() ? self::scope() : EVC_Rest_Security::home_path(),', '            \'scope\' => EVC_Rest_Security::home_path(),',
        array('CustomerShellTest::test_round11_the_manifest_is_public_and_points_at_the_member_page')),
    array('R11W5-manifest-starts-elsewhere', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        '        $start = EVC_Customer_Shell::shell_url();', '        $start = home_url(\'/\');',
        array('CustomerShellTest::test_round11_the_manifest_is_public_and_points_at_the_member_page')),
    array('R11W6-pwa-without-the-flag', 'disabled', 'includes/customer/class-evc-customer-shell.php',
        '        if (!EVC_Customer_Feature::enabled()) {
            return EVC_Customer_Pwa::not_found();
        }
', '',
        array('CustomerFeatureOffTest::test_the_customer_surface_does_not_exist')),
    array('R11W7-no-manifest-link', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        '        return \'<link rel="manifest" href="\' . esc_url(self::manifest_url()) . \'">\' . "\\n"
            . ', '        return \'\' . ',
        array('CustomerShellTest::test_round11_the_page_links_the_manifest_and_the_ios_tags_with_both_permalink_forms')),
    array('R11W8-worker-scope-widened', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        '        $headers[\'Content-Type\'] = \'text/javascript; charset=utf-8\';', '        $headers[\'Content-Type\'] = \'text/javascript; charset=utf-8\';
        $headers[\'Service-Worker-Allowed\'] = \'/\';',
        array('CustomerShellTest::test_round11_the_worker_is_served_only_at_its_pretty_path_with_its_configuration')),
    array('R11W9-worker-precaches-nothing', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        '        $precache = array_values(array_unique(array_merge($resolved[\'scripts\'], $resolved[\'preloads\'], $resolved[\'styles\'])));', '        $precache = array();',
        array('CustomerShellTest::test_round11_the_worker_is_served_only_at_its_pretty_path_with_its_configuration')),
    array('R11W10-new-build-same-cache', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        'implode("\\n", $precache) . "\\n" . hash(\'sha256\', $script)', 'implode("\\n", $precache)',
        array('CustomerShellTest::test_round11_the_worker_is_served_only_at_its_pretty_path_with_its_configuration')),
    array('R11W11-rewrite-rules-never-flushed-again', 'customer', 'includes/customer/class-evc-customer-shell.php',
        '    const REWRITE_STATE_ON = \'on-v2\';', '    const REWRITE_STATE_ON = \'on-v1\';',
        array('CustomerShellTest::test_round11_the_rewrite_rules_cover_the_manifest_and_the_worker')),
    array('R11W12-manifest-icons-dropped', 'customer', 'includes/customer/class-evc-customer-pwa.php',
        '            \'icons\' => $icons,', '            \'icons\' => array(),',
        array('CustomerShellTest::test_round11_the_manifest_is_public_and_points_at_the_member_page')),
    array('R11W13-checkout-lock-ignored', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        if ($submitting && $this->hold_lock($user) === false) {', '        if (false) {',
        array('OnboardingTest::test_round11_a_submitted_club_checkout_takes_the_account_lock_before_it_reads_the_orders')),
    array('R11W14-orders-read-before-the-lock', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        if ($submitting && $this->hold_lock($user) === false) {
            $this->last_message = self::BUSY;
            $errors->add(\'evc_club_checkout_busy\', self::BUSY);
            return;
        }
        if ($this->handoff->blocks_new_order($user)) {
            $this->last_message = self::DUPLICATE;
            $errors->add(\'evc_club_duplicate_order\', self::DUPLICATE);
        }', '        if ($this->handoff->blocks_new_order($user)) {
            $this->last_message = self::DUPLICATE;
            $errors->add(\'evc_club_duplicate_order\', self::DUPLICATE);
        }
        if ($submitting && $this->hold_lock($user) === false) {
            $this->last_message = self::BUSY;
            $errors->add(\'evc_club_checkout_busy\', self::BUSY);
            return;
        }',
        array('OnboardingTest::test_round11_a_submitted_club_checkout_takes_the_account_lock_before_it_reads_the_orders')),
    array('R11W15-classic-checkout-not-locked', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        $this->cart_rules($errors, true);', '        $this->cart_rules($errors);',
        array('OnboardingTest::test_round11_a_submitted_club_checkout_takes_the_account_lock_before_it_reads_the_orders')),
    array('R11W16-cart-reads-locked-too', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '            $this->cart_rules($errors, $this->submitting);', '            $this->cart_rules($errors, true);',
        array('OnboardingTest::test_round11_a_submitted_club_checkout_takes_the_account_lock_before_it_reads_the_orders')),
    array('R11W17-store-api-submission-not-recognised', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        $this->submitting = $request instanceof WP_REST_Request && $request->get_method() === \'POST\' &&', '        $this->submitting = false &&',
        array('OnboardingTest::test_round11_a_submitted_club_checkout_takes_the_account_lock_before_it_reads_the_orders')),
    array('R11W18-lock-taken-on-every-call', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        if ($this->locked_for === $user_id) {
            return true;
        }
', '',
        array('OnboardingTest::test_round11_a_submitted_club_checkout_takes_the_account_lock_before_it_reads_the_orders')),
    array('R11W19-no-named-locks-refuses-the-checkout', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        return $held === true || $held === false ? $held : null;', '        return $held === true;',
        array('OnboardingTest::test_round11_a_submitted_club_checkout_takes_the_account_lock_before_it_reads_the_orders')),
    array('R11W20-one-lock-for-every-account', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        'substr(hash(\'sha256\', $site), 0, 16) . \'_\' . $user_id;', 'substr(hash(\'sha256\', $site), 0, 16) . \'_0\';',
        array('OnboardingTest::test_round11_the_checkout_lock_is_a_real_per_account_database_lock')),
    array('R11W21-lock-never-released', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        $wpdb->get_var($wpdb->prepare(\'SELECT RELEASE_LOCK(%s)\', $name));', '        unset($name);',
        array('OnboardingTest::test_round11_the_checkout_lock_is_a_real_per_account_database_lock')),
    array('R11W22-submission-outlives-its-request', 'onboarding', 'includes/onboarding/class-evc-onboarding-checkout-guard.php',
        '        $this->paying = null;
        $this->submitting = false;
        return $response;', '        $this->paying = null;
        return $response;',
        array('OnboardingTest::test_round11_a_submitted_club_checkout_takes_the_account_lock_before_it_reads_the_orders')),
    array('AT41-grants-read-failure-read-as-missing', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '            return array(\'state\' => EVC_Db_Grants::UNKNOWN, \'missing\' => $privileges);', '            return array(\'state\' => EVC_Db_Grants::MISSING, \'missing\' => $privileges);',
        array('ReadinessTest::test_the_prepared_redemption_row_reads_the_users_rights_on_the_preparation_table_without_writing')),
    array('AT42-grants-read-failure-read-as-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '            return array(\'state\' => EVC_Db_Grants::UNKNOWN, \'missing\' => $privileges);', '            return array(\'state\' => EVC_Db_Grants::OK, \'missing\' => array());',
        array('ReadinessTest::test_the_prepared_redemption_row_reads_the_users_rights_on_the_preparation_table_without_writing')),
    // STAGE-08 round 12 (owner decision D26 part 2): member web push (PN*, mode push; PN8 in customer mode) and its
    // readiness rows (AT43-AT46). Not a mutant: dropping the controller's own authorize() call (the permission callback runs
    // it too). The staff-role exclusion of may_send() is PN47 since round 13 (an administrator who also holds the till role).
    array('PN1-endpoint-allowlist-skipped-at-subscribe', 'push', 'includes/push/class-evc-rest-me-push-controller.php',
        '            || EVC_Push_Endpoint::problem($body[\'endpoint\']) !== null) {
            return EVC_Rest_Security::error_response(\'invalid_request\', 400);
        }
        $p256dh', '            ) {
            return EVC_Rest_Security::error_response(\'invalid_request\', 400);
        }
        $p256dh',
        array('PushTest::test_only_https_endpoints_of_the_push_services_and_valid_keys_are_accepted')),
    array('PN2-consent-not-required', 'push', 'includes/push/class-evc-rest-me-push-controller.php',
        ' || $body[\'consent\'] !== true', '',
        array('PushTest::test_only_https_endpoints_of_the_push_services_and_valid_keys_are_accepted')),
    array('PN3-sender-calls-a-stored-endpoint-outside-the-allowlist', 'push', 'includes/push/class-evc-push-sender.php',
        '        if (EVC_Push_Endpoint::problem($endpoint) !== null) {
            return self::REFUSED;
        }
', '',
        array('PushTest::test_a_stored_endpoint_outside_the_allowlist_is_never_called')),
    array('PN4-404-not-revoked', 'push', 'includes/push/class-evc-push-sender.php',
        '        return $status === 404 || $status === 410 ? self::GONE : self::FAILED;', '        return $status === 410 ? self::GONE : self::FAILED;',
        array('PushTest::test_404_and_410_revoke_and_other_failures_only_count')),
    array('PN5-schema-below-5-accepted', 'push', 'includes/push/class-evc-push-backend.php',
        '(int) $row[\'v\'] < EVC_Push_Feature::SCHEMA_VERSION', '(int) $row[\'v\'] < 4',
        array('PushTest::test_schema_below_5_hides_push_without_any_error')),
    array('PN6-unusable-keys-accepted', 'push', 'includes/push/class-evc-push-backend.php',
        '        if ($needs_keys && !$keys_ok) {', '        if (false) {',
        array('PushTest::test_unusable_keys_fail_closed_and_are_never_logged')),
    array('PN7-push-flag-not-checked-per-request', 'push', 'includes/push/class-evc-push-backend.php',
        '        if (!EVC_Push_Feature::is_enabled_value($env[\'push\'] ?? null) || !EVC_Customer_Feature', '        if (!EVC_Customer_Feature',
        array('PushTest::test_unusable_keys_fail_closed_and_are_never_logged')),
    array('PN8-flag-accepts-truthy-values', 'customer', 'includes/push/class-evc-push-feature.php',
        '        return $value === true;', '        return (bool) $value;',
        array('PushOffTest::test_the_flag_parsers_take_only_the_boolean_true')),
    array('PN9-club-capability-not-required', 'push', 'includes/push/class-evc-push-admin-page.php',
        'user_can($user, \'manage_options\') && user_can($user, EVC_Staff_Role::CAP_MANAGE)', 'user_can($user, \'manage_options\')',
        array('PushTest::test_only_administrators_with_the_club_capability_may_send_never_the_till_account')),
    array('PN10-nonce-not-bound-to-the-action', 'push', 'includes/push/class-evc-push-admin-page.php',
        '!wp_verify_nonce($nonce, self::nonce_action($action))', '!wp_verify_nonce($nonce, self::nonce_action(\'preview\'))',
        array('PushTest::test_only_administrators_with_the_club_capability_may_send_never_the_till_account')),
    array('PN11-batch-size-ignored', 'push', 'includes/push/class-evc-push-campaign.php',
        '        $rows = $sending[\'store\']->batch((int) $job[\'cursor\'], self::BATCH_SIZE);', '        $rows = $sending[\'store\']->batch((int) $job[\'cursor\'], 500);',
        array('PushTest::test_a_confirmed_send_runs_in_batches_under_a_time_budget_and_is_audited_without_endpoints')),
    array('PN12-time-budget-ignored', 'push', 'includes/push/class-evc-push-campaign.php',
        '            if (($this->timer)() - $started >= self::TIME_BUDGET) {
                break;
            }
            $stop = $this->stop_requested($job);', '            $stop = $this->stop_requested($job);',
        array('PushTest::test_a_confirmed_send_runs_in_batches_under_a_time_budget_and_is_audited_without_endpoints')),
    array('PN13-cursor-not-saved', 'push', 'includes/push/class-evc-push-campaign.php',
        '            $job[\'cursor\'] = $row[\'id\'];
', '',
        array('PushTest::test_a_confirmed_send_runs_in_batches_under_a_time_budget_and_is_audited_without_endpoints')),
    array('PN14-second-runner-not-refused', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if ($lock !== true) {
            return self::BUSY;
        }
        $result = null;', '        $result = null;',
        array('PushTest::test_a_second_runner_never_sends_the_same_batch')),
    array('PN17-endpoint-kept-in-the-job', 'push', 'includes/push/class-evc-push-campaign.php',
        '        $outcome = $this->sender->send($row, $payload, $sending[\'keys\']);
        $at = $this->backend->now_utc();
        try {', '        $outcome = $this->sender->send($row, $payload, $sending[\'keys\']);
        $job[\'last\'] = $row[\'endpoint\'];
        $at = $this->backend->now_utc();
        try {',
        array('PushTest::test_a_confirmed_send_runs_in_batches_under_a_time_budget_and_is_audited_without_endpoints')),
    array('PN18-audience-membership-ignored', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if (!is_array($m) || ($m[\'state\'] ?? null) !== EVC_Customer_Membership::ACTIVE) {
            return false;
        }
', '',
        array('PushTest::test_preview_counts_by_audience_and_sends_nothing')),
    array('PN19-expiry-window-too-wide', 'push', 'includes/push/class-evc-push-campaign.php',
        '$until <= $now->getTimestamp() + $days * 86400', '$until <= $now->getTimestamp() + ($days + 30) * 86400',
        array('PushTest::test_preview_counts_by_audience_and_sends_nothing')),
    array('PN20-message-text-kept-after-the-job', 'push', 'includes/push/class-evc-push-campaign.php',
        '        $job[\'title\'] = \'\';
', '',
        array('PushTest::test_a_confirmed_send_runs_in_batches_under_a_time_budget_and_is_audited_without_endpoints')),
    array('PN21-activated-sent-again-in-the-same-period', 'push', 'includes/push/class-evc-push-auto.php',
        '        if (self::fresh_marker($wp_user_id, self::ACTIVATED_META) === $m[\'paid_until_utc\']) {
            return \'already\';
        }
', '',
        array('PushTest::test_the_activated_notification_goes_once_per_paid_period_to_an_active_member_only')),
    array('PN22-activated-for-a-period-that-is-not-active', 'push', 'includes/push/class-evc-push-auto.php',
        '        if ($m === null || $m[\'state\'] !== EVC_Customer_Membership::ACTIVE || !is_string($m[\'paid_until_utc\'])) {
            return \'not_active\';', '        if ($m === null || !is_string($m[\'paid_until_utc\'])) {
            return \'not_active\';',
        array('PushTest::test_the_activated_notification_goes_once_per_paid_period_to_an_active_member_only')),
    array('PN23-expiry-one-day-late', 'push', 'includes/push/class-evc-push-auto.php',
        '->modify(\'+\' . self::DAYS_AHEAD . \' days\')', '->modify(\'+\' . (self::DAYS_AHEAD + 1) . \' days\')',
        array('PushTest::test_the_expiry_notification_goes_to_members_ending_in_3_athens_days_once')),
    array('PN24-expiry-day-read-in-utc', 'push', 'includes/push/class-evc-push-auto.php',
        '        return $at === false ? \'\' : (new DateTimeImmutable(\'@\' . $at))->setTimezone(new DateTimeZone(self::ZONE))->format(\'Y-m-d\');', '        return $at === false ? \'\' : (new DateTimeImmutable(\'@\' . $at))->format(\'Y-m-d\');',
        array('PushTest::test_the_expiry_notification_goes_to_members_ending_in_3_athens_days_once')),
    array('PN25-expiry-sent-twice-in-a-period', 'push', 'includes/push/class-evc-push-auto.php',
        '
                    && self::fresh_marker($wp_user_id, self::EXPIRY_META) !== $m[\'paid_until_utc\']) {', ') {',
        array('PushTest::test_the_expiry_notification_goes_to_members_ending_in_3_athens_days_once')),
    array('PN26-daily-run-at-9', 'push', 'includes/push/class-evc-push-auto.php',
        '    const EXPIRY_HOUR = 10;', '    const EXPIRY_HOUR = 9;',
        array('PushTest::test_the_daily_run_is_at_10_athens_time_in_summer_and_winter')),
    array('PN27-daily-run-in-utc', 'push', 'includes/push/class-evc-push-auto.php',
        '        $zone = new DateTimeZone(self::ZONE);
', '        $zone = new DateTimeZone(\'UTC\');
',
        array('PushTest::test_the_daily_run_is_at_10_athens_time_in_summer_and_winter')),
    array('PN28-activated-hooked-without-its-constant', 'push', 'includes/push/class-evc-push-auto.php',
        '        if (EVC_Push_Feature::auto_activated()) {', '        if (true) {',
        array('PushTest::test_the_automatic_notifications_are_hooked_only_by_their_own_constants')),
    array('PN29-old-expiry-event-kept-when-off', 'push', 'includes/push/class-evc-push-auto.php',
        '        } elseif (wp_next_scheduled(self::EXPIRY_HOOK)) {
            wp_clear_scheduled_hook(self::EXPIRY_HOOK);
        }', '        }',
        array('PushTest::test_the_automatic_notifications_are_hooked_only_by_their_own_constants')),
    array('PN30-member-page-gets-the-private-key', 'push', 'includes/push/class-evc-push-feature.php',
        // Round 18: re-pointed (page_config() now builds the array step by step for D30's clubMessages).
        '            $config[\'pushPublicKey\'] = (string) constant(EVC_Push_Vapid::PUBLIC_CONSTANT);', '            $config[\'pushPublicKey\'] = (string) constant(EVC_Push_Vapid::PRIVATE_CONSTANT);',
        array('PushTest::test_the_member_page_sends_the_public_key_and_never_the_private_one')),
    array('PN31-redirects-followed', 'push', 'includes/push/class-evc-push-sender.php',
        '            \'redirection\' => 0,', '            \'redirection\' => 5,',
        array('PushTest::test_the_real_request_follows_no_redirect_verifies_tls_and_refuses_unsafe_addresses')),
    array('PN32-unsafe-addresses-allowed', 'push', 'includes/push/class-evc-push-sender.php',
        '            \'reject_unsafe_urls\' => true,', '            \'reject_unsafe_urls\' => false,',
        array('PushTest::test_the_real_request_follows_no_redirect_verifies_tls_and_refuses_unsafe_addresses')),
    array('PN33-tls-not-verified', 'push', 'includes/push/class-evc-push-sender.php',
        '            \'sslverify\' => true,', '            \'sslverify\' => false,',
        array('PushTest::test_the_real_request_follows_no_redirect_verifies_tls_and_refuses_unsafe_addresses')),
    array('PN34-routes-get-the-server-as-override', 'push', 'includes/push/class-evc-push-plugin.php',
        '        add_action(\'rest_api_init\', array(self::$parts[\'controller\'], \'register_routes\'), 10, 0);', '        add_action(\'rest_api_init\', array(self::$parts[\'controller\'], \'register_routes\'));',
        array()), // no named killer: the TypeError breaks the set_up of every push test (any failure kills it)
    array('PN35-member-from-the-delete-body', 'push', 'includes/push/class-evc-push-backend.php',
        '            (new EVC_Sql_Push_Subscription_Store($db))->unsubscribe($member[\'id\'], $endpoint, $this->now_utc());', '            $db->execute(\'UPDATE evc_push_subscriptions SET revoked_at_utc = ?, revoked_reason = ? WHERE endpoint_hash = ? AND revoked_at_utc IS NULL\', array($this->now_utc(), \'member\', EVC_Push_Endpoint::hash($endpoint)));',
        array('PushTest::test_member_a_cannot_take_or_stop_member_bs_subscription')),
    // STAGE-08 round 13: the stop is never lost (M1), no named lock = nothing sent (N-a), the automatic notifications'
    // lock (N-b), the rate limit from its own store (N-c), the till-role exclusion (N-f).
    array('PN36-stop-applied-without-the-lock', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if ($lock !== true) {
            return self::CANCEL_PENDING;
        }', '',
        array('PushTest::test_round13_a_stop_during_a_batch_is_recorded_and_the_batch_ends_before_its_next_message')),
    array('PN37-stop-not-read-before-each-message', 'push', 'includes/push/class-evc-push-campaign.php',
        '            $stop = $this->stop_requested($job);
            if ($stop !== null) {
                return $stop;
            }
            // Round 15 (M1): the cursor', '            // Round 15 (M1): the cursor',
        array('PushTest::test_round13_a_stop_during_a_batch_is_recorded_and_the_batch_ends_before_its_next_message', 'PushTest::test_round13_the_batch_reads_the_stop_request_from_the_database_before_every_message')),
    array('PN38-stop-request-read-through-the-cache', 'push', 'includes/push/class-evc-push-campaign.php',
        '        $flag = self::fresh_option(self::CANCEL_OPTION);', '        $flag = get_option(self::CANCEL_OPTION, null);',
        array('PushTest::test_round13_the_batch_reads_the_stop_request_from_the_database_before_every_message')),
    array('PN39-pending-stop-reported-as-stopped', 'push', 'includes/push/class-evc-push-admin-page.php',
        "return \$cancelled === EVC_Push_Campaign::CANCEL_PENDING ? array('code' => 'cancel_pending')", "return \$cancelled === EVC_Push_Campaign::CANCEL_PENDING ? array('code' => 'cancelled_ok')",
        array('PushTest::test_round13_the_page_says_the_stop_is_pending_until_the_job_really_stopped')),
    array('PN40-pending-notice-missing', 'push', 'includes/push/class-evc-push-admin-page.php',
        '        if ($running && EVC_Push_Campaign::cancel_pending_for($job)) {', '        if (false) {',
        array('PushTest::test_round13_the_page_says_the_stop_is_pending_until_the_job_really_stopped')),
    array('PN41-null-lock-read-as-held', 'push', 'includes/push/class-evc-push-campaign.php',
        "        if (\$held === null || (string) \$wpdb->last_error !== '') {
            return null;", "        if (\$held === null || (string) \$wpdb->last_error !== '') {
            self::\$held[\$name] = true;
            return true;",
        array('PushTest::test_round13_without_a_named_lock_nothing_is_sent_and_the_page_says_why')),
    array('PN42-step-sends-without-a-lock', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if ($lock === null) {
            return self::NO_LOCK;
        }
        if ($lock !== true) {
            return self::BUSY;
        }', '        if ($lock === false) {
            return self::BUSY;
        }',
        array('PushTest::test_round13_without_a_named_lock_nothing_is_sent_and_the_page_says_why')),
    array('PN43-auto-activated-without-the-lock', 'push', 'includes/push/class-evc-push-auto.php',
        '        if ($lock !== true) {
            // Round 15 (L3)', '        if (false) {
            // Round 15 (L3)',
        array('PushTest::test_round13_two_cron_runners_never_send_an_automatic_notification_twice')),
    array('PN44-auto-expiry-without-the-lock', 'push', 'includes/push/class-evc-push-auto.php',
        '        if ($lock !== true) {
            if (!wp_next_scheduled(self::EXPIRY_HOOK)) {', '        if (false) {
            if (!wp_next_scheduled(self::EXPIRY_HOOK)) {',
        array('PushTest::test_round13_two_cron_runners_never_send_an_automatic_notification_twice')),
    array('PN45-nested-lock-granted', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if (isset(self::$held[$name])) {
            return false;
        }', '',
        array('PushTest::test_round13_a_stop_during_a_batch_is_recorded_and_the_batch_ends_before_its_next_message')),
    array('PN47-till-role-not-excluded', 'push', 'includes/push/class-evc-push-admin-page.php',
        '            && !EVC_Staff_Role::has_staff_role($user) && !is_multisite();', '            && !is_multisite();',
        array('PushTest::test_round13_an_administrator_who_also_holds_the_till_role_is_refused')),
    // STAGE-08 round 14 (round-13 review): a running job always has its next event (1), the two audit stores (2), and
    // nits a-g. Not a mutant: the post-release placement of schedule() itself (cross-process timing, not observable in one
    // PHP process); its observable half (an event after every batch, also after a throw) is PN49.
    array('PN48-cron-busy-not-queued-again', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if ($result === self::BUSY || $result === self::NO_LOCK || $result === self::LOST_LOCK) {', '        if (false) {',
        array('PushTest::test_round14_a_cron_runner_that_finds_the_lock_busy_queues_itself_again')),
    array('PN49-no-event-after-a-batch', 'push', 'includes/push/class-evc-push-campaign.php',
        '            // Round 14: after the lock is released (and also when the batch threw), a job still running has its next event.
            // Round 15 (L2): after a lost lock it comes RETRY_SECONDS later, like a busy lock (not at once).
            $this->keep_alive($result === self::LOST_LOCK ? self::RETRY_SECONDS : 0);
', '',
        array('PushTest::test_round14_a_running_job_always_has_its_next_event_queued_after_the_lock_is_released')),
    array('PN50-no-event-after-the-start', 'push', 'includes/push/class-evc-push-campaign.php',
        '            self::release_lock(self::lock_name());
            $this->keep_alive();
', '            self::release_lock(self::lock_name());
',
        array('PushTest::test_a_confirmed_send_runs_in_batches_under_a_time_budget_and_is_audited_without_endpoints')),
    array('PN51-auto-audit-in-the-campaign-store', 'push', 'includes/push/class-evc-push-auto.php',
        '        ), EVC_Push_Campaign::AUTO_AUDIT_OPTION);', '        ), EVC_Push_Campaign::AUDIT_OPTION);',
        array('PushTest::test_round14_concurrent_audit_appends_keep_both_entries')),
    array('PN52-audit-append-reads-the-cache', 'push', 'includes/push/class-evc-push-campaign.php',
        '        $audit = self::audit_store($store);
        array_unshift($audit, $entry);', '        $audit = get_option($store, array());
        array_unshift($audit, $entry);',
        array('PushTest::test_round14_concurrent_audit_appends_keep_both_entries')),
    array('PN53-done-before-cancel-reported-as-none', 'push', 'includes/push/class-evc-push-campaign.php',
        '                return ($job[\'state\'] ?? \'\') === self::CANCELLED ? self::OK : self::DONE_BEFORE_CANCEL;', '                return self::NONE;',
        array('PushTest::test_round14_a_stop_arriving_as_the_job_finishes_says_it_had_already_finished')),
    array('PN54-stale-stop-request-kept', 'push', 'includes/push/class-evc-push-campaign.php',
        '                // Round 14: the job ended between the first read and the lock; the request just recorded is stale.
                delete_option(self::CANCEL_OPTION);
', '',
        array('PushTest::test_round14_a_stop_arriving_as_the_job_finishes_says_it_had_already_finished')),
    array('PN55-page-continues-after-no-lock', 'push', 'includes/push/class-evc-push-admin-page.php',
        '$running && !$no_lock && $lost < self::LOST_LOCK_STOP, $lost);', '$running && $lost < self::LOST_LOCK_STOP, $lost);',
        array('PushTest::test_round14_after_a_batch_without_a_lock_the_page_does_not_continue_by_itself')),
    array('PN56-activated-no-lock-not-retried', 'push', 'includes/push/class-evc-push-auto.php',
        '        if ($wp_user_id > 0 && $attempt + 1 < self::NO_LOCK_TRIES && !wp_next_scheduled(self::ACTIVATED_HOOK, $next)) {', '        if (false) {',
        array('PushTest::test_round14_the_activated_notification_without_a_lock_comes_back_later_a_bounded_number_of_times')),
    array('PN57-activated-no-lock-retried-forever', 'push', 'includes/push/class-evc-push-auto.php',
        '        if ($wp_user_id > 0 && $attempt + 1 < self::NO_LOCK_TRIES && !wp_next_scheduled(self::ACTIVATED_HOOK, $next)) {', '        if ($wp_user_id > 0 && !wp_next_scheduled(self::ACTIVATED_HOOK, $next)) {',
        array('PushTest::test_round14_the_activated_notification_without_a_lock_comes_back_later_a_bounded_number_of_times')),
    // Round 15: re-pointed: the lock is checked inside save_running_job(), right before every write of the job (the cursor
    // before each message, the counts after it, finish()).
    array('PN58-lost-lock-not-checked-before-each-message', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if ($locked && !self::holds_lock(self::lock_name())) {', '        if (false) {',
        array('PushTest::test_round14_a_run_whose_connection_lost_the_lock_stops_and_another_runner_continues', 'PushTest::test_round15_a_runner_that_lost_the_lock_mid_message_never_brings_the_finished_job_back')),
    // Round 15: re-pointed: finish() goes on (audit, event cleared) although its write was refused.
    array('PN59-lost-lock-not-checked-before-the-job-is-written', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if (!self::save_running_job($job, $locked)) {
            return false;
        }
        delete_option(self::CANCEL_OPTION);', '        self::save_running_job($job, $locked);
        delete_option(self::CANCEL_OPTION);',
        array('PushTest::test_round15_a_batch_that_loses_the_lock_just_before_finishing_writes_nothing_and_retries_later')),
    array('PN60-held-lock-never-checked-on-the-server', 'push', 'includes/push/class-evc-push-campaign.php',
        '        return (string) $wpdb->last_error === \'\' && (string) $mine === \'1\';', '        return true;',
        array('PushTest::test_round14_a_run_whose_connection_lost_the_lock_stops_and_another_runner_continues')),
    array('PN61-auto-activated-lost-lock-ignored', 'push', 'includes/push/class-evc-push-auto.php',
        '        if (!EVC_Push_Campaign::holds_lock(EVC_Push_Campaign::auto_lock_name())) {
            return \'lost_lock\';
        }
', '',
        array('PushTest::test_round14_a_run_whose_connection_lost_the_lock_stops_and_another_runner_continues')),
    array('PN62-auto-expiry-lost-lock-ignored', 'push', 'includes/push/class-evc-push-auto.php',
        '                if (!EVC_Push_Campaign::holds_lock(EVC_Push_Campaign::auto_lock_name())) {
                    // Round 14', '                if (false) {
                    // Round 14',
        // Round 15: the round-14 test no longer tells (the guarded run-state write after an earlier member stops it first).
        array('PushTest::test_round15_the_expiry_run_state_is_written_only_by_the_lock_holder_over_what_it_read')),
    array('PN64-activated-marker-read-through-the-cache', 'push', 'includes/push/class-evc-push-auto.php',
        '        wp_cache_delete($wp_user_id, \'user_meta\');
', '',
        array('PushTest::test_round14_the_activated_notification_reads_its_marker_fresh_not_from_a_stale_cache')),
    // STAGE-08 round 15 (round-14 review: M1 stale lock holder, L1 endless NO_LOCK, L2 LOST_LOCK like BUSY, L3 activated
    // retries, nits). Not a mutant: ignoring a refused write of the counts after a message (the next row's write or
    // finish() is refused as well: equivalent, it only stops later).
    array('PN65-job-write-ignores-the-job-id', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if (!is_array($fresh) || (string) ($fresh[\'id\'] ?? \'\') !== (string) ($job[\'id\'] ?? \'\')) {', '        if (!is_array($fresh)) {',
        // Round 16: re-pointed: the revision check now also refuses the round-15 scenario; here the revision matches.
        array('PushTest::test_round16_the_job_id_and_the_running_state_are_still_compared_when_the_revision_matches')),
    array('PN66-job-write-ignores-the-ended-state', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if (($fresh[\'state\'] ?? \'\') !== \'running\') {
            return false;
        }
', '',
        // Round 16: re-pointed (as PN65).
        array('PushTest::test_round16_the_job_id_and_the_running_state_are_still_compared_when_the_revision_matches')),
    array('PN67-job-write-without-compare', 'push', 'includes/push/class-evc-push-campaign.php',
        'WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)", $new, $name, $expected));', 'WHERE option_name = %s AND %s IS NOT NULL", $new, $name, $expected));',
        array('PushTest::test_round15_the_job_write_compares_and_replaces_in_one_statement')),
    array('PN68-cursor-saved-only-after-the-send', 'push', 'includes/push/class-evc-push-campaign.php',
        '            $job[\'touched\'] = time();
            if (!self::save_running_job($job)) {
                return self::refused();
            }
            if ($row[\'member_status\'] !== \'enabled\') {', '            if ($row[\'member_status\'] !== \'enabled\') {',
        array('PushTest::test_round15_a_runner_that_lost_the_lock_mid_message_never_brings_the_finished_job_back')),
    array('PN69-lost-lock-retried-at-once', 'push', 'includes/push/class-evc-push-campaign.php',
        '            $this->keep_alive($result === self::LOST_LOCK ? self::RETRY_SECONDS : 0);', '            $this->keep_alive();',
        array('PushTest::test_round15_a_batch_that_loses_the_lock_just_before_finishing_writes_nothing_and_retries_later')),
    array('PN70-no-lock-retried-for-ever', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if ($count < self::NO_LOCK_TRIES) {', '        if (true) {',
        array('PushTest::test_round15_cron_stops_a_job_that_never_gets_a_named_lock_and_the_club_pages_say_so')),
    // Round 16: re-pointed: the run is ended after a batch that got the lock and did not lose it (step()).
    array('PN71-no-lock-count-not-reset-by-a-locked-batch', 'push', 'includes/push/class-evc-push-campaign.php',
        '            if ($result !== self::LOST_LOCK) {
                delete_option(self::NO_LOCK_OPTION);
            }
', '',
        array('PushTest::test_round15_cron_stops_a_job_that_never_gets_a_named_lock_and_the_club_pages_say_so')),
    array('PN72-club-notice-missing', 'push', 'includes/push/class-evc-push-admin-page.php',
        '        if ($problem === null) {
            return \'\';', '        if (true) {
            return \'\';',
        array('PushTest::test_round15_cron_stops_a_job_that_never_gets_a_named_lock_and_the_club_pages_say_so')),
    array('PN73-club-notice-on-every-page', 'push', 'includes/push/class-evc-push-admin-page.php',
        '        if (strpos($page, self::PARENT_SLUG) !== 0 || !self::may_send(wp_get_current_user())) {', '        if (!self::may_send(wp_get_current_user())) {',
        array('PushTest::test_round15_cron_stops_a_job_that_never_gets_a_named_lock_and_the_club_pages_say_so')),
    // Round 16: re-pointed: the lock-free stop of a cancel moved into cancel_without_lock() (same intent).
    array('PN74-cancel-without-any-lock-only-recorded', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if ($this->finish($job, self::CANCELLED, false)) {
            return self::OK;
        }', '        if (false) {
            return self::OK;
        }',
        array('PushTest::test_round13_without_a_named_lock_nothing_is_sent_and_the_page_says_why')),
    array('PN75-page-continues-after-repeated-lost-locks', 'push', 'includes/push/class-evc-push-admin-page.php',
        '$running && !$no_lock && $lost < self::LOST_LOCK_STOP, $lost);', '$running && !$no_lock, $lost);',
        array('PushTest::test_round15_the_page_says_when_a_batch_lost_the_lock_and_stops_continuing_after_three_in_a_row')),
    array('PN76-lost-locks-not-counted-in-a-row', 'push', 'includes/push/class-evc-push-admin-page.php',
        "'lost' => min(99, self::lost_count(\$post[self::FIELD_LOST] ?? null) + 1)", "'lost' => 1",
        array('PushTest::test_round15_the_page_says_when_a_batch_lost_the_lock_and_stops_continuing_after_three_in_a_row')),
    array('PN77-activated-busy-loses-the-try-number', 'push', 'includes/push/class-evc-push-auto.php',
        '                wp_schedule_single_event(time() + 60, self::ACTIVATED_HOOK, array($wp_user_id, $attempt));', '                wp_schedule_single_event(time() + 60, self::ACTIVATED_HOOK, array($wp_user_id));',
        array('PushTest::test_round15_the_activated_notification_keeps_its_try_number_when_busy_and_retries_a_lost_lock')),
    array('PN78-activated-lost-lock-dropped', 'push', 'includes/push/class-evc-push-auto.php',
        '        if ($result === \'lost_lock\') {', '        if (false) {',
        array('PushTest::test_round15_the_activated_notification_keeps_its_try_number_when_busy_and_retries_a_lost_lock')),
    array('PN79-run-state-written-without-the-lock', 'push', 'includes/push/class-evc-push-auto.php',
        '    private function save_run(array $run, ?string &$raw): bool {
        if (!EVC_Push_Campaign::holds_lock(EVC_Push_Campaign::auto_lock_name())) {', '    private function save_run(array $run, ?string &$raw): bool {
        if (false) {',
        array('PushTest::test_round15_the_expiry_run_state_is_written_only_by_the_lock_holder_over_what_it_read')),
    array('PN80-run-state-written-blindly', 'push', 'includes/push/class-evc-push-auto.php',
        '        if (!EVC_Push_Campaign::replace_option(self::RUN_OPTION, $raw, $new)) {', '        if (!EVC_Push_Campaign::replace_option(self::RUN_OPTION, EVC_Push_Campaign::fresh_raw(self::RUN_OPTION), $new)) {',
        array('PushTest::test_round15_the_expiry_run_state_is_written_only_by_the_lock_holder_over_what_it_read')),
    array('PN81-audit-ties-in-the-wrong-order', 'push', 'includes/push/class-evc-push-campaign.php',
        '(int) ($store[0][\'at\'] ?? 0) > (int) ($stores[$pick][0][\'at\'] ?? 0)', '(int) ($store[0][\'at\'] ?? 0) >= (int) ($stores[$pick][0][\'at\'] ?? 0)',
        array('PushTest::test_round15_the_audit_merges_the_stores_newest_first')),
    array('PN82-audit-not-capped', 'push', 'includes/push/class-evc-push-campaign.php',
        '        while (count($merged) < self::AUDIT_KEEP) {', '        while (true) {',
        array('PushTest::test_round15_the_audit_merges_the_stores_newest_first')),
    // STAGE-08 round 16 (round-15 review: L-a revision compared, L-b refused cancel / takeover, L-c LOST_LOCK bounded, nit).
    // Not a mutant: save_running_job() taking the job by value again (every batch's second save is then refused: it breaks
    // nearly every push test, not a subtle survivor).
    array('PN84-job-write-ignores-the-revision', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if ((int) ($fresh[\'rev\'] ?? 0) !== (int) ($job[\'rev\'] ?? 0)) {
            return false;
        }
', '',
        array('PushTest::test_round16_a_write_by_a_stale_runner_refuses_the_holders_next_save_and_no_row_goes_twice')),
    array('PN85-compare-and-replace-by-collation', 'push', 'includes/push/class-evc-push-campaign.php',
        'AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)"', 'AND option_value = %s"',
        array('PushTest::test_round16_the_compare_and_replace_compares_the_stored_value_byte_for_byte')),
    array('PN86-refused-cancel-reads-as-stopped', 'push', 'includes/push/class-evc-push-campaign.php',
        '            if ($this->finish($job, self::CANCELLED)) {
                return self::OK;
            }
            // Round 16 (L-c)', '            $this->finish($job, self::CANCELLED);
            return self::OK;
            // Round 16 (L-c)',
        array('PushTest::test_round16_a_cancel_or_a_takeover_whose_write_under_the_lock_is_refused_does_not_say_it_happened')),
    array('PN87-refused-takeover-ignored', 'push', 'includes/push/class-evc-push-campaign.php',
        '                if (!$this->finish($job, \'stopped\')) {', '                if (!$this->finish($job, \'stopped\') && false) {',
        // Round 17: re-pointed. Without the D29-removed rate limit the round-16 test (lock gone) no longer tells: start()
        // stops at its own lock check before the job write. The new test refuses the takeover while the lock is held.
        array('PushTest::test_round17_a_takeover_refused_while_holding_the_lock_answers_busy_and_creates_nothing')),
    array('PN88-cancel-lock-free-without-the-count', 'push', 'includes/push/class-evc-push-campaign.php',
        '            if (!self::holds_lock(self::lock_name()) && self::no_lock_count($job) > 0) {', '            if (!self::holds_lock(self::lock_name())) {',
        array('PushTest::test_round16_a_cancel_or_a_takeover_whose_write_under_the_lock_is_refused_does_not_say_it_happened')),
    array('PN89-lost-lock-not-counted', 'push', 'includes/push/class-evc-push-campaign.php',
        '        if ($result === self::NO_LOCK || $result === self::LOST_LOCK) {
            $this->no_lock_seen();', '        if ($result === self::NO_LOCK) {
            $this->no_lock_seen();',
        array('PushTest::test_round16_a_lock_lost_in_every_batch_ends_the_job_after_the_same_bound_and_cancel_can_end_it')),
    array('PN90-lost-lock-batch-resets-the-count', 'push', 'includes/push/class-evc-push-campaign.php',
        '            if ($result !== self::LOST_LOCK) {
                delete_option(self::NO_LOCK_OPTION);', '            if (true) {
                delete_option(self::NO_LOCK_OPTION);',
        array('PushTest::test_round16_a_lock_lost_in_every_batch_ends_the_job_after_the_same_bound_and_cancel_can_end_it')),
    array('PN91-cancel-of-a-lost-lock-job-left-pending', 'push', 'includes/push/class-evc-push-campaign.php',
        '            if (!self::holds_lock(self::lock_name()) && self::no_lock_count($job) > 0) {', '            if (false) {',
        array('PushTest::test_round16_a_lock_lost_in_every_batch_ends_the_job_after_the_same_bound_and_cancel_can_end_it')),
    // STAGE-08 round 17: round-16 review N1 (PN67 / PN85 re-pointed to CAST(… AS BINARY)) and N2; owner decision D29 removed
    // the administrators' rate limit, and with it PN15, PN16, PN46, PN63, PN83 and PN92 (their code no longer exists).
    array('PN93-db-error-reads-as-written', 'push', 'includes/push/class-evc-push-campaign.php',
        '        return $changed === 1;', '        return $changed !== 0;',
        array('PushTest::test_round17_a_compare_and_replace_that_fails_with_a_database_error_counts_as_not_written')),
    array('AT43-mismatched-vapid-pair-reads-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '        if ($problem !== null) {
            return self::row(\'push_vapid\'', '        if (false) {
            return self::row(\'push_vapid\'',
        array('ReadinessTest::test_round12_the_vapid_keys_read_ok_only_as_a_matching_pair_and_are_never_shown')),
    array('AT44-missing-push-rights-read-ok', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '            return self::row(\'push_schema\', $label, self::WRONG,', '            return self::row(\'push_schema\', $label, self::OK,',
        array('ReadinessTest::test_round12_the_push_table_row_reads_the_users_rights_without_writing')),
    array('AT45-push-rights-without-update', 'admin_tools', 'includes/class-evc-db-grants.php',
        '    const PUSH_PRIVILEGES = array(\'SELECT\', \'INSERT\', \'UPDATE\');', '    const PUSH_PRIVILEGES = array(\'SELECT\', \'INSERT\');',
        array('ReadinessTest::test_round12_the_push_table_row_reads_the_users_rights_without_writing')),
    array('AT46-push-table-below-5-not-explained', 'admin_tools', 'includes/admin/class-evc-readiness.php',
        '        if ($applied < self::PUSH_SCHEMA_VERSION) {', '        if ($applied < 2) {',
        array('ReadinessTest::test_round12_push_rows_without_configuration')),
    // STAGE-08 round 18: round-17 review Low 2 (R17W-3, the reviewer's name), owner decisions D30 (in-app messages: PN94-PN111),
    // D32 (password confirmation: OB39, OB40) and D31 (Club links: LK1-LK4, AT47, AT48). PN30 / PN34 re-pointed.
    array('R17W-3-start-writes-without-holding-the-lock', 'push', 'includes/push/class-evc-push-campaign.php',
        '            if (!self::holds_lock(self::lock_name())) {
                EVC_Club_Messages::discard($message);
                return array(\'result\' => self::LOST_LOCK);
            }
', '',
        array('PushTest::test_round18_a_lock_lost_before_the_job_write_creates_neither_a_job_nor_a_message')),
    array('PN94-script-content-kept-as-text', 'push', 'includes/push/class-evc-club-messages.php',
        '        $html = (string) preg_replace(\'#<(script|style|iframe|object|embed|noscript|template|textarea|select|svg|math|title|head)\\b[^>]*>.*?</\\1\\s*>#isu\', \'\', $html);', '        $html = (string) $html;',
        array('PushTest::test_round18_d30_the_body_is_sanitised_by_an_explicit_allowlist')),
    array('PN95-any-colour-value', 'push', 'includes/push/class-evc-club-messages.php',
        '            if ($prop === \'color\' && (preg_match(', '            if ($prop === \'color\' || (preg_match(',
        array('PushTest::test_round18_d30_the_body_is_sanitised_by_an_explicit_allowlist')),
    array('PN96-image-of-another-site', 'push', 'includes/push/class-evc-club-messages.php',
        '            if (strpos($src, $prefix . \'/\') === 0) {', '            if (true) {',
        array('PushTest::test_round18_d30_the_body_is_sanitised_by_an_explicit_allowlist')),
    array('PN97-any-link-scheme', 'push', 'includes/push/class-evc-club-messages.php',
        '        return is_array($parts) && isset($parts[\'scheme\'], $parts[\'host\']) && in_array(strtolower($parts[\'scheme\']), array(\'http\', \'https\'), true) && $parts[\'host\'] !== \'\';', '        return true;',
        array('PushTest::test_round18_d30_the_body_is_sanitised_by_an_explicit_allowlist')),
    array('PN98-message-open-to-non-recipients', 'push', 'includes/push/class-evc-club-messages.php',
        '        return in_array((string) $wp_user_id, array_map(\'strval\', get_post_meta($id, self::META_RECIPIENT, false)), true);', '        return true;',
        array('PushTest::test_round18_d30_a_send_leaves_one_message_that_only_its_audience_reads')),
    array('PN99-list-shows-others-messages', 'push', 'includes/push/class-evc-club-messages.php',
        '                array(\'key\' => self::META_RECIPIENTS, \'value\' => \',\' . $wp_user_id . \',\', \'compare\' => \'LIKE\'),', '                array(\'key\' => self::META_RECIPIENTS, \'compare\' => \'EXISTS\'),',
        array('PushTest::test_round18_d30_a_send_leaves_one_message_that_only_its_audience_reads', 'PushTest::test_round19_the_recipient_snapshot_is_one_compact_row_and_the_id_match_is_exact')),
    array('PN100-draft-is-visible', 'push', 'includes/push/class-evc-club-messages.php',
        ' || $post->post_type !== self::POST_TYPE || $post->post_status !== self::STATUS_SENT) {', ' || $post->post_type !== self::POST_TYPE) {',
        array('PushTest::test_round18_d30_a_message_to_all_reaches_every_enabled_member_and_is_sanitised_again_on_the_way_out')),
    array('PN101-failed-job-write-keeps-the-draft', 'push', 'includes/push/class-evc-push-campaign.php',
        '                EVC_Club_Messages::discard($message);
                throw $e;', '                throw $e;',
        array('PushTest::test_round18_a_lock_lost_before_the_job_write_creates_neither_a_job_nor_a_message')),
    array('PN102-no-audience-snapshot', 'push', 'includes/push/class-evc-push-campaign.php',
        '            if ($audience !== \'all\') {
                $reach = $this->recipients($audience, $days);', '            if (false) {
                $reach = $this->recipients($audience, $days);',
        array('PushTest::test_round18_d30_a_send_leaves_one_message_that_only_its_audience_reads')),
    array('PN103-notification-without-its-message', 'push', 'includes/push/class-evc-push-campaign.php',
        '(int) ($job[\'message\'] ?? 0));', '0);',
        array('PushTest::test_round18_d30_a_send_leaves_one_message_that_only_its_audience_reads')),
    array('PN104-till-account-may-edit-messages', 'push', 'includes/push/class-evc-club-messages.php',
        '        return !$user instanceof WP_User || EVC_Staff_Role::has_staff_role($user) ? array(\'do_not_allow\') : $caps;', '        return $caps;',
        array('PushTest::test_round18_d30_the_message_type_is_private_everywhere_and_never_the_till_accounts')),
    array('PN105-message-type-in-the-rest-api', 'push', 'includes/push/class-evc-club-messages.php',
        '            \'show_in_rest\' => false,', '            \'show_in_rest\' => true,',
        array('PushTest::test_round18_d30_the_message_type_is_private_everywhere_and_never_the_till_accounts')),
    array('PN106-message-type-publicly-queryable', 'push', 'includes/push/class-evc-club-messages.php',
        '            \'publicly_queryable\' => false,', '            \'publicly_queryable\' => true,',
        array('PushTest::test_round18_d30_the_message_type_is_private_everywhere_and_never_the_till_accounts')),
    array('PN107-opening-does-not-mark-read', 'push', 'includes/push/class-evc-rest-me-messages-controller.php',
        '        EVC_Club_Messages::mark_read($user, $id);
', '',
        array('PushTest::test_round18_d30_a_send_leaves_one_message_that_only_its_audience_reads')),
    array('PN108-not-a-member-reads-as-unavailable', 'push', 'includes/push/class-evc-rest-me-messages-controller.php',
        '        if ($state === \'not_member\') {', '        if (false) {',
        array('PushTest::test_round18_d30_a_send_leaves_one_message_that_only_its_audience_reads')),
    array('PN109-body-not-cleaned-on-the-way-out', 'push', 'includes/push/class-evc-club-messages.php',
        '        return $post instanceof WP_Post ? self::sanitize_html((string) $post->post_content) : \'\';', '        return $post instanceof WP_Post ? (string) $post->post_content : \'\';',
        array('PushTest::test_round18_d30_a_message_to_all_reaches_every_enabled_member_and_is_sanitised_again_on_the_way_out')),
    array('PN110-message-length-not-checked', 'push', 'includes/push/class-evc-push-admin-page.php',
        '        if ($problem === null && strlen($rich) > EVC_Club_Messages::MAX_HTML) {', '        if (false) {',
        array('PushTest::test_round18_d30_the_page_writes_with_the_editor_and_previews_the_formatted_message')),
    array('PN111-member-page-without-messages', 'push', 'includes/push/class-evc-push-feature.php',
        '        $config = array(\'clubMessages\' => true);', '        $config = array();',
        array('PushTest::test_the_flag_wires_the_route_the_menu_and_the_batch_hook')),
    array('PN112-image-encoded-path-tricks-allowed', 'push', 'includes/push/class-evc-club-messages.php',
        '        if (preg_match(\'/%(?:25|2e|2f|5c)/i\', $src) === 1) {', '        if (false) {',
        array('PushTest::test_round19_allowed_image_refuses_encoded_dots_slashes_and_backslashes')),
    array('PN113-image-double-encoding-allowed', 'push', 'includes/push/class-evc-club-messages.php',
        '        if (preg_match(\'/%(?:25|2e|2f|5c)/i\', $src) === 1) {', '        if (preg_match(\'/%(?:2e|2f|5c)/i\', $src) === 1) {',
        array('PushTest::test_round19_allowed_image_refuses_encoded_dots_slashes_and_backslashes')),
    array('PN114-image-encoded-backslash-allowed', 'push', 'includes/push/class-evc-club-messages.php',
        '        if (preg_match(\'/%(?:25|2e|2f|5c)/i\', $src) === 1) {', '        if (preg_match(\'/%(?:25|2e|2f)/i\', $src) === 1) {',
        array('PushTest::test_round19_allowed_image_refuses_encoded_dots_slashes_and_backslashes')),
    array('PN115-image-encoded-slash-allowed', 'push', 'includes/push/class-evc-club-messages.php',
        '        if (preg_match(\'/%(?:25|2e|2f|5c)/i\', $src) === 1) {', '        if (preg_match(\'/%(?:25|2e|5c)/i\', $src) === 1) {',
        array('PushTest::test_round19_allowed_image_refuses_encoded_dots_slashes_and_backslashes')),
    array('PN116-image-upper-case-encoding-allowed', 'push', 'includes/push/class-evc-club-messages.php',
        '        if (preg_match(\'/%(?:25|2e|2f|5c)/i\', $src) === 1) {', '        if (preg_match(\'/%(?:25|2e|2f|5c)/\', $src) === 1) {',
        array('PushTest::test_round19_allowed_image_refuses_encoded_dots_slashes_and_backslashes')),
    array('PN117-image-encoded-dot-allowed', 'push', 'includes/push/class-evc-club-messages.php',
        '        if (preg_match(\'/%(?:25|2e|2f|5c)/i\', $src) === 1) {', '        if (preg_match(\'/%(?:25|2f|5c)/i\', $src) === 1) {',
        array('PushTest::test_round19_allowed_image_refuses_encoded_dots_slashes_and_backslashes')),
    array('PN118-image-encoded-control-character-allowed', 'push', 'includes/push/class-evc-club-messages.php',
        '        if (preg_match(\'/[\x00-\x1f\x7f]/\', rawurldecode($src)) === 1) {', '        if (false) {',
        array('PushTest::test_round19_allowed_image_refuses_encoded_dots_slashes_and_backslashes')),
    array('PN119-snapshot-unbounded', 'push', 'includes/push/class-evc-push-campaign.php',
        '                    if ($audience !== \'all\' && count($users) > self::MAX_RECIPIENTS) {', '                    if (false) {',
        array('PushTest::test_round19_an_audience_over_the_bound_is_refused_before_anything_is_sent_or_stored')),
    array('PN120-snapshot-scan-unbounded', 'push', 'includes/push/class-evc-push-campaign.php',
        '                if ($audience !== \'all\' && ++$scanned > self::MAX_SCAN) {', '                if (false) {',
        array('PushTest::test_round19_the_snapshot_reads_at_most_the_scan_bound_of_members')),
    array('PN121-draft-keeps-an-oversized-list', 'push', 'includes/push/class-evc-club-messages.php',
        '            if (count($ids) > EVC_Push_Campaign::MAX_RECIPIENTS) {', '            if (false) {',
        array('PushTest::test_round19_the_snapshot_has_an_upper_bound_and_the_row_is_the_same_size_class')),
    array('PN122-snapshot-row-without-closing-comma', 'push', 'includes/push/class-evc-club-messages.php',
        '            update_post_meta($id, self::META_RECIPIENTS, $ids === array() ? \',\' : \',\' . implode(\',\', $ids) . \',\');', '            update_post_meta($id, self::META_RECIPIENTS, $ids === array() ? \',\' : \',\' . implode(\',\', $ids));',
        array('PushTest::test_round19_the_recipient_snapshot_is_one_compact_row_and_the_id_match_is_exact')),
    array('PN123-list-matches-part-of-an-id', 'push', 'includes/push/class-evc-club-messages.php',
        '                array(\'key\' => self::META_RECIPIENTS, \'value\' => \',\' . $wp_user_id . \',\', \'compare\' => \'LIKE\'),', '                array(\'key\' => self::META_RECIPIENTS, \'value\' => (string) $wp_user_id, \'compare\' => \'LIKE\'),',
        array('PushTest::test_round19_the_recipient_snapshot_is_one_compact_row_and_the_id_match_is_exact')),
    array('PN124-open-matches-part-of-an-id', 'push', 'includes/push/class-evc-club-messages.php',
        '        if (strpos((string) get_post_meta($id, self::META_RECIPIENTS, true), \',\' . $wp_user_id . \',\') !== false) {', '        if (strpos((string) get_post_meta($id, self::META_RECIPIENTS, true), (string) $wp_user_id) !== false) {',
        array('PushTest::test_round19_the_recipient_snapshot_is_one_compact_row_and_the_id_match_is_exact')),
    array('PN125-legacy-recipient-rows-ignored-in-the-list', 'push', 'includes/push/class-evc-club-messages.php',
        '                array(\'key\' => self::META_RECIPIENT, \'value\' => (string) $wp_user_id),', '                array(\'key\' => self::META_RECIPIENT, \'value\' => \'0\'),',
        array('PushTest::test_round19_the_recipient_snapshot_is_one_compact_row_and_the_id_match_is_exact')),
    array('PN126-preview-ignores-a-too-large-audience', 'push', 'includes/push/class-evc-push-admin-page.php',
        '            if ($reach[\'result\'] !== EVC_Push_Campaign::OK) {', '            if (false) {',
        array('PushTest::test_round19_an_audience_over_the_bound_is_refused_before_anything_is_sent_or_stored')),
    array('OB39-different-confirmation-accepted', 'onboarding', 'includes/class-evc-onboarding-rules.php',
        '        } elseif (!is_string($password) || !hash_equals($password, $confirm)) {', '        } elseif (false) {',
        array('OnboardingTest::test_round18_d32_the_route_refuses_a_missing_or_different_confirmation_and_creates_nothing')),
    array('OB40-confirmation-optional', 'onboarding', 'includes/class-evc-onboarding-rules.php',
        '        if (!is_string($confirm) || $confirm === \'\') {
            $errors[\'confirm\'] = self::CONFIRM_MISSING;', '        if (!is_string($confirm) || $confirm === \'\') {
            $confirm = is_string($password) ? $password : \'\';
        }
        if (false) {
            $errors[\'confirm\'] = self::CONFIRM_MISSING;',
        array('OnboardingTest::test_round18_d32_the_route_refuses_a_missing_or_different_confirmation_and_creates_nothing')),
    array('LK1-till-link-without-the-staff-app', 'onboarding', 'includes/admin/class-evc-club-links.php',
        '        if (EVC_Staff_Feature::enabled()) {', '        if (true) {',
        array('ClubLinksTest::test_round18_d31_the_join_poster_and_member_links_follow_the_permalinks_and_the_install_folder')),
    array('LK2-join-links-ignore-their-flag', 'onboarding', 'includes/admin/class-evc-club-links.php',
        '        if (EVC_Onboarding_Feature::enabled()) {', '        if (false) {',
        array('ClubLinksTest::test_round18_d31_the_join_poster_and_member_links_follow_the_permalinks_and_the_install_folder')),
    array('LK3-customer-login-does-not-return', 'onboarding', 'includes/admin/class-evc-club-links.php',
        'wp_login_url(EVC_Customer_Shell::shell_url())', 'wp_login_url()',
        array('ClubLinksTest::test_round18_d31_the_join_poster_and_member_links_follow_the_permalinks_and_the_install_folder')),
    array('LK4-till-gets-no-links', 'enabled', 'includes/staff/class-evc-staff-shell.php',
        '            \'links\' => EVC_Club_Links::staff(),', '            \'links\' => array(),',
        array('StaffShellTest::test_round18_d31_the_till_gets_only_the_enabled_club_links_built_for_the_site')),
    array('AT47-links-without-the-club-capability', 'admin_tools', 'includes/admin/class-evc-staff-account-page.php',
        '        if (current_user_can(EVC_Staff_Role::CAP_MANAGE) && !EVC_Staff_Role::has_staff_role(wp_get_current_user())) {', '        if (true) {',
        array('StaffAccountAdminTest::test_round18_d31_the_club_page_lists_the_links_of_the_enabled_features_with_copy_buttons')),
    array('AT48-links-to-pages-that-do-not-exist', 'admin_tools', 'includes/admin/class-evc-club-links.php',
        '            if ($url !== \'\') {', '            if (true) {',
        array('StaffAccountAdminTest::test_round18_d31_the_club_page_lists_the_links_of_the_enabled_features_with_copy_buttons')),
    array('CT1-cash-flag-accepts-truthy-values', 'disabled', 'includes/cashtill/class-evc-cash-till-feature.php',
        '        return $value === true;', '        return (bool) $value;',
        array('CashTillOffTest::test_the_constant_needs_the_exact_boolean_true')),
    array('CT2-service-ready-without-the-completion-path', 'cash_till', 'includes/cashtill/class-evc-cash-till-service.php',
        '        return $this->secret !== \'\' && ($this->confirmer)() instanceof EVC_Wc_Completion_Confirmer;', '        return true;',
        array('CashTillNoCommerceTest::test_the_service_is_not_ready_without_the_completion_path')),
    array('CT3-forged-token-accepted', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-service.php',
        '        if ($token_state !== EVC_Cash_Till_Rules::TOKEN_OK) {', '        if (false) {',
        array('CashTillCommerceTest::test_a_ref_or_token_cannot_be_forged_or_replayed_across_sessions')),
    array('CT4-open-order-ignored', 'commerce_cash_till', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        return $open > 0 ? \'open_order\' : null;', '        return null;',
        array('CashTillCommerceTest::test_an_open_bank_transfer_order_blocks_cash')),
    array('CT5-active-member-activated-again', 'commerce_cash_till', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ($active > 0) {', '        if (false) {',
        array('CashTillCommerceTest::test_a_second_activation_for_the_same_customer_is_refused_and_creates_nothing')),
    array('CT6-terms-not-required', 'commerce_cash_till', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if (!EVC_Cash_Till_Rules::terms_accepted(get_user_meta($customer, EVC_Cash_Till_Rules::TERMS_META, true))) {', '        if (false) {',
        array('CashTillCommerceTest::test_the_activation_itself_refuses_a_customer_without_the_terms_and_any_non_customer')),
    array('CT7-non-customer-activated', 'commerce_cash_till', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if (!EVC_Cash_Till_Rules::customer_only((array) $user->roles)) {', '        if (false) {',
        array('CashTillCommerceTest::test_the_activation_itself_refuses_a_customer_without_the_terms_and_any_non_customer')),
    array('CT8-any-account-may-confirm-cash', 'commerce_cash_till', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if (!EVC_Staff_Role::is_restricted_staff_account($user) || EVC_Staff_Auth::is_disabled($actor) || !user_can($user, EVC_Staff_Role::CAP_REDEEM)) {', '        if (false) {',
        array('CashTillCommerceTest::test_the_customer_cannot_activate_himself_and_a_disabled_till_account_cannot')),
    array('CT9-customer-may-activate-himself', 'commerce_cash_till', 'includes/customer/class-evc-wc-completion-confirmer.php',
        "        if (\$customer > 0 && \$actor === \$customer) {\n            \$why = 'customer'; // never his own cash confirmation\n            return \$why;\n        }\n        if (!EVC_Staff_Role::is_restricted_staff_account(", "        if (false) {\n            \$why = 'customer'; // never his own cash confirmation\n            return \$why;\n        }\n        if (!EVC_Staff_Role::is_restricted_staff_account(",
        array('CashTillCommerceTest::test_the_customer_cannot_activate_himself_and_a_disabled_till_account_cannot')),
    array('CT11-cash-evidence-not-distinguished', 'commerce_cash_till', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        $this->evidence = $this->is_till_order($order) ? EVC_Payment_Evidence::KIND_STAFF_CASH_CONFIRMATION : EVC_Payment_Evidence::KIND_WC_ORDER;', '        $this->evidence = EVC_Payment_Evidence::KIND_WC_ORDER;',
        array('CashTillCommerceTest::test_cash_activation_end_to_end_uses_the_one_trusted_machinery')),
    array('CT12-open-order-reported-as-not-eligible', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-service.php',
        '            if ($r->reason === \'open_order\') {', '            if ($r->reason === \'open_order_x\') {',
        array('CashTillCommerceTest::test_an_open_bank_transfer_order_blocks_cash')),
    array('CT13-activation-not-audited', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-service.php',
        '        $this->audit->add(($this->now)(), $session_ref, $customer, (int) ($r->order_id ?? 0), $status);', '',
        array('CashTillCommerceTest::test_cash_activation_end_to_end_uses_the_one_trusted_machinery')),
    array('CT14-search-not-rate-limited', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-service.php',
        '        if (!$this->allow(self::SEARCH, $session_ref, self::SEARCH_MAX)) {', '        if (false) {',
        array('CashTillCommerceTest::test_a_search_that_is_too_short_is_refused_and_the_budget_is_limited')),
    array('CT15-search-lists-more-than-five', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-service.php',
        '        $results = array_slice(array_merge($ready, $others), 0, EVC_Cash_Till_Rules::MAX_RESULTS);', '        $results = array_merge($ready, $others);',
        array('CashTillCommerceTest::test_only_self_registered_customers_with_the_terms_are_found_and_at_most_five')),
    array('CT10-hand-forged-marker-trusted', 'commerce_cash_till', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '            && hash_equals($this->till_marker($order_id, $customer), $meta);', '            && true;',
        array('CashTillCommerceTest::test_a_hand_forged_cash_order_completed_by_a_manager_is_a_plain_order_confirmation')),
    array('CT19-recovery-skips-the-till-recheck', 'commerce', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ($this->till_problem($actor, $order) === null) {', '        if (true) {',
        array('WcCompletionTest::test_a_staff_user_who_lost_the_right_before_the_recovery_stops_it_visibly')),
    array('CT20-manager-followup-called-pending', 'cash_till', 'includes/cashtill/class-evc-cash-till-service.php',
        '($r->followup !== null && strpos((string) $r->followup, EVC_Cash_Till_Rules::FOLLOWUP_OPEN_PREFIX) === 0)', '$r->followup !== null',
        array('CashTillNoCommerceTest::test_a_followup_that_the_recovery_will_not_retry_is_never_called_pending')),
    array('CT21-manager-followup-called-failed', 'cash_till', 'includes/cashtill/class-evc-cash-till-service.php',
        "            return 'manager_required'; // taken", "            return 'failed'; // taken",
        array('CashTillNoCommerceTest::test_a_followup_that_the_recovery_will_not_retry_is_never_called_pending')),
    array('CT22-expired-confirmation-called-not-eligible', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-service.php',
        '        if ($token_state === EVC_Cash_Till_Rules::TOKEN_EXPIRED) {', '        if (false) {',
        array('CashTillCommerceTest::test_an_expired_confirmation_gets_its_own_answer_and_creates_nothing')),
    array('CT23-search-oldest-first', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-search.php',
        'ORDER BY user_id DESC LIMIT', 'ORDER BY user_id ASC LIMIT',
        array('CashTillCommerceTest::test_the_surname_search_finds_the_newest_and_ignores_accents_and_case')),
    array('CT24-search-does-not-fold-the-stored-surname', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-search.php',
        '        $a = EVC_Cash_Till_Rules::fold($stored);', '        $a = $stored;',
        array('CashTillCommerceTest::test_the_surname_search_finds_the_newest_and_ignores_accents_and_case')),
    array('CT25-deposit-text-on-a-finished-order', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-thankyou.php',
        "        if (!in_array((string) \$order->get_status(), array('pending', 'on-hold', 'processing'), true)) {", '        if (false) {',
        array('CashTillCommerceTest::test_the_order_received_text_for_a_bank_transfer_club_order')),
    array('CT26-constant-ignored-upgrade-site', 'cash_till_off', 'includes/cashtill/class-evc-cash-till-feature.php',
        '        return defined(self::CONSTANT) && self::is_enabled_value(constant(self::CONSTANT))
            && EVC_Staff_Feature::enabled()', '        return EVC_Staff_Feature::enabled()',
        array('CashTillUpgradeOffTest::test_every_prerequisite_is_on_and_the_feature_is_still_off')),
    array('CT27-constant-ignored-upgrade-site-real-stack', 'commerce_cash_till_off', 'includes/cashtill/class-evc-cash-till-feature.php',
        '        return defined(self::CONSTANT) && self::is_enabled_value(constant(self::CONSTANT))
            && EVC_Staff_Feature::enabled()', '        return EVC_Staff_Feature::enabled()',
        array('CashTillUpgradeOffCommerceTest::test_no_cash_route_and_no_session_flag_with_the_real_stack')),
    array('CT16-owner-list-shows-unsigned-orders', 'commerce_cash_till', 'includes/cashtill/class-evc-cash-till-admin-page.php',
        '            if (!is_string($meta) || $meta === \'\' || !hash_equals($this->config->ref(EVC_Cash_Till_Rules::MARKER_NAMESPACE, $id . \':\' . $customer), $meta)) {', '            if (false) {',
        array('CashTillCommerceTest::test_a_forged_cash_order_is_not_trusted')),
    array('CT17-held-member-lock-reported-as-success', 'commerce_cash_till', 'includes/customer/class-evc-wc-completion-confirmer.php',
        '        if ($result === null) {
            return new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::UNAVAILABLE, \'member_locked\');', '        if ($result === null) {
            return new EVC_Wc_Completion_Result(EVC_Wc_Completion_Result::RECORDED, \'member_locked\');',
        array('CashTillCommerceTest::test_a_held_member_lock_creates_nothing_and_a_retry_succeeds')),
    array('CT18-till-routes-open-to-any-account', 'commerce_cash_till', 'includes/cashtill/class-evc-rest-cash-till-controller.php',
        '        return EVC_Staff_Auth::authorize($request, EVC_Staff_Role::CAP_REDEEM);', '        return true;',
        array('CashTillCommerceTest::test_only_the_till_account_may_use_the_routes')),
);

/** Output of the most recent suite run (printed only when the baseline fails). */
$evc_last_output = '';

/** A GitHub Actions error annotation (the job log is not always readable; annotations are). */
function evc_mutation_ci_error(string $message): void {
    if ((string) getenv('GITHUB_ACTIONS') === 'true') {
        echo '::error title=WP mutation::' . str_replace(array('%', "\r", "\n"), array('%25', '%0D', '%0A'), substr($message, 0, 4000)) . "\n";
    }
}

function evc_wp_suite(string $root, string $mode, ?string $junit = null, ?string $filter = null): int {
    global $evc_last_output;
    if ($mode === 'customer') {
        $suite = 'wp-customer';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled'));
    } elseif ($mode === 'commerce') {
        $suite = 'wp-commerce';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled'));
    } elseif ($mode === 'migrations') {
        // STAGE-04A: EVC_CLUB_MIGRATIONS_ENABLED = true (separate process, own constant).
        $suite = 'wp-migrations';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'disabled', 'EVC_TEST_CLUB_MIGRATIONS_FLAG' => 'enabled'));
    } elseif ($mode === 'redemption') {
        // STAGE-05A: staff flag ON + EVC_CLUB_REDEMPTION_SOURCE = 'club_db_v1', no other Club constants.
        $suite = 'wp-redemption';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'enabled', 'EVC_TEST_CUSTOMER_FLAG' => 'disabled', 'EVC_TEST_CLUB_REDEMPTION_FLAG' => 'enabled'));
    } elseif ($mode === 'commerce_redeem') {
        // STAGE-05A: the real commerce site with staff flag ON + EVC_CLUB_REDEMPTION_SOURCE = 'club_db_v1'.
        $suite = 'wp-commerce-redeem';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'enabled', 'EVC_TEST_CUSTOMER_FLAG' => 'disabled', 'EVC_TEST_CLUB_REDEMPTION_FLAG' => 'enabled'));
    } elseif ($mode === 'commerce_on') {
        // STAGE-03D: the same site with EVC_CLUB_WC_COMPLETION_ENABLED = true (separate process, own constant).
        $suite = 'wp-commerce-on';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_WC_COMPLETION_FLAG' => 'enabled'));
    } elseif ($mode === 'commerce_fluentcrm') {
        // STAGE-06 round 2: the real commerce site + EVC_CLUB_FLUENTCRM_SYNC_ENABLED + the TEST-ONLY fake FluentCRM API.
        $suite = 'wp-commerce-fluentcrm';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_FLUENTCRM_FLAG' => 'enabled'));
    } elseif ($mode === 'onboarding') {
        // STAGE-07: customer flag ON + EVC_CLUB_ONBOARDING_ENABLED = true, no commerce plugins.
        $suite = 'wp-onboarding';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_ONBOARDING_FLAG' => 'enabled'));
    } elseif ($mode === 'commerce_onboarding') {
        // STAGE-07: the same over the real commerce site.
        $suite = 'wp-commerce-onboarding';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_ONBOARDING_FLAG' => 'enabled'));
    } elseif ($mode === 'admin_tools') {
        // STAGE-08: EVC_CLUB_ADMIN_TOOLS_ENABLED = true, no commerce plugins.
        $suite = 'wp-admin-tools';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'disabled', 'EVC_TEST_ADMIN_TOOLS_FLAG' => 'enabled'));
    } elseif ($mode === 'commerce_admin_tools') {
        // STAGE-08: the readiness checks over the real commerce site (customer + onboarding + admin pages ON).
        $suite = 'wp-commerce-admin-tools';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_ONBOARDING_FLAG' => 'enabled', 'EVC_TEST_ADMIN_TOOLS_FLAG' => 'enabled'));
    } elseif ($mode === 'cash_till') {
        // STAGE-09: cash at the till ON with every flag it stands on, no commerce plugins.
        $suite = 'wp-cash-till';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'enabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_ONBOARDING_FLAG' => 'enabled', 'EVC_TEST_WC_COMPLETION_FLAG' => 'enabled', 'EVC_TEST_CASH_TILL_FLAG' => 'enabled'));
    } elseif ($mode === 'commerce_cash_till') {
        // STAGE-09: the same over the real commerce site.
        $suite = 'wp-commerce-cash-till';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'enabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_ONBOARDING_FLAG' => 'enabled', 'EVC_TEST_WC_COMPLETION_FLAG' => 'enabled', 'EVC_TEST_CASH_TILL_FLAG' => 'enabled', 'EVC_TEST_CLUB_REDEMPTION_FLAG' => 'enabled'));
    } elseif ($mode === 'cash_till_off') {
        // STAGE-09 fix round (M4): an upgraded site, every prerequisite ON, the cash constant UNDEFINED.
        $suite = 'wp-cash-till-off';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'enabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_ONBOARDING_FLAG' => 'enabled', 'EVC_TEST_WC_COMPLETION_FLAG' => 'enabled'));
    } elseif ($mode === 'commerce_cash_till_off') {
        $suite = 'wp-commerce-cash-till-off';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'enabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_ONBOARDING_FLAG' => 'enabled', 'EVC_TEST_WC_COMPLETION_FLAG' => 'enabled'));
    } elseif ($mode === 'push') {
        // STAGE-08 round 12: customer flag ON + EVC_CLUB_PUSH_ENABLED = true with the TEST-ONLY VAPID keys, no commerce plugins.
        $suite = 'wp-push';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'enabled', 'EVC_TEST_PUSH_FLAG' => 'enabled'));
    } elseif ($mode === 'fluentcrm') {
        // STAGE-06: EVC_CLUB_FLUENTCRM_SYNC_ENABLED = true + the six tag constants + the TEST-ONLY fake FluentCRM API.
        $suite = 'wp-fluentcrm';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => 'disabled', 'EVC_TEST_CUSTOMER_FLAG' => 'disabled', 'EVC_TEST_FLUENTCRM_FLAG' => 'enabled'));
    } else {
        $suite = $mode === 'enabled' ? 'wp-common,wp-enabled' : 'wp-common,wp-disabled';
        $env = array_merge(getenv(), array('EVC_TEST_STAFF_FLAG' => $mode, 'EVC_TEST_CUSTOMER_FLAG' => 'disabled'));
    }
    $proc = proc_open(
        array_merge(array(PHP_BINARY, $root . '/vendor/bin/phpunit', '-c', $root . '/phpunit-wp.xml.dist', '--testsuite', $suite), $junit === null ? array() : array('--log-junit', $junit), $filter === null ? array() : array('--filter', $filter)),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes,
        $root,
        $env
    );
    if (!is_resource($proc)) {
        return 255;
    }
    $evc_last_output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($proc);
}

// Default: the staff and customer modes (unchanged CI step). --mode=commerce runs ONLY the STAGE-02
// commerce mutants, which need the real plugins (EVC_TEST_COMMERCE_PLUGINS) and their own CI job.
$evc_commerce_only = in_array('--mode=commerce', $argv, true);
$mutants = array_values(array_filter($mutants, function ($m) use ($evc_commerce_only) {
    return in_array($m[1], array('commerce', 'commerce_on', 'commerce_redeem', 'commerce_fluentcrm', 'commerce_onboarding', 'commerce_admin_tools', 'commerce_cash_till', 'commerce_cash_till_off'), true) === $evc_commerce_only;
}));
if ($evc_commerce_only && (string) getenv('EVC_TEST_COMMERCE_PLUGINS') === '') {
    fwrite(STDERR, "ABORT: --mode=commerce needs EVC_TEST_COMMERCE_PLUGINS.\n");
    exit(1);
}

$touched = array();
foreach ($mutants as $m) {
    $touched[$root . '/' . $m[2]] = hash_file('sha256', $root . '/' . $m[2]);
}

foreach ($evc_commerce_only ? array('commerce', 'commerce_on', 'commerce_redeem', 'commerce_fluentcrm', 'commerce_onboarding', 'commerce_admin_tools', 'commerce_cash_till', 'commerce_cash_till_off') : array('disabled', 'enabled', 'customer', 'migrations', 'redemption', 'fluentcrm', 'onboarding', 'admin_tools', 'push', 'cash_till', 'cash_till_off') as $mode) {
    echo "Baseline ($mode)...\n";
    if (evc_wp_suite($root, $mode) !== 0) {
        fwrite(STDERR, "ABORT: baseline WordPress suite ($mode) is not green.\n");
        evc_mutation_ci_error("baseline ($mode) not green: " . substr($evc_last_output, -3500));
        fwrite(STDERR, substr($evc_last_output, -6000) . "\n");
        exit(1);
    }
}
echo "Baseline: PASS\n";

$survivors = array();
$invalid = array();
$killed = 0;
foreach ($mutants as $m) {
    list($id, $mode, $file, $search, $replace) = $m;
    $killers = $m[5] ?? array();
    $junit = $killers === array() ? null : tempnam(sys_get_temp_dir(), 'evc-junit-');
    $path = $root . '/' . $file;
    $original = file_get_contents($path);
    // Working copies may use CRLF (Windows); patterns are written with LF.
    $normalized = str_replace("\r\n", "\n", $original);
    $count = substr_count($normalized, $search);
    if ($count !== 1) {
        fwrite(STDERR, sprintf("ABORT: %s pattern found %d times in %s (expected 1).\n", $id, $count, $file));
        evc_mutation_ci_error(sprintf('%s pattern found %d times in %s', $id, $count, $file));
        exit(1);
    }
    try {
        $mutated = str_replace($search, $replace, $normalized);
        evc_mutation_journal_begin($evc_journal, $path, $original, $mutated);
        file_put_contents($path, $mutated);
        if ($junit !== null) {
            file_put_contents($junit, '');
        }
        // STAGE-03D: a mutant with named killers runs exactly those tests (same verdict rule, much faster).
        $exit = evc_wp_suite($root, $mode, $junit, $killers === array() ? null : evc_mutation_killer_filter($killers));
    } finally {
        file_put_contents($path, $original);
        evc_mutation_journal_end($evc_journal, $path);
    }
    $evidence = '';
    if ($exit === 0) {
        $survivors[] = $id;
        $status = 'SURVIVED';
    } elseif ($killers === array()) {
        $killed++;
        $status = 'KILLED';
    } else {
        $verdict = evc_mutation_killer_verdict((string) file_get_contents($junit), $killers);
        $evidence = '; ' . $verdict['detail'];
        if ($verdict['verdict'] === 'assertion') {
            $killed++;
            $status = 'KILLED';
        } else {
            $invalid[] = $id;
            $status = 'INVALID (' . $verdict['verdict'] . ')';
        }
    }
    if ($junit !== null) {
        @unlink($junit);
    }
    printf("%-42s [%s] %s (exit %d%s)\n", $id, $mode, $status, $exit, $evidence);
    if ($status !== 'KILLED') {
        evc_mutation_ci_error($id . ' [' . $mode . '] ' . $status . $evidence);
    }
}

$restored = true;
foreach ($touched as $path => $hash) {
    if (hash_file('sha256', $path) !== $hash) {
        $restored = false;
        fwrite(STDERR, 'NOT RESTORED: ' . $path . "\n");
    }
}
printf("[evidence] wp-auth-mutation%s: total=%d killed=%d survived=%d invalid=%d sources_restored=%s\n", $evc_commerce_only ? ' (commerce)' : '', count($mutants), $killed, count($survivors), count($invalid), $restored ? 'yes' : 'NO');
if ($survivors) {
    fwrite(STDERR, 'Surviving mutants: ' . implode(', ', $survivors) . "\n");
}
if ($invalid) {
    fwrite(STDERR, 'Not killed by their named assertions (broken setup or wrong reason): ' . implode(', ', $invalid) . "\n");
}
exit($survivors || $invalid || !$restored ? 1 : 0);
