<?php
defined('ABSPATH') || exit;
/**
 * STAGE-09 (staging finding a): the WooCommerce order-received page of a Club bank-transfer order says, in plain
 * Greek, what happens next. Print only: it changes no order, no membership and no setting. Shown only for an order
 * of the Club product that belongs to the signed-in customer; the cash sentence only while the cash way is on.
 */
final class EVC_Cash_Till_Thankyou {
    /** @var EVC_Commerce_Source_Config */
    private $config;

    public function __construct(EVC_Commerce_Source_Config $config) {
        EVC_Cash_Till_Feature::assert_constructible(__CLASS__);
        $this->config = $config;
    }

    public function register(): void {
        add_action('woocommerce_thankyou', array($this, 'render'), 20, 1);
    }

    /** @param mixed $order_id */
    public function render($order_id): void {
        $text = $this->text_for(is_numeric($order_id) ? (int) $order_id : 0, (int) get_current_user_id());
        if ($text === null) {
            return;
        }
        echo '<section class="evc-cash-next" style="margin:1.5em 0;padding:1em 1.25em;border:1px solid #cfcfcf;border-radius:8px">';
        echo '<h2>' . esc_html(EVC_Cash_Till_Copy::THANKYOU_TITLE) . '</h2><ol>';
        foreach ($text['steps'] as $step) {
            echo '<li>' . esc_html($step) . '</li>';
        }
        echo '</ol>';
        if ($text['cash'] !== '') {
            echo '<p>' . esc_html($text['cash']) . '</p>';
        }
        echo '<p><a class="button" href="' . esc_url(EVC_Customer_Shell::shell_url()) . '">' . esc_html(EVC_Cash_Till_Copy::THANKYOU_LINK) . '</a></p>';
        echo '</section>';
    }

    /** @return array{steps:string[],cash:string}|null null = print nothing */
    public function text_for(int $order_id, int $viewer): ?array {
        $order = $order_id > 0 && function_exists('wc_get_order') ? wc_get_order($order_id) : false;
        if (!$order instanceof WC_Order || $order instanceof WC_Order_Refund || $viewer < 1 || (int) $order->get_customer_id() !== $viewer) {
            return null;
        }
        $club = false;
        foreach ($order->get_items('line_item') as $item) {
            if ($item instanceof WC_Order_Item_Product && (int) $item->get_product_id() === $this->config->product_id) {
                $club = true;
            }
        }
        if (!in_array((string) $order->get_status(), array('pending', 'on-hold', 'processing'), true)) {
            return null; // L6: the deposit text only while the order still waits for the shop
        }
        if (!$club || (string) $order->get_payment_method() !== EVC_Commerce_Source_Config::PAYMENT_METHOD || (string) $order->get_created_via() === EVC_Cash_Till_Rules::CREATED_VIA) {
            return null;
        }
        return array(
            'steps' => array(
                sprintf(EVC_Cash_Till_Copy::THANKYOU_STEP_PAY, '#' . (int) $order->get_id()),
                EVC_Cash_Till_Copy::THANKYOU_STEP_WAIT,
                EVC_Cash_Till_Copy::THANKYOU_STEP_APP,
            ),
            'cash' => EVC_Cash_Till_Copy::THANKYOU_CASH,
        );
    }
}
