<?php
/**
 * Callback / Relay handler for PayJunction Hosted Payments
 */

defined( 'ABSPATH' ) || exit;

class WC_Gateway_PayJunction_Response
{
    private string $version;
    private string $apilogin;
    private string $apipassword;
    private string $sandbox_apilogin;
    private string $sandbox_apipassword;
    private bool $pjlabs;
    private string $customerror;
    private bool $debugging;

    /**
     * Constructor.
     *
     * $pjlabs indicates sandbox/test environment.
     */
    public function __construct(
        string $apilogin,
        string $apipassword,
        string $customerror,
        bool $pjlabs = false,
        string $sandbox_apilogin = '',
        string $sandbox_apipassword = '',
        bool $debugging = false
    ) {
        $this->version = defined( 'WC_PayJunction_HP::VERSION' ) ? WC_PayJunction_HP::VERSION : 'unknown';
        $this->apilogin = $apilogin;
        $this->apipassword = $apipassword;
        $this->sandbox_apilogin = $sandbox_apilogin;
        $this->sandbox_apipassword = $sandbox_apipassword;
        $this->pjlabs = $pjlabs;
        $this->customerror = $customerror;
        $this->debugging = $debugging;

        // Hook into WC API endpoint immediately.
        add_action( 'woocommerce_api_' . strtolower( get_class( $this ) ), [ $this, 'process_response' ] );
    }

    /**
     * Main callback entry point. Validates payload, verifies amount via API,
     * marks order paid and redirects to thank-you page.
     */
    public function process_response(): void
    {
        try {
            // Accept POST primarily, fallback to GET. Use wp_unslash to undo WP slashing.
            $raw = ! empty( $_POST ) ? wp_unslash( $_POST ) : wp_unslash( $_GET );

            if ( $this->debugging ) {
                PayJunction_Tools::log_debug( 'Callback hit. Payload: ' . wc_print_r( $this->redact_payload( $raw ), true ) );
            }

            $transactionId = $this->extract_int( $raw, 'qs_tracking_code' );
            $orderId = $this->extract_int( $raw, 'wcOrderId' );

            if ( $transactionId === null || $orderId === null ) {
                throw new RuntimeException( 'Missing required callback parameters (qs_tracking_code or wcOrderId).' );
            }

            $order = wc_get_order( $orderId );
            if ( ! $order ) {
                throw new RuntimeException( "Order not found: #{$orderId}" );
            }

            // Verify amount via PayJunction API
            $order_total = (float) $order->get_total();
            if ( ! $this->verify_amount_via_api( (string) $transactionId, $order_total ) ) {
                $api_amount = $this->get_transaction_amount_via_api( (string) $transactionId );
                throw new RuntimeException( "Amount mismatch. WC={$order_total}, PJ={$api_amount}" );
            }

            $order->payment_complete( (string) $transactionId );

            // WP redirect to order received url
            wp_redirect( $order->get_checkout_order_received_url() );
            exit;
        } catch ( Throwable $e ) {
            PayJunction_Tools::log_error( 'Callback error: ' . $e->getMessage() );
            // Use wp_die to show generic error to the user and return 500.
            wp_die( esc_html( $this->customerror ), 'Error on Checkout', [ 'response' => 500 ] );
        }
    }

    /**
     * Helper: extract int parameter from payload or return null.
     *
     * @param array|string[] $payload
     * @param string         $key
     * @return int|null
     */
    private function extract_int( $payload, string $key ): ?int
    {
        if ( ! isset( $payload[ $key ] ) ) {
            return null;
        }
        $val = filter_var( $payload[ $key ], FILTER_VALIDATE_INT );
        return $val === false ? null : (int) $val;
    }

    /**
     * Keep logs useful without retaining fields that may contain payment details.
     */
    private function redact_payload( array $payload ): array
    {
        $redacted_keys = array(
            'accountNumber',
            'billingAccountNumber',
            'cardNumber',
            'cvv',
            'exp',
            'expiration',
            'password',
        );

        foreach ( $redacted_keys as $key ) {
            if ( isset( $payload[ $key ] ) ) {
                $payload[ $key ] = '[redacted]';
            }
        }

        return $payload;
    }

    /**
     * Create and return a PayJunction_REST client for the configured environment.
     */
    private function client(): PayJunction_REST
    {
        return $this->pjlabs
            ? new PayJunction_REST( $this->sandbox_apilogin, $this->sandbox_apipassword, true, $this->debugging )
            : new PayJunction_REST( $this->apilogin, $this->apipassword, false, $this->debugging );
    }

    /**
     * Retrieve transaction amount from the API. Returns 0.0 on parse problems.
     */
    private function get_transaction_amount_via_api( string $transactionId ): float
    {
        $details = $this->client()->get_transaction_details( $transactionId );

        // defensive: expected shape { amountTotal: <number> }
        if ( isset( $details->amountTotal ) ) {
            return (float)$details->amountTotal - (float)($details->amountSurcharge ?? 0);
        }

        PayJunction_Tools::log_error( "Unable to parse transaction details for {$transactionId}" );
        return 0.0;
    }

    /**
     * Compare API amount with WC amount (two-decimal equality).
     */
    private function verify_amount_via_api( string $transactionId, float $amount ): bool
    {
        $api_amount = $this->get_transaction_amount_via_api( $transactionId );

        if ( $this->debugging ) {
            PayJunction_Tools::log_debug( "Validating amounts: WC={$amount} vs PJ={$api_amount}" );
        }

        return number_format( $amount, 2, '.', '' ) === number_format( $api_amount, 2, '.', '' );
    }
}
