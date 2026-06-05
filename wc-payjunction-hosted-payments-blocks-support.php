<?php
/**
 * Server-side payment method registration for the Checkout block.
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;

final class WC_PayJunction_HP_Blocks_Support extends AbstractPaymentMethodType {
    protected $name = 'payjunction_hp_gateway';

    private array $settings = array();

    public function initialize(): void {
        $this->settings = get_option( 'woocommerce_payjunction_hp_gateway_settings', array() );
    }

    public function is_active(): bool {
        return $this->get_setting( 'enabled', 'yes' ) === 'yes';
    }

    public function get_payment_method_script_handles(): array {
        $handle = 'wc-payjunction-hp-blocks';

        wp_register_script(
            $handle,
            plugins_url( 'assets/js/blocks-checkout.js', __FILE__ ),
            array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
            $this->get_plugin_version(),
            true
        );

        return array( $handle );
    }

    public function get_payment_method_script_handles_for_admin(): array {
        return $this->get_payment_method_script_handles();
    }

    public function get_payment_method_data(): array {
        return array(
            'title'       => wp_strip_all_tags( $this->get_setting( 'title', 'Credit/Debit - Secure Checkout' ) ),
            'description' => wp_kses_post(
                $this->get_setting(
                    'description',
                    'Secure hosted checkout page provided by <a target="_blank" href="https://www.payjunction.com">PayJunction.</a> Once payment is complete, you will be redirected back to the store.'
                )
            ),
            'supports'    => $this->get_supported_features(),
            'enabled'     => $this->is_active(),
        );
    }

    public function get_supported_features(): array {
        return array( 'products' );
    }

    private function get_setting( string $key, $default = '' ) {
        return $this->settings[ $key ] ?? $default;
    }

    private function get_plugin_version(): string {
        return class_exists( 'WC_PayJunction_HP' ) ? WC_PayJunction_HP::VERSION : '1.0.12';
    }
}

add_action(
    'woocommerce_blocks_payment_method_type_registration',
    static function ( PaymentMethodRegistry $payment_method_registry ): void {
        $payment_method_registry->register( new WC_PayJunction_HP_Blocks_Support() );
    }
);
