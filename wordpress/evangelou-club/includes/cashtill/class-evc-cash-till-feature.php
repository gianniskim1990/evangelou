<?php
defined('ABSPATH') || exit;
/**
 * STAGE-09 opt-in constant (owner decisions D35 / D36 / D37): a customer who registered himself pays the 20 EUR
 * Club subscription in CASH at the shop, and the till tablet confirms it.
 *
 * Enabled ONLY when wp-config.php contains
 *     define('EVC_CLUB_CASH_TILL_ENABLED', true);
 * with the boolean literal true, AND every path it stands on is on: the staff till (EVC_CLUB_STAFF_ENABLED), the
 * WooCommerce completion (EVC_CLUB_WC_COMPLETION_ENABLED: the machinery that confirms the payment) and the
 * onboarding (EVC_CLUB_ONBOARDING_ENABLED + the customer surface: the customer registers first). Default: OFF -
 * then no route, no menu, no hook, no text and no constructed object exists for it, and the site behaves exactly as
 * before. Independent of the admin-tools flag (only the read-only owner list needs it).
 */
final class EVC_Cash_Till_Feature {
    const CONSTANT = 'EVC_CLUB_CASH_TILL_ENABLED';

    public static function enabled(): bool {
        return defined(self::CONSTANT) && self::is_enabled_value(constant(self::CONSTANT))
            && EVC_Staff_Feature::enabled() && EVC_Wc_Completion_Feature::enabled() && EVC_Onboarding_Feature::enabled();
    }

    /** Pure parser: only the boolean true enables it. */
    public static function is_enabled_value($value): bool {
        return $value === true;
    }

    /**
     * Each thing it needs, by readiness key (the readiness page prints these).
     *
     * @return array<string,bool>
     */
    public static function prerequisites(): array {
        return array(
            'cash_till_staff' => EVC_Staff_Feature::enabled(),
            'cash_till_completion' => EVC_Wc_Completion_Feature::enabled(),
            'cash_till_onboarding' => EVC_Onboarding_Feature::enabled(),
        );
    }

    /** The classes of this path refuse to be constructed while it is off (second layer behind the packager). */
    public static function assert_constructible(string $class): void {
        if (!self::enabled()) {
            throw new LogicException($class . ' exists only behind ' . self::CONSTANT . '.');
        }
    }
}
