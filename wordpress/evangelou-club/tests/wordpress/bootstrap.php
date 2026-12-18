<?php
/**
 * Bootstrap for the REAL WordPress integration suite (wp-phpunit + a
 * disposable MySQL/MariaDB database). The staff feature flag is fixed per
 * PHPUnit process by EVC_TEST_STAFF_FLAG=enabled|disabled, exactly like
 * wp-config.php would fix it on a server; production code has no override.
 */
$evc_root = dirname(__DIR__, 2);
require $evc_root . '/vendor/autoload.php';

$evc_mode = getenv('EVC_TEST_STAFF_FLAG');
if ($evc_mode === 'enabled') {
    define('EVC_CLUB_STAFF_ENABLED', true);
} elseif ($evc_mode !== 'disabled') {
    fwrite(STDERR, "Set EVC_TEST_STAFF_FLAG=enabled or EVC_TEST_STAFF_FLAG=disabled.\n");
    exit(1);
}

// STAGE-01 customer flag, independent of the staff flag: EVC_TEST_CUSTOMER_FLAG=enabled|disabled (unset = disabled).
$evc_customer_mode = getenv('EVC_TEST_CUSTOMER_FLAG');
if ($evc_customer_mode === 'enabled') {
    define('EVC_CLUB_CUSTOMER_ENABLED', true);
} elseif ($evc_customer_mode !== false && $evc_customer_mode !== '' && $evc_customer_mode !== 'disabled') {
    fwrite(STDERR, "EVC_TEST_CUSTOMER_FLAG must be enabled or disabled.\n");
    exit(1);
}

// STAGE-03D: the WooCommerce-completion constant, fixed per PHPUnit process like the others:
// EVC_TEST_WC_COMPLETION_FLAG=enabled defines it as boolean true (the wp-commerce-on suite); unset/disabled leaves it undefined.
$evc_wc_mode = getenv('EVC_TEST_WC_COMPLETION_FLAG');
if ($evc_wc_mode === 'enabled') {
    define('EVC_CLUB_WC_COMPLETION_ENABLED', true);
} elseif ($evc_wc_mode !== false && $evc_wc_mode !== '' && $evc_wc_mode !== 'disabled') {
    fwrite(STDERR, "EVC_TEST_WC_COMPLETION_FLAG must be enabled or disabled.\n");
    exit(1);
}

// STAGE-04A: the Club-DB migrations constant, fixed per PHPUnit process: EVC_TEST_CLUB_MIGRATIONS_FLAG=enabled
// defines it as boolean true (the wp-migrations suite); unset/disabled leaves it undefined (every other suite).
$evc_migrations_mode = getenv('EVC_TEST_CLUB_MIGRATIONS_FLAG');
if ($evc_migrations_mode === 'enabled') {
    define('EVC_CLUB_MIGRATIONS_ENABLED', true);
} elseif ($evc_migrations_mode !== false && $evc_migrations_mode !== '' && $evc_migrations_mode !== 'disabled') {
    fwrite(STDERR, "EVC_TEST_CLUB_MIGRATIONS_FLAG must be enabled or disabled.\n");
    exit(1);
}

// STAGE-05A: the staff redemption source constant, fixed per PHPUnit process: EVC_TEST_CLUB_REDEMPTION_FLAG=enabled
// defines EVC_CLUB_REDEMPTION_SOURCE as 'club_db_v1' (the wp-redemption and wp-commerce-redeem suites); unset/disabled
// leaves it undefined (every other suite).
$evc_redemption_mode = getenv('EVC_TEST_CLUB_REDEMPTION_FLAG');
if ($evc_redemption_mode === 'enabled') {
    define('EVC_CLUB_REDEMPTION_SOURCE', 'club_db_v1');
} elseif ($evc_redemption_mode !== false && $evc_redemption_mode !== '' && $evc_redemption_mode !== 'disabled') {
    fwrite(STDERR, "EVC_TEST_CLUB_REDEMPTION_FLAG must be enabled or disabled.\n");
    exit(1);
}

