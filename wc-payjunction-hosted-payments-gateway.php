<?php
/*
Plugin Name: PayJunction Hosted Payments Gateway Module for WooCommerce
Description: Credit Card Processing Module for WooCommerce using the PayJunction Hosted Payments service
Version: 1.1.0-beta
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
add_action( 'wp_ajax_payjunction_hp_publishable_keys', 'payjunction_hp_handle_publishable_keys_ajax' );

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
        public $supports = array( 'products', 'refunds' );
        public $order_button_text = 'Make Payment';

        /** Plugin version */
        const VERSION = '1.1.0-beta';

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
        private $payment_mode = 'hosted';
        private $publishable_key = '';
        private $sb_publishable_key = '';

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
            $this->has_fields = $this->is_tokenization_mode();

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
            add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
            add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_scripts' ) );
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
            $this->payment_mode   = (string) $get( 'payment_mode', 'hosted' );
            $this->publishable_key    = (string) $get( 'publishable_key', $this->publishable_key );
            $this->sb_publishable_key = (string) $get( 'sb_publishable_key', $this->sb_publishable_key );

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
                'tokenization_title' => array(
                    'title'       => 'JavaScript Tokenization Beta',
                    'type'        => 'title',
                    'description' => 'Optional on-site tokenized checkout mode for classic shortcode checkout. Checkout Blocks tokenization will be added in a later beta.',
                ),
                'payment_mode' => array(
                    'title'       => 'Payment Mode',
                    'description' => 'Use Hosted Payments Redirect for the existing redirect flow. Use JavaScript Tokenization only on staging until fully validated.',
                    'type'        => 'select',
                    'default'     => 'hosted',
                    'options'     => array(
                        'hosted'       => 'Hosted Payments Redirect',
                        'tokenization' => 'JavaScript Tokenization (Classic Checkout Beta)',
                    ),
                ),
                'sb_publishable_key' => array(
                    'title'       => 'SANDBOX Publishable Key',
                    'type'        => 'payjunction_publishable_key',
                    'environment' => 'sandbox',
                    'description' => 'Used by PayJunction JavaScript Tokenization in sandbox mode.',
                    'default'     => '',
                ),
                'publishable_key' => array(
                    'title'       => 'Production Publishable Key',
                    'type'        => 'payjunction_publishable_key',
                    'environment' => 'production',
                    'description' => 'Used by PayJunction JavaScript Tokenization in production mode.',
                    'default'     => '',
                ),
            );
        }

        public function enqueue_admin_scripts( $hook ) {
            if ( $hook !== 'woocommerce_page_wc-settings' ) {
                return;
            }

            $section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';
            if ( $section !== $this->id ) {
                return;
            }

            $handle = 'wc-payjunction-hp-admin-publishable-keys';
            wp_enqueue_script(
                $handle,
                plugins_url( 'assets/js/admin-publishable-keys.js', __FILE__ ),
                array( 'jquery' ),
                self::VERSION,
                true
            );

            wp_localize_script(
                $handle,
                'PayJunctionHPAdmin',
                array(
                    'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                    'nonce'   => wp_create_nonce( 'payjunction_hp_publishable_keys' ),
                )
            );
        }

        public function enqueue_checkout_scripts() {
            if ( ! $this->is_tokenization_mode() || ! is_checkout() || is_order_received_page() ) {
                return;
            }

            $publishable_key = $this->get_publishable_key();
            if ( $publishable_key === '' ) {
                return;
            }

            wp_enqueue_script(
                'payjunction-js-sdk',
                $this->get_payjunction_sdk_url(),
                array(),
                null,
                true
            );

            $handle = 'wc-payjunction-hp-tokenized-checkout';
            wp_enqueue_script(
                $handle,
                plugins_url( 'assets/js/tokenized-checkout.js', __FILE__ ),
                array( 'jquery', 'payjunction-js-sdk' ),
                self::VERSION,
                true
            );

            wp_localize_script(
                $handle,
                'PayJunctionHPTokenized',
                array(
                    'gatewayId'      => $this->id,
                    'publishableKey' => $publishable_key,
                    'messages'       => array(
                        'missingFields' => 'Enter your card number, expiration date, and security code.',
                        'tokenFailed'   => 'Unable to securely tokenize your card. Please check your card details and try again.',
                    ),
                )
            );
        }

        public function generate_payjunction_publishable_key_html( $key, $data ) {
            $field_key   = $this->get_field_key( $key );
            $defaults    = array(
                'title'       => '',
                'disabled'    => false,
                'class'       => '',
                'css'         => '',
                'placeholder' => '',
                'type'        => 'text',
                'desc_tip'    => false,
                'description' => '',
                'environment' => 'sandbox',
            );
            $data        = wp_parse_args( $data, $defaults );
            $environment = sanitize_key( $data['environment'] );
            $description = $this->get_description_html( $data );
            $value       = $this->get_option( $key );

            ob_start();
            ?>
            <tr valign="top">
                <th scope="row" class="titledesc">
                    <label for="<?php echo esc_attr( $field_key ); ?>"><?php echo esc_html( $data['title'] ); ?> <?php echo wp_kses_post( $this->get_tooltip_html( $data ) ); ?></label>
                </th>
                <td class="forminp">
                    <fieldset class="payjunction-hp-publishable-key" data-environment="<?php echo esc_attr( $environment ); ?>" data-field-id="<?php echo esc_attr( $field_key ); ?>">
                        <input
                            class="input-text regular-input"
                            type="text"
                            name="<?php echo esc_attr( $field_key ); ?>"
                            id="<?php echo esc_attr( $field_key ); ?>"
                            value="<?php echo esc_attr( $value ); ?>"
                            placeholder="<?php echo esc_attr( $data['placeholder'] ); ?>"
                            style="<?php echo esc_attr( $data['css'] ); ?>"
                        />
                        <p class="payjunction-hp-key-actions">
                            <button type="button" class="button payjunction-hp-fetch-keys">Fetch Keys</button>
                            <select class="payjunction-hp-key-select" aria-label="PayJunction publishable keys">
                                <option value="">Select a key...</option>
                            </select>
                            <button type="button" class="button payjunction-hp-save-key">Use Selected Key</button>
                            <button type="button" class="button payjunction-hp-create-key">Create New Key</button>
                        </p>
                        <p class="payjunction-hp-key-message"></p>
                        <?php echo wp_kses_post( $description ); ?>
                    </fieldset>
                </td>
            </tr>
            <?php
            return ob_get_clean();
        }

        public function payment_fields() {
            if ( ! $this->is_tokenization_mode() ) {
                parent::payment_fields();
                return;
            }

            if ( $this->get_publishable_key() === '' ) {
                $mode = $this->testmode ? 'sandbox' : 'production';
                echo '<p class="woocommerce-error">' . esc_html( "PayJunction {$mode} publishable key is not configured." ) . '</p>';
                return;
            }

            if ( $this->description ) {
                echo wpautop( wp_kses_post( $this->description ) );
            }

            ?>
            <fieldset id="payjunction-hp-tokenized-card-form" class="wc-credit-card-form wc-payment-form">
                <p class="form-row form-row-wide">
                    <label for="payjunction-hp-card-number">Card number <span class="required">*</span></label>
                    <input id="payjunction-hp-card-number" class="input-text wc-credit-card-form-card-number" type="text" inputmode="numeric" autocomplete="cc-number" />
                </p>
                <p class="form-row form-row-first">
                    <label for="payjunction-hp-card-expiry">Expiration (MM / YY) <span class="required">*</span></label>
                    <input id="payjunction-hp-card-expiry" class="input-text wc-credit-card-form-card-expiry" type="text" inputmode="numeric" autocomplete="cc-exp" placeholder="MM / YY" />
                </p>
                <p class="form-row form-row-last">
                    <label for="payjunction-hp-card-cvv">Security code <span class="required">*</span></label>
                    <input id="payjunction-hp-card-cvv" class="input-text wc-credit-card-form-card-cvc" type="text" inputmode="numeric" autocomplete="cc-csc" />
                </p>
                <input type="hidden" name="payjunction_hp_token_id" id="payjunction-hp-token-id" value="" />
                <div class="clear"></div>
            </fieldset>
            <?php
        }

        public function validate_fields() {
            if ( ! $this->is_tokenization_mode() ) {
                return true;
            }

            if ( $this->get_publishable_key() === '' ) {
                $mode = $this->testmode ? 'sandbox' : 'production';
                wc_add_notice( "PayJunction {$mode} publishable key is not configured.", 'error' );
                return false;
            }

            $token_id = isset( $_POST['payjunction_hp_token_id'] ) ? sanitize_text_field( wp_unslash( $_POST['payjunction_hp_token_id'] ) ) : '';
            if ( $token_id === '' ) {
                wc_add_notice( 'Payment could not be tokenized. Please check your card details and try again.', 'error' );
                return false;
            }

            return true;
        }

        public function is_available() {
            if ( ! parent::is_available() ) {
                return false;
            }

            return true;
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

                if ( $this->is_tokenization_mode() ) {
                    return $this->process_tokenized_payment( $order );
                }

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

        private function process_tokenized_payment( WC_Order $order ) {
            $token_id = isset( $_POST['payjunction_hp_token_id'] ) ? sanitize_text_field( wp_unslash( $_POST['payjunction_hp_token_id'] ) ) : '';
            if ( $token_id === '' ) {
                throw new RuntimeException( 'Missing PayJunction tokenId for tokenized payment.' );
            }

            $this->validate_publishable_key();
            $client = $this->get_rest_client_for_current_mode();
            $result = $client->charge_tokenized_transaction( $this->get_tokenized_transaction_options( $order, $token_id ) );

            if ( is_wp_error( $result ) ) {
                throw new RuntimeException( $result->get_error_message() );
            }

            if ( empty( $result->transactionId ) ) {
                throw new RuntimeException( 'PayJunction did not return a transaction ID.' );
            }

            if ( isset( $result->response->approved ) && ! $result->response->approved ) {
                $message = isset( $result->response->message ) ? $result->response->message : 'Payment was not approved.';
                throw new RuntimeException( $message );
            }

            if ( isset( $result->status ) && $result->status !== 'CAPTURE' ) {
                $message = isset( $result->response->message ) ? $result->response->message : 'Payment was not captured.';
                throw new RuntimeException( $message );
            }

            $order->payment_complete( (string) $result->transactionId );
            $order->add_order_note( 'PayJunction tokenized payment captured. Transaction ID: ' . (string) $result->transactionId );

            if ( function_exists( 'WC' ) && WC()->cart ) {
                WC()->cart->empty_cart();
            }

            return array(
                'result'   => 'success',
                'redirect' => $order->get_checkout_order_received_url(),
            );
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

        private function is_tokenization_mode() {
            return $this->payment_mode === 'tokenization';
        }

        private function get_publishable_key() {
            return trim( $this->testmode ? $this->sb_publishable_key : $this->publishable_key );
        }

        private function validate_publishable_key() {
            if ( $this->get_publishable_key() === '' ) {
                $mode = $this->testmode ? 'sandbox' : 'production';
                throw new RuntimeException( "PayJunction {$mode} publishable key is not configured." );
            }
        }

        private function get_payjunction_sdk_url() {
            return $this->testmode
                ? 'https://www.payjunctionlabs.com/trinity/js/sdk.js'
                : 'https://www.payjunction.com/trinity/js/sdk.js';
        }

        private function get_rest_client_for_current_mode() {
            return $this->testmode
                ? new PayJunction_REST( $this->sb_apilogin, $this->sb_apipassword, true, $this->debugging )
                : new PayJunction_REST( $this->apilogin, $this->apipassword, false, $this->debugging );
        }

        private function get_tokenized_transaction_options( WC_Order $order, $token_id ) {
            $order_id = $order->get_id();
            $options = array(
                'action'                    => 'CHARGE',
                'status'                    => 'CAPTURE',
                'tokenId'                   => $token_id,
                'amountBase'                => number_format( (float) $order->get_total(), 2, '.', '' ),
                'invoiceNumber'             => substr( 'WC-' . $order_id, 0, 32 ),
                'metadata[externalId]'      => substr( (string) $order_id, 0, 36 ),
                'metadata[externalData]'    => 'WOOCOMMERCE',
                'note'                      => str_replace( '%oi', (string) $order_id, $this->pay_desc ),
                'billingFirstName'          => $order->get_billing_first_name(),
                'billingLastName'           => $order->get_billing_last_name(),
                'billingPhone'              => $order->get_billing_phone(),
                'billingAddress'            => trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
                'billingCity'               => $order->get_billing_city(),
                'billingState'              => $order->get_billing_state(),
                'billingZip'                => $order->get_billing_postcode(),
                'billingCountry'            => $order->get_billing_country(),
                'billingEmail'              => $order->get_billing_email(),
                'shippingFirstName'         => $order->get_shipping_first_name(),
                'shippingLastName'          => $order->get_shipping_last_name(),
                'shippingAddress'           => trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() ),
                'shippingCity'              => $order->get_shipping_city(),
                'shippingState'             => $order->get_shipping_state(),
                'shippingZip'               => $order->get_shipping_postcode(),
                'shippingCountry'           => $order->get_shipping_country(),
            );

            return array_filter(
                $options,
                function ( $value ) {
                    return $value !== '' && $value !== null;
                }
            );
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

function payjunction_hp_handle_publishable_keys_ajax() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'You do not have permission to manage PayJunction settings.' ), 403 );
    }

    check_ajax_referer( 'payjunction_hp_publishable_keys', 'nonce' );

    $operation   = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
    $environment = isset( $_POST['environment'] ) ? sanitize_key( wp_unslash( $_POST['environment'] ) ) : '';

    if ( ! in_array( $environment, array( 'sandbox', 'production' ), true ) ) {
        wp_send_json_error( array( 'message' => 'Invalid PayJunction environment.' ), 400 );
    }

    if ( $operation === 'save' ) {
        $key_value = isset( $_POST['keyValue'] ) ? sanitize_text_field( wp_unslash( $_POST['keyValue'] ) ) : '';
        if ( $key_value === '' ) {
            wp_send_json_error( array( 'message' => 'No publishable key was selected.' ), 400 );
        }

        payjunction_hp_save_publishable_key( $environment, $key_value );
        wp_send_json_success( array( 'message' => 'Publishable key saved.', 'keyValue' => $key_value ) );
    }

    $client = payjunction_hp_get_publishable_key_client( $environment );
    if ( is_wp_error( $client ) ) {
        wp_send_json_error( array( 'message' => $client->get_error_message() ), 400 );
    }

    if ( $operation === 'list' ) {
        $keys = $client->list_publishable_keys();
        if ( is_wp_error( $keys ) ) {
            wp_send_json_error( array( 'message' => $keys->get_error_message() ), 400 );
        }

        wp_send_json_success( array( 'keys' => payjunction_hp_normalize_publishable_keys( $keys ) ) );
    }

    if ( $operation === 'create' ) {
        $key = $client->create_publishable_key();
        if ( is_wp_error( $key ) ) {
            wp_send_json_error( array( 'message' => $key->get_error_message() ), 400 );
        }

        $key_value = sanitize_text_field( $key['keyValue'] );
        payjunction_hp_save_publishable_key( $environment, $key_value );

        wp_send_json_success(
            array(
                'message' => 'Publishable key created and saved.',
                'key'     => array(
                    'keyValue' => $key_value,
                    'created'  => isset( $key['created'] ) ? sanitize_text_field( $key['created'] ) : '',
                ),
            )
        );
    }

    wp_send_json_error( array( 'message' => 'Invalid publishable key operation.' ), 400 );
}

