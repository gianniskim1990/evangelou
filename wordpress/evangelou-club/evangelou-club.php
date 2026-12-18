<?php
/**
 * Plugin Name: Evangelou Club
 * Description: QR, staff redemption and membership integration for Evangelou Club.
 * Version: 0.1.0
 * Author: TechPi
 * Author URI: https://techpi.eu
 * Requires PHP: 7.4
 * Text Domain: evangelou-club
 */
defined('ABSPATH') || exit;

define('EVC_CLUB_VERSION', '0.1.0');
define('EVC_CLUB_FILE', __FILE__);
define('EVC_CLUB_PATH', plugin_dir_path(__FILE__));
require_once EVC_CLUB_PATH . 'includes/bootstrap.php';
require_once EVC_CLUB_PATH . 'includes/staff/bootstrap.php';
require_once EVC_CLUB_PATH . 'includes/customer/bootstrap.php';
require_once EVC_CLUB_PATH . 'includes/admin/bootstrap.php';
require_once EVC_CLUB_PATH . 'includes/fluentcrm/bootstrap.php';
require_once EVC_CLUB_PATH . 'includes/onboarding/bootstrap.php';
require_once EVC_CLUB_PATH . 'includes/push/bootstrap.php';
require_once EVC_CLUB_PATH . 'includes/cashtill/bootstrap.php';

// Staff authentication foundation (Task 1C-C). Role-scoped session policy,
// admin guard and login throttling are active for users holding the
// evc_club_staff role only. The Club REST routes exist ONLY when wp-config.php
// defines EVC_CLUB_STAFF_ENABLED as boolean true (default: disabled), and even
// then redemption fails closed (503) unless wp-config.php ALSO defines
// EVC_CLUB_REDEMPTION_SOURCE as 'club_db_v1' (STAGE-05A, default OFF) and every
// piece behind it is configured (docs/staff-redemption.md).
// No database connection or migration is ever opened automatically.
register_activation_hook(__FILE__, array('EVC_Staff_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('EVC_Staff_Plugin', 'deactivate'));
add_action('plugins_loaded', array('EVC_Staff_Plugin', 'boot'));

// Customer surface (STAGE-01): the /club-member/ page and GET /me exist ONLY
// when wp-config.php defines EVC_CLUB_CUSTOMER_ENABLED as boolean true
// (default: disabled). Native WordPress login; read-only; the membership
// source stays unavailable until a verified PMPro/WooCommerce reader exists.
register_deactivation_hook(__FILE__, array('EVC_Customer_Plugin', 'deactivate'));
add_action('plugins_loaded', array('EVC_Customer_Plugin', 'boot'));

// STAGE-03D: WooCommerce «Completed» by shop staff = Club payment confirmation, cancellation /
// refund freezes the card, recovery on WP-Cron. ONLY when wp-config.php defines
// EVC_CLUB_WC_COMPLETION_ENABLED as boolean true (default: OFF = nothing hooked or scheduled).
register_deactivation_hook(__FILE__, array('EVC_Wc_Completion_Plugin', 'deactivate'));
add_action('plugins_loaded', array('EVC_Wc_Completion_Plugin', 'boot'));

// STAGE-04A: Club-DB migration status and the confirmed «apply pending migrations» step, for
// administrators (Tools → «Evangelou Club — Βάση δεδομένων») and WP-CLI (`wp evc-club migrations`).
// ONLY when wp-config.php defines EVC_CLUB_MIGRATIONS_ENABLED as boolean true (default: OFF =
// nothing hooked, no menu, no command). Activation never migrates.
add_action('plugins_loaded', array('EVC_Club_Migrations_Plugin', 'boot'));

// STAGE-06: FluentCRM membership tags (Active / Inactive / Pending payment) from the Club's own membership
// state. ONLY when wp-config.php defines EVC_CLUB_FLUENTCRM_SYNC_ENABLED as boolean true (default: OFF =
// nothing hooked, scheduled or called), and even then no write until the tag IDs are configured and verified
// (docs/fluentcrm-tags.md). Never creates contacts, never touches lists, status, consent or other tags.
register_deactivation_hook(__FILE__, array('EVC_Fluentcrm_Plugin', 'deactivate'));
add_action('plugins_loaded', array('EVC_Fluentcrm_Plugin', 'boot'));

// STAGE-07: in-store QR onboarding (public /club/join page, tablet poster, join routes). ONLY when wp-config.php
// defines EVC_CLUB_ONBOARDING_ENABLED as boolean true AND the customer surface is on (default: OFF = nothing hooked).
// It never touches FluentCRM (owner decision D12) and adds nothing about payments (the existing WooCommerce checkout).
register_deactivation_hook(__FILE__, array('EVC_Onboarding_Plugin', 'deactivate'));
add_action('plugins_loaded', array('EVC_Onboarding_Plugin', 'boot'));

// STAGE-08: the Club admin pages for administrators: the ONE shared till account (owner decision D18: create, new
// password, disable / enable, sign out everywhere; audited without secrets) and the read-only «Ετοιμότητα» page. ONLY
// when wp-config.php defines EVC_CLUB_ADMIN_TOOLS_ENABLED as boolean true (default: OFF = no menu, nothing hooked).
add_action('plugins_loaded', array('EVC_Admin_Tools_Plugin', 'boot'));

// STAGE-08 round 12 (owner decision D26 part 2): member web push notifications sent from this server (no third-party
// service). ONLY when wp-config.php defines EVC_CLUB_PUSH_ENABLED as boolean true together with the member page
// (default: OFF = no route, no menu, nothing scheduled); sending also needs valid VAPID keys and migration 005.
register_deactivation_hook(__FILE__, array('EVC_Push_Plugin', 'deactivate'));
add_action('plugins_loaded', array('EVC_Push_Plugin', 'boot'));

// STAGE-09 (owner decisions D35 / D36 / D37): a customer who registered himself pays the 20 EUR Club subscription in CASH
// at the shop and the till tablet confirms it. ONLY when wp-config.php defines EVC_CLUB_CASH_TILL_ENABLED as boolean true
// AND the staff till, the WooCommerce completion and the onboarding are on (default: OFF = no route, no menu, no text,
// nothing hooked). The payment itself is the existing WooCommerce completion machinery (docs/cash-till.md).
add_action('plugins_loaded', array('EVC_Cash_Till_Plugin', 'boot'));
