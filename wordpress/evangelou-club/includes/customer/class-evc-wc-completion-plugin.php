<?php
defined('ABSPATH') || exit;
/**
 * STAGE-03D wiring, behind EVC_CLUB_WC_COMPLETION_ENABLED (default OFF):
 * the ONLY place that constructs EVC_Wc_Completion_Confirmer, its recovery
 * service, and the intent store / recovery inspector / issuance guard they use
 * (the packager enforces it).
 *
 * OFF: boot() returns before anything is hooked, scheduled, constructed or
 * connected. ON, and only with the commerce source (EVC_CLUB_MEMBERSHIP_SOURCE
 * ...) and the Club database (EVC_CLUB_PAYMENT_PROVENANCE = 'club_db_v1' +
 * EVC_CLUB_DB_*) configured: the completion / cancellation / refund hooks, and
 * the recovery step on WP-Cron every 15 minutes. The Club database is opened
 * lazily, only when a Club order event needs it.
 *
 * STAGE-05B: the same wiring builds EVC_Club_Member_Sync (the only place that may),
 * so a recorded confirmation also gives the paying customer exactly one Club member
 * row (`evc_members`), and the recovery run re-tries missing rows. No new constant:
 * it exists exactly when this path exists. A member row grants nothing by itself.
 */
final class EVC_Wc_Completion_Plugin {
    const CRON_HOOK = 'evc_club_wc_completion_recovery';
    const CRON_SCHEDULE = 'evc_club_quarter_hour';
    const CRON_INTERVAL = 900;

    /** @var EVC_Wc_Completion_Recovery|null */
    private static $recovery;
    /** @var EVC_Wc_Completion_Confirmer|null STAGE-09: the booted confirmer (read by the till-cash path only; never constructed elsewhere) */
    private static $confirmer;

    /** STAGE-09: the booted, registered confirmer; null when the path is off, not configured or inert. */
    public static function confirmer(): ?EVC_Wc_Completion_Confirmer {
        return self::$confirmer;
    }

    public static function boot(): void {
        if (!EVC_Wc_Completion_Feature::enabled()) {
            return;
        }
        $confirmer = null;
        try {
            $parts = self::build(EVC_Commerce_Source_Config::from_constants(), EVC_Db_Config::from_constants(), function () {
                return new DateTimeImmutable('now', new DateTimeZone('UTC'));
            });
            if ($parts === null) {
                return; // not configured: nothing hooked (the add-on behaves as shipped)
            }
            $confirmer = $parts['confirmer'];
            $confirmer->register();
            self::$confirmer = $confirmer;
            self::$recovery = $parts['recovery'];
            add_filter('cron_schedules', array(__CLASS__, 'schedules'));
            add_action(self::CRON_HOOK, array(__CLASS__, 'run_recovery'));
            add_action('init', array(__CLASS__, 'schedule'));
        } catch (Throwable $e) {
            // A throw while wiring must never fatal the site: stay inert (the add-on behaves as shipped).
            if ($confirmer !== null) {
                $confirmer->unregister();
            }
            self::$recovery = null;
            self::$confirmer = null;
            remove_filter('cron_schedules', array(__CLASS__, 'schedules'));
            remove_action(self::CRON_HOOK, array(__CLASS__, 'run_recovery'));
            remove_action('init', array(__CLASS__, 'schedule'));
            error_log('Evangelou Club: the WooCommerce completion path stayed inert (' . get_class($e) . ' while wiring).');
        }
    }

