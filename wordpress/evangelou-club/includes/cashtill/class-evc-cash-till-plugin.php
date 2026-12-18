<?php
defined('ABSPATH') || exit;
/**
 * STAGE-09 wiring, behind EVC_CLUB_CASH_TILL_ENABLED (default OFF): the ONLY place that constructs
 * EVC_Cash_Till_Search, EVC_Cash_Till_Audit, EVC_Cash_Till_Service, EVC_Rest_Cash_Till_Controller,
 * EVC_Cash_Till_Thankyou and EVC_Cash_Till_Admin_Page (the packager enforces it).
 *
 * OFF: boot() returns before anything is hooked, registered or constructed. ON: the three till routes, the
 * order-received text of a Club bank-transfer order, the read-only owner list, and the `cash_till` feature in the
 * till session status (only while the completion path is built). No payment code lives here: the activation is
 * EVC_Wc_Completion_Confirmer::confirm_till_cash(), the one trusted machinery.
 */
final class EVC_Cash_Till_Plugin {
    /** @var array{service:EVC_Cash_Till_Service,controller:EVC_Rest_Cash_Till_Controller,thankyou:EVC_Cash_Till_Thankyou,page:EVC_Cash_Till_Admin_Page,audit:EVC_Cash_Till_Audit}|null */
    private static $parts;

    /** @param array{confirmer?:callable,now?:callable}|mixed $seams TEST seams (WordPress passes '' from plugins_loaded) */
    public static function boot($seams = null): void {
        if (!EVC_Cash_Till_Feature::enabled()) {
            return;
        }
        $seams = is_array($seams) ? $seams : array();
        try {
            self::$parts = self::build($seams['confirmer'] ?? null, $seams['now'] ?? null);
        } catch (Throwable $e) {
            self::$parts = null;
            error_log('Evangelou Club: the cash at the till stayed inert (' . get_class($e) . ' while wiring).');
            return;
        }
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        self::$parts['thankyou']->register();
        add_action('admin_menu', array(self::$parts['page'], 'add_menu'), 30);
    }

    /**
     * @param callable(): ?EVC_Wc_Completion_Confirmer|null $confirmer default: the booted completion path's confirmer
     * @param callable(): int|null $now
     * @return array{service:EVC_Cash_Till_Service,controller:EVC_Rest_Cash_Till_Controller,thankyou:EVC_Cash_Till_Thankyou,page:EVC_Cash_Till_Admin_Page,audit:EVC_Cash_Till_Audit}
     */
    public static function build(?callable $confirmer = null, ?callable $now = null): array {
        return self::wire($confirmer ?? array('EVC_Wc_Completion_Plugin', 'confirmer'), $now ?? 'time');
    }

    private static function wire(callable $confirmer, callable $now): array {
        $config = EVC_Commerce_Source_Config::from_constants();
        if ($config === null) {
            throw new LogicException('The Club commerce source is not configured.');
        }
        $audit = new EVC_Cash_Till_Audit($GLOBALS['wpdb']);
        $service = new EVC_Cash_Till_Service($confirmer, new EVC_Cash_Till_Search(), $audit, $now, EVC_Cash_Till_Rules::derive_secret(wp_salt('auth')), $GLOBALS['wpdb']);
        return array(
            'service' => $service,
            'controller' => new EVC_Rest_Cash_Till_Controller($service),
            'thankyou' => new EVC_Cash_Till_Thankyou($config),
            'page' => new EVC_Cash_Till_Admin_Page($config, $audit),
            'audit' => $audit,
        );
    }

    /** The wired parts (null while off or after a wiring failure). */
    public static function parts(): ?array {
        return self::$parts;
    }

    /** True when the till can really take cash now (the session status reports it; the join page offers it). */
    public static function ready(): bool {
        return self::$parts !== null && self::$parts['service']->ready();
    }

    public static function register_routes(): void {
        if (self::$parts !== null) {
            self::$parts['controller']->register_routes();
        }
    }
}
