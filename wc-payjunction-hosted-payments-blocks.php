<?php
/**
 * WooCommerce Blocks checkout integration for PayJunction Hosted Payments.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'woocommerce_blocks_loaded', 'payjunction_hp_load_blocks_support' );

function payjunction_hp_load_blocks_support(): void {
    if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
        return;
    }

    require_once __DIR__ . '/wc-payjunction-hosted-payments-blocks-support.php';
}