// STAGE-06: the FluentCRM tag-sync constant, fixed per PHPUnit process: EVC_TEST_FLUENTCRM_FLAG=enabled defines it as
// boolean true with the six tag constants (the staging IDs 2/3/4 — test values only) and loads the TEST-ONLY fake
// FluentCRM API (the wp-fluentcrm suite); unset/disabled leaves all of it undefined (every other suite).
$evc_fluentcrm_mode = getenv('EVC_TEST_FLUENTCRM_FLAG');
if ($evc_fluentcrm_mode === 'enabled') {
    define('EVC_CLUB_FLUENTCRM_SYNC_ENABLED', true);
    define('EVC_CLUB_FLUENTCRM_TAG_ACTIVE_ID', 2);
    define('EVC_CLUB_FLUENTCRM_TAG_ACTIVE_NAME', 'Active');
    define('EVC_CLUB_FLUENTCRM_TAG_INACTIVE_ID', 3);
    define('EVC_CLUB_FLUENTCRM_TAG_INACTIVE_NAME', 'Inactive');
    define('EVC_CLUB_FLUENTCRM_TAG_PENDING_ID', 4);
    define('EVC_CLUB_FLUENTCRM_TAG_PENDING_NAME', 'Pending payment');
    require_once __DIR__ . '/support/fake-fluentcrm.php';
} elseif ($evc_fluentcrm_mode !== false && $evc_fluentcrm_mode !== '' && $evc_fluentcrm_mode !== 'disabled') {
    fwrite(STDERR, "EVC_TEST_FLUENTCRM_FLAG must be enabled or disabled.\n");
    exit(1);
}

// STAGE-07: the onboarding constant, fixed per PHPUnit process: EVC_TEST_ONBOARDING_FLAG=enabled defines
// EVC_CLUB_ONBOARDING_ENABLED as boolean true (the wp-onboarding and wp-commerce-onboarding suites, which also set the
// customer flag); unset/disabled leaves it undefined (every other suite).
$evc_onboarding_mode = getenv('EVC_TEST_ONBOARDING_FLAG');
if ($evc_onboarding_mode === 'enabled') {
    define('EVC_CLUB_ONBOARDING_ENABLED', true);
} elseif ($evc_onboarding_mode !== false && $evc_onboarding_mode !== '' && $evc_onboarding_mode !== 'disabled') {
    fwrite(STDERR, "EVC_TEST_ONBOARDING_FLAG must be enabled or disabled.\n");
    exit(1);
}

// STAGE-09: the cash-at-the-till constant, fixed per PHPUnit process: EVC_TEST_CASH_TILL_FLAG=enabled defines
// EVC_CLUB_CASH_TILL_ENABLED as boolean true (the wp-cash-till and wp-commerce-cash-till suites, which also set the staff,
// customer, onboarding and WooCommerce-completion flags); unset/disabled leaves it undefined (every other suite).
$evc_cash_till_mode = getenv('EVC_TEST_CASH_TILL_FLAG');
if ($evc_cash_till_mode === 'enabled') {
    define('EVC_CLUB_CASH_TILL_ENABLED', true);
} elseif ($evc_cash_till_mode !== false && $evc_cash_till_mode !== '' && $evc_cash_till_mode !== 'disabled') {
    fwrite(STDERR, "EVC_TEST_CASH_TILL_FLAG must be enabled or disabled.\n");
    exit(1);
}

// STAGE-08: the Club admin-pages constant, fixed per PHPUnit process: EVC_TEST_ADMIN_TOOLS_FLAG=enabled defines
// EVC_CLUB_ADMIN_TOOLS_ENABLED as boolean true (the wp-admin-tools and wp-commerce-admin-tools suites); unset/disabled
// leaves it undefined (every other suite).
$evc_admin_tools_mode = getenv('EVC_TEST_ADMIN_TOOLS_FLAG');
if ($evc_admin_tools_mode === 'enabled') {
    define('EVC_CLUB_ADMIN_TOOLS_ENABLED', true);
} elseif ($evc_admin_tools_mode !== false && $evc_admin_tools_mode !== '' && $evc_admin_tools_mode !== 'disabled') {
    fwrite(STDERR, "EVC_TEST_ADMIN_TOOLS_FLAG must be enabled or disabled.\n");
    exit(1);
}