    /**
     * The confirmer and its recovery service over the configured stores; null when the commerce
     * source or the Club database is not configured.
     *
     * @param callable(): DateTimeImmutable $now
     * @param callable(): EVC_Provenance_Store|null $open_store default: the configured Club database
     * @param callable(): EVC_Club_Db|null $open_members_db TEST seam (STAGE-05B); default: the confirmer's shared audit connection
     * @param callable(): EVC_Club_Db|null $connect_audit_db TEST seam (STAGE-05B review); how the shared audit connection is opened (default: EVC_Club_Db::connect)
     * @return array{confirmer:EVC_Wc_Completion_Confirmer,recovery:EVC_Wc_Completion_Recovery,markers:EVC_Wc_Completion_Markers,intents:EVC_Wc_Bacs_Intent_Store,guard:EVC_Bacs_Issuance_Guard,members:EVC_Club_Member_Sync}|null
     */
    public static function build(?EVC_Commerce_Source_Config $config, ?EVC_Db_Config $db, callable $now, ?callable $open_store = null, int $lock_wait_seconds = EVC_Wc_Completion_Confirmer::LOCK_WAIT_SECONDS, ?callable $open_members_db = null, ?callable $connect_audit_db = null): ?array {
        if ($config === null || $db === null || !defined('EVC_CLUB_PAYMENT_PROVENANCE') || constant('EVC_CLUB_PAYMENT_PROVENANCE') !== 'club_db_v1') {
            return null;
        }
        try {
            return self::wire($config, $db, $now, $open_store, $lock_wait_seconds, $open_members_db, $connect_audit_db);
        } catch (Throwable $e) {
            error_log('Evangelou Club: the WooCommerce completion path could not be built (' . get_class($e) . ').');
            return null;
        }
    }

    /** @return array<string,mixed> */
    private static function wire(EVC_Commerce_Source_Config $config, EVC_Db_Config $db, callable $now, ?callable $open_store, int $lock_wait_seconds, ?callable $open_members_db, ?callable $connect_audit_db): array {
        $environment = EVC_Bacs_Payment_Confirmation::ENVIRONMENT;
        $intents = new EVC_Wc_Bacs_Intent_Store($config->intent_codec(), $environment);
        $markers = new EVC_Wc_Completion_Markers($config->completion_marker_codec(), $environment);
        $guard = new EVC_Bacs_Issuance_Guard();
        $open_store = $open_store ?? function () use ($db, $environment) {
            return new EVC_Sql_Provenance_Store(EVC_Club_Db::connect($db), function () use ($db) {
                return EVC_Club_Db::connect($db);
            }, $environment);
        };
        $inspector_for = function (EVC_Provenance_Store $store) use ($config, $intents) {
            return new EVC_Bacs_Recovery_Inspector($config, $store, $intents, array('EVC_Wc_Completion_Confirmer', 'may_attest'), EVC_Payment_Evidence::KIND_WC_ORDER);
        };
        $audit_db = null;
        $open_audit_db = function () use ($db, &$audit_db, $connect_audit_db) {
            if ($audit_db === null) {
                $audit_db = $connect_audit_db !== null ? $connect_audit_db() : EVC_Club_Db::connect($db);
            }
            return $audit_db;
        };
        // STAGE-05B: the confirmer's lazily opened, request-scoped audit connection (autocommit; the member step's
        // only transaction is its one-INSERT create(), always committed or rolled back), so a request opens no extra
        // Club DB connection. No reconnect within a request. Side effect: the member step's provenance reads set
        // SESSION innodb_lock_wait_timeout = 5 on it (audit INSERTs take no contended row locks; harmless).
        $members = new EVC_Club_Member_Sync($config, $open_members_db ?? $open_audit_db, $now);
        $confirmer = new EVC_Wc_Completion_Confirmer($config, $open_store, $inspector_for, $intents, $markers, $guard, $GLOBALS['wpdb'], $now, new EVC_Db_Audit_Log(), $open_audit_db, $lock_wait_seconds, $members);
        return array(
            'confirmer' => $confirmer,
            'recovery' => new EVC_Wc_Completion_Recovery($confirmer, $markers),
            'markers' => $markers,
            'intents' => $intents,
            'guard' => $guard,
            'members' => $members,
        );
    }

    /** @param array<string,array<string,mixed>> $schedules */
    public static function schedules($schedules): array {
        $schedules = is_array($schedules) ? $schedules : array();
        $schedules[self::CRON_SCHEDULE] = array('interval' => self::CRON_INTERVAL, 'display' => 'Evangelou Club: every 15 minutes');
        return $schedules;
    }

    public static function schedule(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK);
        }
    }

    public static function run_recovery(): void {
        try {
            if (self::$recovery !== null) {
                self::$recovery->run();
            }
        } catch (Throwable $e) {
            // Retried on the next run; nothing is ever guessed.
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }
}
