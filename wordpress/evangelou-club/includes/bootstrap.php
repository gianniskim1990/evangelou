<?php
defined('ABSPATH') || (defined('EVC_STANDALONE_TEST') && EVC_STANDALONE_TEST) || exit;

// Loads the Club engine classes in dependency order. Loading registers no
// hooks, opens no connection and writes nothing.
$evc_includes = __DIR__ . '/';
require_once $evc_includes . 'class-evc-clock.php';
// UI-04B strict canonical UTC timestamps (DATETIME(6) text).
require_once $evc_includes . 'class-evc-utc-timestamp.php';
require_once $evc_includes . 'interface-evc-clock-source.php';
require_once $evc_includes . 'class-evc-system-clock.php';
require_once $evc_includes . 'class-evc-qr-token.php';
require_once $evc_includes . 'class-evc-member-id.php';
require_once $evc_includes . 'class-evc-db-exception.php';
require_once $evc_includes . 'class-evc-db-config.php';
require_once $evc_includes . 'class-evc-club-db.php';
require_once $evc_includes . 'class-evc-migrator.php';
require_once $evc_includes . 'class-evc-payment-evidence.php';
require_once $evc_includes . 'class-evc-entitlement.php';
require_once $evc_includes . 'interface-evc-membership-adapter.php';
// Task 1D-B: pure membership-time rules + PMPro fact contract and mapper.
// Definitions only; nothing here is wired to the production backend.
require_once $evc_includes . 'class-evc-membership-calendar.php';
require_once $evc_includes . 'class-evc-evidence-ref.php';
require_once $evc_includes . 'class-evc-membership-source-exception.php';
require_once $evc_includes . 'class-evc-pmpro-membership-row.php';
require_once $evc_includes . 'class-evc-pmpro-payment-fact.php';
require_once $evc_includes . 'class-evc-pmpro-snapshot.php';
require_once $evc_includes . 'interface-evc-pmpro-reader.php';
require_once $evc_includes . 'class-evc-pmpro-mapper-config.php';
require_once $evc_includes . 'class-evc-pmpro-entitlement-mapper.php';
// STAGE-03B.3b: exact PMPro local dates for a planned instant (pure).
require_once $evc_includes . 'class-evc-pmpro-local-time.php';
require_once $evc_includes . 'class-evc-pmpro-membership-adapter.php';
// Task 1D-E: pure payment-provenance recorder core. Definitions only; no
// store, hook or gateway is wired anywhere.
require_once $evc_includes . 'class-evc-movement-alias.php';
// STAGE-03B.1: shared payment facts + advisory pre-issuance period planning.
require_once $evc_includes . 'interface-evc-payment-candidate.php';
require_once $evc_includes . 'class-evc-verified-movement.php';
require_once $evc_includes . 'class-evc-prospective-payment.php';
require_once $evc_includes . 'class-evc-funded-period.php';
require_once $evc_includes . 'class-evc-movement-correction.php';
require_once $evc_includes . 'class-evc-movement-reconciliation.php';
require_once $evc_includes . 'class-evc-provenance-write.php';
require_once $evc_includes . 'interface-evc-provenance-store.php';
require_once $evc_includes . 'class-evc-record-outcome.php';
require_once $evc_includes . 'class-evc-period-plan.php';
// STAGE-03B.2: durable signed BACS intent + pure recovery decision (definitions only).
require_once $evc_includes . 'class-evc-paid-run.php';
require_once $evc_includes . 'class-evc-bacs-intent.php';
require_once $evc_includes . 'class-evc-bacs-recovery-policy.php';
// STAGE-03D: signed WooCommerce completion marker (definitions only; written only behind EVC_CLUB_WC_COMPLETION_ENABLED).
require_once $evc_includes . 'class-evc-wc-completion-marker.php';
require_once $evc_includes . 'class-evc-wc-completion-context.php';
require_once $evc_includes . 'class-evc-provenance-recorder.php';
// Task 1D-G: SQL store definition only; nothing constructs it outside tests.
require_once $evc_includes . 'class-evc-sql-provenance-store.php';
// Task 1D-I: canonical payment identity core. Definitions only: no verifier
// implementation, key material or payment flow exists in the plugin.
require_once $evc_includes . 'class-evc-payment-source-ref.php';
require_once $evc_includes . 'class-evc-payment-key-ring.php';
require_once $evc_includes . 'class-evc-payment-identity.php';
require_once $evc_includes . 'class-evc-payment-evidence-gate.php';
require_once $evc_includes . 'class-evc-payment-identity-resolver.php';
require_once $evc_includes . 'class-evc-coffee-catalog.php';
require_once $evc_includes . 'class-evc-request-fingerprint.php';
require_once $evc_includes . 'class-evc-redemption-request.php';
require_once $evc_includes . 'class-evc-redemption-result.php';
require_once $evc_includes . 'interface-evc-audit-log.php';
require_once $evc_includes . 'class-evc-db-audit-log.php';
require_once $evc_includes . 'class-evc-redemption-store.php';
require_once $evc_includes . 'class-evc-redemption-service.php';
// UI-03C preparation contract core: definitions only, NOT wired to REST or the
// engine. Structured options only (no free text); the only catalogue is a
// test-only illustrative fixture, which the precheck refuses outside tests.
require_once $evc_includes . 'class-evc-prep-catalogue.php';
require_once $evc_includes . 'class-evc-prep-contract.php';
require_once $evc_includes . 'class-evc-prep-redeem-precheck.php';
// UI-03D.A atomic redemption + preparation transaction model. Round 9 wires it (D24) through
// EVC_Club_Prepared_Redemption_Backend only.
require_once $evc_includes . 'class-evc-prep-snapshot.php';
require_once $evc_includes . 'class-evc-prepared-redemption.php';
// Round 9 (owner decision D24): the approved preparation catalogue (server authority), the SQL store of
// migration 004 and the read-only coffee history. Constructed only by the staff / customer backends
// (packager rule set preparedProblemsFor).
require_once $evc_includes . 'class-evc-club-prep-catalogue.php';
require_once $evc_includes . 'class-evc-sql-prep-redemption-store.php';
require_once $evc_includes . 'class-evc-coffee-history.php';
// UI-03D.C safe fulfillment contract: handoff confirmations are a separate
// statement about a redemption, never a coffee. Definitions only, NOT wired.
require_once $evc_includes . 'class-evc-handoff.php';
// UI-03E usual-coffee recommendation core: derived from verified history only,
// read-only, never an order. Definitions only, NOT wired.
require_once $evc_includes . 'class-evc-usual-coffee.php';
// UI-04C QR tokens, secure member lookup and signed lookup-context proof:
// definitions only, NOT wired (no keys, store, rate limiter, route or UI).
require_once $evc_includes . 'class-evc-member-lookup.php';
// UI-04F member identity + trusted synchronisation core: signals are hints,
// identity never follows payment state. Definitions only, NOT wired.
require_once $evc_includes . 'class-evc-member-sync.php';
// STAGE-05B: the SQL member identity store (evc_members, migration 001). Constructed only by
// EVC_Club_Member_Sync, behind EVC_CLUB_WC_COMPLETION_ENABLED.
require_once $evc_includes . 'class-evc-sql-member-identity-store.php';
// STAGE-05C: the SQL QR token store (evc_qr_tokens, migration 001), constructed only in
// EVC_Club_Qr_Services::store().
require_once $evc_includes . 'class-evc-sql-qr-token-store.php';
// STAGE-05C: failed-scan counters (migration 003) and the single construction site of the QR pieces.
require_once $evc_includes . 'class-evc-sql-lookup-rate-limiter.php';
require_once $evc_includes . 'class-evc-club-qr-services.php';
// UI-04G pure v2 JSON response contracts + HTTP status recommendations.
// Definitions only: no route, no WP_REST_Response, no hook.
require_once $evc_includes . 'class-evc-response-contract.php';
// UI-04H v2 route table + route-aware envelope policy (pure, never registered).
require_once $evc_includes . 'class-evc-rest-v2-boundary.php';
// UI-04I versioned staff-role upgrade: PURE planner/dry-run validator (never applied, never hooked).
require_once $evc_includes . 'class-evc-staff-role-upgrade.php';
// STAGE-01 customer view of an entitlement (pure, contract customer-me-v1).
require_once $evc_includes . 'class-evc-customer-membership.php';
// STAGE-06 FluentCRM membership tags, pure core (definitions only; wired solely behind EVC_CLUB_FLUENTCRM_SYNC_ENABLED).
require_once $evc_includes . 'class-evc-fluentcrm-tags.php';
// STAGE-07 in-store onboarding, pure rules (definitions only; used behind EVC_CLUB_ONBOARDING_ENABLED).
require_once $evc_includes . 'class-evc-onboarding-rules.php';
// STAGE-09 (owner decisions D35 / D36 / D37): cash at the till, pure rules and the Greek words (definitions only; used
// behind EVC_CLUB_CASH_TILL_ENABLED and, for the copy, by the order-received text of the onboarding).
require_once $evc_includes . 'class-evc-cash-till-rules.php';
require_once $evc_includes . 'class-evc-cash-till-copy.php';
// STAGE-08 round 10: pure reader of SHOW GRANTS lines (the readiness row of migration 004; runs nothing itself).
require_once $evc_includes . 'class-evc-db-grants.php';
// STAGE-08 round 12 (D26 part 2): web push, pure pieces (RFC 8291 encryption, RFC 8292 VAPID, endpoint allowlist,
// notification text) and the SQL store of migration 005 (constructed only by EVC_Push_Backend).
require_once $evc_includes . 'class-evc-push-crypto.php';
require_once $evc_includes . 'class-evc-push-vapid.php';
require_once $evc_includes . 'class-evc-push-endpoint.php';
require_once $evc_includes . 'class-evc-push-message.php';
require_once $evc_includes . 'class-evc-sql-push-subscription-store.php';
unset($evc_includes);
