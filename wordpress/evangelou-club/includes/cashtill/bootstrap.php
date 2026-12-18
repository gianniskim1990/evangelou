<?php
defined('ABSPATH') || exit;
// STAGE-09: cash at the till. Loading registers nothing. Only EVC_Cash_Till_Plugin constructs these classes, and only
// behind EVC_CLUB_CASH_TILL_ENABLED (exact boolean true; default OFF) and the paths it stands on.
$evc_cash_till = __DIR__ . '/';
require_once $evc_cash_till . 'class-evc-cash-till-feature.php';
require_once $evc_cash_till . 'class-evc-cash-till-audit.php';
require_once $evc_cash_till . 'class-evc-cash-till-search.php';
require_once $evc_cash_till . 'class-evc-cash-till-service.php';
require_once $evc_cash_till . 'class-evc-rest-cash-till-controller.php';
require_once $evc_cash_till . 'class-evc-cash-till-thankyou.php';
require_once $evc_cash_till . 'class-evc-cash-till-admin-page.php';
require_once $evc_cash_till . 'class-evc-cash-till-plugin.php';
unset($evc_cash_till);
