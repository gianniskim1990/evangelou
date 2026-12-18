<?php
defined('ABSPATH') || exit;
/**
 * STAGE-09 safeguard (c): «Μετρητά στο ταμείο» under the Club menu, READ ONLY. It lists the WooCommerce orders the
 * till created (created_via + the keyed marker verified) and the newest audit lines. It never changes anything: no
 * form, no button, no write. A mistaken entry is reversed only by an administrator, in WordPress, on the order
 * (cancel or full refund: the existing path freezes the card). Shown only to administrators who may manage the Club.
 * Needs the admin-tools flag (the Club menu belongs to it); without it the audit option still records everything.
 */
final class EVC_Cash_Till_Admin_Page {
    const SLUG = 'evc-club-cash-till';
    /** The Club's top-level menu (made by the admin tools) and the capability its pages need. */
    const PARENT = 'evc-club';
    const CAPABILITY = 'manage_options';
    const NOT_ALLOWED = 'Δεν έχετε δικαίωμα για αυτή τη σελίδα.';
    const LIMIT = 100;

    /** @var EVC_Commerce_Source_Config */
    private $config;
    /** @var EVC_Cash_Till_Audit */
    private $audit;

    public function __construct(EVC_Commerce_Source_Config $config, EVC_Cash_Till_Audit $audit) {
        EVC_Cash_Till_Feature::assert_constructible(__CLASS__);
        $this->config = $config;
        $this->audit = $audit;
    }

    public function add_menu(): void {
        add_submenu_page(self::PARENT, EVC_Cash_Till_Copy::ADMIN_TITLE, EVC_Cash_Till_Copy::ADMIN_MENU, self::CAPABILITY, self::SLUG, array($this, 'render'));
    }