// STAGE-08 round 12 (D26 part 2): the push constants, fixed per PHPUnit process: EVC_TEST_PUSH_FLAG=enabled defines
// EVC_CLUB_PUSH_ENABLED as boolean true with TEST-ONLY VAPID keys (the published key pair of the RFC 8291 example, never a
// real site's) and a test subject (the wp-push suite, which also sets the customer flag); EVC_TEST_PUSH_FLAG=auto also
// defines the two automatic-notification constants. Unset/disabled leaves all of it undefined (every other suite).
$evc_push_mode = getenv('EVC_TEST_PUSH_FLAG');
if ($evc_push_mode === 'enabled' || $evc_push_mode === 'auto') {
    define('EVC_CLUB_PUSH_ENABLED', true);
    define('EVC_CLUB_PUSH_VAPID_PUBLIC', 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
    define('EVC_CLUB_PUSH_VAPID_PRIVATE', 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw');
    define('EVC_CLUB_PUSH_SUBJECT', 'mailto:club@evangelou-tests.gr');
    if ($evc_push_mode === 'auto') {
        define('EVC_CLUB_PUSH_AUTO_ACTIVATED', true);
        define('EVC_CLUB_PUSH_AUTO_EXPIRY', true);
    }
} elseif ($evc_push_mode !== false && $evc_push_mode !== '' && $evc_push_mode !== 'disabled') {
    fwrite(STDERR, "EVC_TEST_PUSH_FLAG must be enabled, auto or disabled.\n");
    exit(1);
}

// STAGE-03D review: TEST-ONLY hook so the suites may construct the WooCommerce-completion classes with the
// feature constant OFF (EVC_Wc_Completion_Feature::assert_constructible; the packager refuses it in shipped files).
define('EVC_TEST_WC_COMPLETION_CONSTRUCTION', true);

define('WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php');
define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', $evc_root . '/vendor/yoast/phpunit-polyfills');

$evc_tests_dir = getenv('WP_PHPUNIT__DIR') ?: $evc_root . '/vendor/wp-phpunit/wp-phpunit';
require_once $evc_tests_dir . '/includes/functions.php';

// STAGE-02: REAL WooCommerce + Paid Memberships Pro + PMPro WooCommerce Add On, loaded only
// when EVC_TEST_COMMERCE_PLUGINS points at a directory with the three pinned, checksum-verified
// sources (tests/bin/fetch-commerce-plugins.sh). Disposable test site only.
$evc_commerce_dir = getenv('EVC_TEST_COMMERCE_PLUGINS');
if (is_string($evc_commerce_dir) && $evc_commerce_dir !== '') {
    require_once __DIR__ . '/support/commerce-site.php';
    evc_test_commerce_site($evc_commerce_dir);
}

tests_add_filter('muplugins_loaded', function () use ($evc_root) {
    require $evc_root . '/evangelou-club.php';
});
// CLI tests must never try to emit real cookies.
tests_add_filter('send_auth_cookies', '__return_false');

require $evc_tests_dir . '/includes/bootstrap.php';

// Engine test support (real Club DB harness + TEST-ONLY mock adapter).
require_once $evc_root . '/tests/support/class-evc-fixed-clock.php';
require_once $evc_root . '/tests/support/class-evc-mock-membership-adapter.php';
// STAGE-01: test-only PMPro reader + fixtures (real mapper behind GET /me in tests).
require_once $evc_root . '/tests/support/class-evc-fake-pmpro-reader.php';
require_once $evc_root . '/tests/support/class-evc-test-database.php';
// STAGE-03B.3a TEST-ONLY fault/race injection around a real provenance store.
require_once $evc_root . '/tests/support/class-evc-hooked-provenance-store.php';
// UI-04H TEST-ONLY v2 harness (fakes + designated routes; installed per test, never shipped).
require_once $evc_root . '/tests/support/class-evc-in-memory-prepared-redemption-store.php';
require_once $evc_root . '/tests/support/class-evc-fake-member-lookup.php';
require_once __DIR__ . '/support/class-evc-test-v2-harness.php';
// UI-04I TEST-ONLY role-upgrade snapshot reader + simulated applier (never shipped).
require_once __DIR__ . '/support/class-evc-test-role-upgrade.php';
require_once __DIR__ . '/class-evc-wp-test-case.php';
