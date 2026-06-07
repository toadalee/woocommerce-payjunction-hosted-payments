<?php
/*
Plugin Name: PayJunction Hosted Payments Gateway Module for WooCommerce
Description: Credit Card Processing Module for WooCommerce using the PayJunction Hosted Payments service
Version: 1.0.18
Plugin URI: https://support.payjunction.com/hc/en-us/articles/211732807-WooCommerce
Author: Matthew E. Cooper
Author URI: https://www.payjunction.com
Requires Plugins: woocommerce
*/

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/wc-payjunction-hosted-payments-tools.php';
require_once __DIR__ . '/wc-payjunction-hosted-payments-callback.php';
require_once __DIR__ . '/wc-payjunction-hosted-payments-rest-api.php';
require_once __DIR__ . '/wc-payjunction-hosted-payments-blocks.php';

add_action( 'before_woocommerce_init', 'payjunction_hp_declare_woocommerce_features' );

function payjunction_hp_declare_woocommerce_features() {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
}

/**
 * Use init (not plugins_loaded) to avoid triggering translation loading too early
 * (WP 6.7+ notice about _load_textdomain_just_in_time).
 */
add_action( 'init', 'payjunction_hp_init', 10 );

function payjunction_hp_init() {
    if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
        return;
    }

    class WC_PayJunction_HP extends WC_Payment_Gateway {

        /**
         * IMPORTANT: Do NOT type-hint properties that exist in WC_Payment_Gateway.
         * WooCommerce defines these as untyped; PHP forbids re-declaring with types.
         */
        public $id = 'payjunction_hp_gateway';
        public $method_title = 'PayJunction Hosted Payments';
        public $method_description = 'Processes payments via the Hosted Payments service by PayJunction';
        public $has_fields = false;
        public $supports = array( 'refunds' );
        public $order_button_text = 'Make Payment';

        /** Plugin version */
        const VERSION = '1.0.18';

        /** Internal meta keys / constants */
        const PJ_TESTMODE_META_KEY = '_pj_hp_test_mode';
        const PJ_TESTMODE_TRUE = 'labs';
        const PJ_TESTMODE_FALSE = 'prod';

        /** ===== Internal (typed & encapsulated) properties ===== */
        const GATEWAY_ID = 'payjunction_hp_gateway';

        private $slug = 'woocommerce-payjunction-hosted-payments';
        private $log_settings_key;
        private $debugging = false;

        private $shopname = '';
        private $sb_shopname = 'pj-qs-01';

        private $pay_desc = 'Payment on Woocommerce order #%oi';
        private $customerror = 'There was an error with the payment process. Please contact us directly for assistance.';

        private $apilogin = '';
        private $apipassword = '';
        private $sb_apilogin = 'pj-ql-01';
        private $sb_apipassword = 'pj-ql-01p';

        private $testmode = false;
        private $simpleamounts = false;

        public $view_transaction_url = '';

        /** Callback handler instance */
        private $response_handler;

        public function __construct() {
            $this->id = self::GATEWAY_ID;
            $this->log_settings_key = 'wc_' . $this->slug . '_debug';

            // Define admin fields and load settings.
            $this->init_form_fields();
            $this->addLinkToLog();
            $this->init_settings();

            $this->load_settings_from_wc();

            $this->view_transaction_url = $this->testmode
                ? 'https://www.payjunctionlabs.com/trinity/vt#/transactions/%s/view'
                : 'https://www.payjunction.com/trinity/vt#/transactions/%s/view';

            // Instantiate callback handler (it registers its endpoint via WC API hook)
            $this->response_handler = new WC_Gateway_PayJunction_Response(
                $this->apilogin,
                $this->apipassword,
                $this->customerror,
                $this->testmode,
                $this->sb_apilogin,
                $this->sb_apipassword,
                $this->debugging
            );

            if ( $this->testmode ) {
                $this->description =
                    '<p><span style="color:red; font-weight:bold">*TEST MODE*</span></p>'
                    . '<p><span style="color:red; font-weight:bold">Transactions will be processed on the sandbox server at PayJunctionLabs.com</span></p>'
                    . $this->description;
            }

            add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
        }

        /** Load settings safely (with defaults) */
        private function load_settings_from_wc() {
            $get = function ( string $key, $default = '' ) {
                return $this->get_option( $key, $default );
            };

            $this->shopname       = (string) $get( 'shopname', $this->shopname );
            $this->sb_shopname    = (string) $get( 'sb_shopname', $this->sb_shopname );

            // These are WC_Payment_Gateway properties (untyped), so they are safe to assign.
            $this->title          = (string) $get( 'title', 'Credit/Debit - Secure Checkout' );
            $this->description    = (string) $get(
                'description',
                'Secure hosted checkout page provided by <a target="_blank" href="https://www.payjunction.com">PayJunction.</a> Once payment is complete, you will be redirected back to the store.'
            );

            $this->pay_desc       = (string) $get( 'pay_desc', $this->pay_desc );
            $this->customerror    = (string) $get( 'customerror', $this->customerror );

            $this->apilogin       = (string) $get( 'apilogin', $this->apilogin );
            $this->apipassword    = (string) $get( 'apipassword', $this->apipassword );
            $this->sb_apilogin    = (string) $get( 'sb_apilogin', $this->sb_apilogin );
            $this->sb_apipassword = (string) $get( 'sb_apipassword', $this->sb_apipassword );

            $this->testmode       = $get( 'testmode', 'no' ) === 'yes';
            $this->simpleamounts  = $get( 'simpleamounts', 'no' ) === 'yes';

            $this->debugging      = $get( $this->log_settings_key, 'no' ) === 'yes';
        }

        public function init_form_fields() {
            $this->form_fields = array(
                'module_title' => array(
                    'title' => 'PayJunction Hosted Payments',
                    'type'  => 'title',
                ),
                'enabled' => array(
                    'title'   => 'Enable',
                    'type'    => 'checkbox',
                    'label'   => 'Enable the PayJunction Hosted Payments service in WooCommerce',
                    'default' => 'yes',
                ),
                'testmode' => array(
                    'title'       => 'Enable Test Mode',
                    'description' => 'Enable this mode to prevent live processing of credit cards for testing purposes',
                    'type'        => 'checkbox',
                    'default'     => 'no',
                ),
                'shopname' => array(
                    'title'       => 'Production Hosted Payments Shop Name',
                    'description' => 'Please see our guide <a target="_blank" href="https://support.payjunction.com/hc/en-us/articles/115000089613-How-Do-I-Manage-My-Hosted-Payment-Shops-">here</a>'
                        . ' for help with obtaining your Shop name or to create a new Shop for WooCommerce',
                    'type'        => 'text',
                    'default'     => '',
                ),
                'sb_shopname' => array(
                    'title'       => 'SANDBOX Hosted Payments Shop Name',
                    'description' => 'Sets the shopname to use when Test Mode is enabled.',
                    'type'        => 'text',
                    'default'     => 'pj-qs-01',
                ),
                'apilogin' => array(
                    'title'       => 'Production API Login',
                    'description' => 'Please see our guide <a target="_blank" href="https://support.payjunction.com/hc/en-us/articles/213978008-How-to-Create-or-Update-the-API-Login-and-or-Password">here</a>'
                        . ' for instructions on creating or updating your API credentials',
                    'type'        => 'text',
                ),
                'apipassword' => array(
                    'title'       => 'Production API Password',
                    'description' => 'Please see our guide <a target="_blank" href="https://support.payjunction.com/hc/en-us/articles/213978008-How-to-Create-or-Update-the-API-Login-and-or-Password">here</a>'
                        . ' for instructions on creating or updating your API credentials',
                    'type'        => 'password',
                ),
                'sb_apilogin' => array(
                    'title'       => 'SANDBOX API Login',
                    'description' => 'Sets the API login name to use when Test Mode is enabled.',
                    'type'        => 'text',
                    'default'     => 'pj-ql-01',
                ),
                'sb_apipassword' => array(
                    'title'       => 'SANDBOX API Password',
                    'description' => 'Sets the API password to use when Test Mode is enabled.',
                    'type'        => 'password',
                    'default'     => 'pj-ql-01p',
                ),
                'pay_desc' => array(
                    'title'       => 'Payment Description for Hosted Payments',
                    'description' => 'Sets the description for the payment after the user is redirected to the secure checkout page. Use %oi to insert the WC order ID.',
                    'type'        => 'textarea',
                    'default'     => 'Payment on WooCommerce order #%oi',
                ),
                'title' => array(
                    'title'       => 'Payment Option Title',
                    'description' => 'Sets the title of the payment option for the customer on the checkout screen',
                    'type'        => 'text',
                    'default'     => 'Credit/Debit - Secure Checkout',
                ),
                'description' => array(
                    'title'       => 'Payment Option Description',
                    'description' => 'Description of the payment method for the customer at checkout',
                    'type'        => 'textarea',
                    'default'     => 'Secure hosted checkout page provided by <a target="_blank" href="https://www.payjunction.com">PayJunction.</a>'
                        . ' Once payment is complete, you will be redirected back to the store.',
                ),
                'customerror' => array(
                    'title'       => 'Custom Error Message',
                    'description' => 'Sets a custom error message on unrecoverable errors when trying to redirect to the secure checkout or when validating the payment details with PayJunction.',
                    'type'        => 'textarea',
                    'default'     => 'There was an error with the payment process. Please contact us directly for assistance.',
                ),
                'simpleamounts' => array(
                    'title'       => 'Simple Amounts',
                    'description' => 'If a third-party plugin causes issues with setting the correct amount, enable this option'
                        . ' to only fetch the total amount for the order and not attempt to break down the tax and shipping.',
                    'type'        => 'checkbox',
                    'default'     => 'no',
                ),
            );
        }

        public function addLinkToLog() {
            $label = __( 'Enable Logging', 'woothemes' );
            $description = __( 'Enable the logging of errors.', 'woothemes' );

            if ( defined( 'WC_LOG_DIR' ) ) {
                $log_url = add_query_arg( 'tab', 'logs', add_query_arg( 'page', 'wc-status', admin_url( 'admin.php' ) ) );
                $log_key = $this->slug . '-' . sanitize_file_name( wp_hash( $this->slug ) ) . '-log';
                $log_url = add_query_arg( 'log_file', $log_key, $log_url );

                $label .= ' | ' . sprintf(
                    __( '%1$sView Log%2$s', 'woothemes' ),
                    '<a href="' . esc_url( $log_url ) . '">',
                    '</a>'
                );
            }

            $this->form_fields[ $this->log_settings_key ] = array(
                'title'       => __( 'Debug Log', 'woothemes' ),
                'label'       => $label,
                'description' => $description,
                'type'        => 'checkbox',
                'default'     => 'no',
            );
        }

        public function process_payment( $order_id ) {
            if ( $this->debugging ) {
                PayJunction_Tools::log_debug( 'Running: process_payment' );
            }

            try {
                $order = wc_get_order( $order_id );
                if ( ! $order ) {
                    throw new RuntimeException( "Order not found: #{$order_id}" );
                }

                if ( $this->debugging ) {
                    PayJunction_Tools::log_debug( "Order #{$order->get_id()} created" );
                }

                if ( $this->testmode ) {
                    $order->add_order_note( "TEST TRANSACTION on PJLABS" );
                }

                $this->set_transaction_mode_on_order( $order );
                $this->validate_shop_name();
                $payment_link = $this->generate_hosted_payment_link( $order );

                if ( $this->debugging ) {
                    PayJunction_Tools::log_debug( "Payment link created: {$payment_link}" );
                }

                return array(
                    'result'   => 'success',
                    'redirect' => $payment_link,
                );
            } catch ( Throwable $ex ) {
                PayJunction_Tools::log_error( $ex->getMessage() );
                wc_add_notice( $this->customerror, 'error' );
                return array( 'result' => 'failure' );
            }
        }

        public function process_refund( $order_id, $amount = null, $reason = '' ) {
            if ( $this->debugging ) {
                PayJunction_Tools::log_debug( "Attempting to refund: order_id={$order_id}, amount={$amount}, reason={$reason}" );
            }

            try {
                $amount = (float) $amount;
                if ( $amount <= 0 ) {
                    return new WP_Error( 'error', 'You must enter an amount to refund.' );
                }

                $order = wc_get_order( $order_id );
                if ( ! $order ) {
                    PayJunction_Tools::log_error( "Attempted refund but order does not appear to exist." );
                    return new WP_Error( 'error', "Order not found: #{$order_id}" );
                }

                $transaction_id = $order->get_transaction_id();
                if ( empty( $transaction_id ) ) {
                    return new WP_Error( 'error', "No transaction ID found for order #{$order_id}" );
                }

                $order_testmode = self::get_transaction_mode_on_order( $order );

                $client = ( $order_testmode === self::PJ_TESTMODE_TRUE )
                    ? new PayJunction_REST( $this->sb_apilogin, $this->sb_apipassword, true, $this->debugging )
                    : new PayJunction_REST( $this->apilogin, $this->apipassword, false, $this->debugging );

                $notes = "Refund Order #{$order_id} via Woocommerce:\n{$reason}";

                if ( $this->debugging ) {
                    PayJunction_Tools::log_debug( "Sending to PayJunction_REST for processing" );
                }

                $result = $client->refund_transaction( $transaction_id, $amount, $notes );

                if ( $this->debugging ) {
                    $has_error = $result instanceof WP_Error;
                    PayJunction_Tools::log_debug( "Refund result: " . ( ! $has_error ? "Refunded" : $result->get_error_message() ) );
                }

                return $result;
            } catch ( Throwable $ex ) {
                PayJunction_Tools::log_error( 'Caught exception: ' . $ex->getMessage() );
                return new WP_Error( 'error', "Exception: " . $ex->getMessage() );
            }
        }

        private function set_transaction_mode_on_order( WC_Order $order ) {
            $mode = $this->testmode ? self::PJ_TESTMODE_TRUE : self::PJ_TESTMODE_FALSE;
            $order->update_meta_data( self::PJ_TESTMODE_META_KEY, $mode );
            $order->save_meta_data();
        }

        public static function get_transaction_mode_on_order( $order ) {
            return $order instanceof WC_Order ? $order->get_meta( self::PJ_TESTMODE_META_KEY, true ) : '';
        }

        private function generate_hosted_payment_link( WC_Order $order ): string {
            $order_id = $order->get_id();
            $base_url = $this->testmode ? 'payjunctionlabs' : 'payjunction';
            $shop_name = $this->get_shop_name();

            $query_array_full = array_merge(
                array( 'store' => $shop_name, 'invoice' => "woocommerce #{$order_id}" ),
                $this->get_order_description_query_array( $order_id ),
                $this->get_amounts_query_array( $order ),
                self::get_billing_query_array( $order ),
                self::get_shipping_query_array( $order ),
                self::get_order_id_query_array( $order_id ),
                $this->get_relay_url()
            );

            return 'https://www.' . $base_url . '.com/trinity/quickshop/add_to_cart_snap.action?' . http_build_query( $query_array_full );
        }

        private function get_shop_name(): string {
            return trim( $this->testmode ? $this->sb_shopname : $this->shopname );
        }

        private function validate_shop_name() {
            $shop_name = $this->get_shop_name();

            if ( $shop_name === '' ) {
                $mode = $this->testmode ? 'sandbox' : 'production';
                throw new RuntimeException( "PayJunction {$mode} Hosted Payments Shop Name is not configured." );
            }

            if ( $this->debugging ) {
                $mode = $this->testmode ? 'sandbox' : 'production';
                PayJunction_Tools::log_debug( "Using PayJunction {$mode} Hosted Payments Shop Name: {$shop_name}" );
            }
        }

        private function get_relay_url(): array {
            return array( 'relay' => WC()->api_request_url( strtolower( get_class( $this->response_handler ) ) ) );
        }

        public static function get_billing_query_array( $order ): array {
            return array(
                'billingFirstName'     => $order->get_billing_first_name(),
                'billingLastName'      => $order->get_billing_last_name(),
                'billingPhone'         => $order->get_billing_phone(),
                'billingStreetAddress' => $order->get_billing_address_1(),
                'billingCity'          => $order->get_billing_city(),
                'billingTerritory'     => $order->get_billing_state(),
                'billingZip'           => $order->get_billing_postcode(),
                'billingCountry'       => $order->get_billing_country(),
                'billingEmail'         => $order->get_billing_email(),
                'billingCompany'       => $order->get_billing_company(),
            );
        }

        public static function get_shipping_query_array( $order ): array {
            $street = $order->get_shipping_address_1();
            $street2 = $order->get_shipping_address_2();
            if ( ! empty( $street2 ) ) {
                $street .= ' ' . $street2;
            }

            return array(
                'shippingFirstName'     => $order->get_shipping_first_name(),
                'shippingLastName'      => $order->get_shipping_last_name(),
                'shippingStreetAddress' => $street,
                'shippingCity'          => $order->get_shipping_city(),
                'shippingZip'           => $order->get_shipping_postcode(),
                'shippingCountry'       => $order->get_shipping_country(),
            );
        }

        public static function get_order_id_query_array( $order_id ): array {
            return array( 'wcOrderId' => $order_id );
        }

        private function get_order_description_query_array( int $order_id ): array {
            return array(
                'description' => str_replace( '%oi', (string) $order_id, $this->pay_desc ),
            );
        }

        private function get_amounts_query_array( WC_Order $order ): array {
            $query_array = array();

            if ( ! $this->simpleamounts ) {
                $subtotal = (float) $order->get_subtotal();
                $discount_amount = (float) $order->get_total_discount();

                $subtotal_with_discount = number_format( ( $subtotal - round( $discount_amount, 2 ) ), 2, '.', '' );

                if ( $this->debugging ) {
                    PayJunction_Tools::log_debug(
                        "Subtotal: {$subtotal}\nDiscount: {$discount_amount}\nSubtotal with the discount applied: {$subtotal_with_discount}"
                    );
                }

                $query_array['price'] = $subtotal_with_discount;

                $amount_shipping = (float) $order->get_total_shipping();
                if ( $amount_shipping > 0 ) {
                    $query_array['need_to_ship'] = 'Yes';
                    $query_array['s_h_amount'] = number_format( $amount_shipping, 2, '.', '' );
                }

                $amount_tax = (float) $order->get_total_tax();
                if ( $amount_tax > 0 ) {
                    $query_array['need_to_tax'] = 'Yes';
                    $query_array['tax_amount'] = number_format( $amount_tax, 2, '.', '' );
                }
            } else {
                $query_array['price'] = number_format( (float) $order->get_total(), 2, '.', '' );
            }

            return $query_array;
        }
    }

    // Register gateway with WooCommerce.
    add_filter( 'woocommerce_payment_gateways', function ( $methods ) {
        $methods[] = 'WC_PayJunction_HP';
        return $methods;
    } );
}