    public function render(): void {
        if (!self::may_view(wp_get_current_user())) {
            wp_die(esc_html(self::NOT_ALLOWED), '', array('response' => 403));
        }
        $rows = $this->rows();
        echo '<div class="wrap"><h1>' . esc_html(EVC_Cash_Till_Copy::ADMIN_TITLE) . '</h1>';
        echo '<p>' . esc_html(EVC_Cash_Till_Copy::ADMIN_LEDE) . '</p>';
        echo '<p><strong>' . esc_html(EVC_Cash_Till_Copy::ADMIN_REVERSAL) . '</strong></p>';
        if ($rows === null) {
            echo '<p>' . esc_html(EVC_Cash_Till_Copy::ADMIN_UNREADABLE) . '</p>';
        } elseif ($rows === array()) {
            echo '<p>' . esc_html(EVC_Cash_Till_Copy::ADMIN_EMPTY) . '</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr>';
            foreach (array(EVC_Cash_Till_Copy::ADMIN_COL_DATE, EVC_Cash_Till_Copy::ADMIN_COL_CUSTOMER, EVC_Cash_Till_Copy::ADMIN_COL_ORDER, EVC_Cash_Till_Copy::ADMIN_COL_AMOUNT, EVC_Cash_Till_Copy::ADMIN_COL_STATUS) as $h) {
                echo '<th>' . esc_html($h) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($rows as $r) {
                echo '<tr><td>' . esc_html($r['date']) . '</td><td>' . esc_html($r['customer']) . '</td><td><a href="' . esc_url($r['url']) . '">#' . (int) $r['id'] . '</a></td><td>' . esc_html($r['amount']) . '</td><td>' . esc_html($r['status']) . ($r['check'] !== '' ? '<br><strong>' . esc_html($r['check']) . '</strong>' : '') . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<h2>' . esc_html(EVC_Cash_Till_Copy::ADMIN_AUDIT_TITLE) . '</h2>';
        $lines = $this->audit->recent(50);
        if ($lines === array()) {
            echo '<p>' . esc_html(EVC_Cash_Till_Copy::ADMIN_AUDIT_EMPTY) . '</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>' . esc_html(EVC_Cash_Till_Copy::ADMIN_COL_DATE) . '</th><th>' . esc_html(EVC_Cash_Till_Copy::ADMIN_AUDIT_COL_SESSION) . '</th><th>' . esc_html(EVC_Cash_Till_Copy::ADMIN_COL_CUSTOMER) . '</th><th>' . esc_html(EVC_Cash_Till_Copy::ADMIN_COL_ORDER) . '</th><th>' . esc_html(EVC_Cash_Till_Copy::ADMIN_AUDIT_COL_OUTCOME) . '</th></tr></thead><tbody>';
            foreach ($lines as $l) {
                echo '<tr><td>' . esc_html(self::date($l['t'])) . '</td><td>' . esc_html($l['s']) . '</td><td>' . (int) $l['c'] . '</td><td>' . ($l['o'] > 0 ? '#' . (int) $l['o'] : '-') . '</td><td>' . esc_html(self::outcome_label($l['r'])) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }

    /** Administrators who may manage the Club, never the till account (same rule as the other Club pages). */
    public static function may_view($user): bool {
        return $user instanceof WP_User && $user->exists() && user_can($user, self::CAPABILITY) && user_can($user, EVC_Staff_Role::CAP_MANAGE)
            && !in_array(EVC_Staff_Role::ROLE, (array) $user->roles, true) && !is_multisite();
    }

    /** The audit keeps the machine word; the page shows it in Greek (an unknown word is shown as «Άγνωστο»). */
    public static function outcome_label(string $outcome): string {
        $map = array(
            'activated' => EVC_Cash_Till_Copy::OUTCOME_ACTIVATED,
            'already_active' => EVC_Cash_Till_Copy::OUTCOME_ALREADY_ACTIVE,
            'open_order' => EVC_Cash_Till_Copy::OUTCOME_OPEN_ORDER,
            'not_eligible' => EVC_Cash_Till_Copy::OUTCOME_NOT_ELIGIBLE,
            'pending' => EVC_Cash_Till_Copy::OUTCOME_PENDING,
            'manager_required' => EVC_Cash_Till_Copy::OUTCOME_MANAGER_REQUIRED,
            'failed' => EVC_Cash_Till_Copy::OUTCOME_FAILED,
        );
        return $map[$outcome] ?? 'Άγνωστο';
    }

    private static function date(int $ts): string {
        return wp_date('d/m/Y H:i', $ts);
    }

    /** A manager follow-up (paid but not started), or an order left pending / on hold / failed by an interrupted run. */
    private static function check_text(WC_Order $o): string {
        $follow = (string) $o->get_meta(EVC_Cash_Till_Rules::FOLLOWUP_META, true);
        if (strpos($follow, EVC_Cash_Till_Rules::FOLLOWUP_MANAGER_PREFIX) === 0) {
            return EVC_Cash_Till_Copy::ADMIN_NEEDS_CHECK;
        }
        if (in_array((string) $o->get_status(), array('pending', 'on-hold', 'processing', 'failed'), true)) {
            return EVC_Cash_Till_Copy::ADMIN_NEEDS_CHECK_STALE;
        }
        return '';
    }

    /**
     * @return array<int,array{id:int,date:string,customer:string,amount:string,status:string,check:string,url:string}>|null null = unreadable
     */
    public function rows(): ?array {
        if (!function_exists('wc_get_orders')) {
            return null;
        }
        $orders = wc_get_orders(array('created_via' => EVC_Cash_Till_Rules::CREATED_VIA, 'limit' => self::LIMIT, 'orderby' => 'ID', 'order' => 'DESC', 'return' => 'objects', 'status' => array_keys(wc_get_order_statuses())));
        if (!is_array($orders)) {
            return null;
        }
        $out = array();
        foreach ($orders as $o) {
            if (!$o instanceof WC_Order || $o instanceof WC_Order_Refund) {
                continue;
            }
            $id = (int) $o->get_id();
            $customer = (int) $o->get_customer_id();
            $meta = $o->get_meta(EVC_Cash_Till_Rules::ORDER_META, true);
            if (!is_string($meta) || $meta === '' || !hash_equals($this->config->ref(EVC_Cash_Till_Rules::MARKER_NAMESPACE, $id . ':' . $customer), $meta)) {
                continue; // only orders this path made and signed
            }
            $date = $o->get_date_created();
            $out[] = array(
                'id' => $id,
                'date' => $date ? wp_date('d/m/Y H:i', $date->getTimestamp()) : '',
                'customer' => trim($o->get_billing_first_name() . ' ' . $o->get_billing_last_name()),
                'amount' => str_replace('.', ',', (string) wc_format_decimal($o->get_total(), 2)) . ' €',
                'status' => (string) wc_get_order_status_name($o->get_status()),
                'check' => self::check_text($o),
                'url' => (string) $o->get_edit_order_url(),
            );
        }
        return $out;
    }
}