function payjunction_hp_get_publishable_key_client( $environment ) {
    $settings = get_option( 'woocommerce_payjunction_hp_gateway_settings', array() );
    $sandbox  = $environment === 'sandbox';
    $login    = $sandbox ? ( $settings['sb_apilogin'] ?? '' ) : ( $settings['apilogin'] ?? '' );
    $password = $sandbox ? ( $settings['sb_apipassword'] ?? '' ) : ( $settings['apipassword'] ?? '' );

    if ( $login === '' || $password === '' ) {
        $label = $sandbox ? 'sandbox' : 'production';
        return new WP_Error( 'missing_credentials', "Missing PayJunction {$label} API login or password." );
    }

    return new PayJunction_REST( (string) $login, (string) $password, $sandbox, false );
}

function payjunction_hp_save_publishable_key( $environment, $key_value ) {
    $settings = get_option( 'woocommerce_payjunction_hp_gateway_settings', array() );
    $option_key = $environment === 'sandbox' ? 'sb_publishable_key' : 'publishable_key';
    $settings[ $option_key ] = $key_value;
    update_option( 'woocommerce_payjunction_hp_gateway_settings', $settings );
}

function payjunction_hp_normalize_publishable_keys( $keys ) {
    $normalized = array();

    foreach ( $keys as $key ) {
        if ( empty( $key['keyValue'] ) ) {
            continue;
        }

        $normalized[] = array(
            'keyValue' => sanitize_text_field( $key['keyValue'] ),
            'created'  => isset( $key['created'] ) ? sanitize_text_field( $key['created'] ) : '',
        );
    }

    return $normalized;
}
