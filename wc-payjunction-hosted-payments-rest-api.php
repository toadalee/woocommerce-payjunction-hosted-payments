<?php
/**
 * PayJunction REST client wrapper
 *
 * Minimal dependency on WP functions. Uses wp_safe_remote_get/post and standard WP error handling.
 */

defined( 'ABSPATH' ) || exit;

class PayJunction_REST
{
    const PJ_LIVE_APP_KEY = '3028e3b4-08f8-4f68-8393-570d382e2a24';
    const PJ_LABS_APP_KEY = 'a8856bf2-e44b-47dc-8577-4ff74dc9e7af';

    const PJ_LIVE_DOMAIN = 'https://api.payjunction.com';
    const PJ_LABS_DOMAIN = 'https://api.payjunctionlabs.com';

    const PJ_GET = 'GET';
    const PJ_POST = 'POST';

    const CAPTURE_POSTURE = 'CAPTURE';
    const PUBLISHABLE_KEYS_ENDPOINT = '/publishablekeys';

    /** @var string */
    private $apilogin;

    /** @var string */
    private $apipassword;

    /** @var bool */
    private $testmode;

    /** @var bool */
    private $debugging;

    /** @var string */
    private $app_key;

    /** @var string */
    private $base_url;

    /** @var string */
    private $version;

    public function __construct( string $apilogin, string $apipassword, bool $testmode = false, bool $debugging = false )
    {
        require_once __DIR__ . '/wc-payjunction-hosted-payments-tools.php';

        $this->apilogin = $apilogin;
        $this->apipassword = $apipassword;
        $this->testmode = $testmode;
        $this->debugging = $debugging;

        $this->app_key = $this->testmode ? self::PJ_LABS_APP_KEY : self::PJ_LIVE_APP_KEY;
        $this->base_url = $this->testmode ? self::PJ_LABS_DOMAIN : self::PJ_LIVE_DOMAIN;
        $this->version = defined( 'WC_PayJunction_HP::VERSION' ) ? WC_PayJunction_HP::VERSION : 'unknown';
    }

    /**
     * Get a transaction's details. Returns stdClass (decoded JSON) or throws on HTTP/WP error.
     *
     * @throws RuntimeException
     */
    public function get_transaction_details( string $transaction_id )
    {
        $url  = $this->get_api_url( $transaction_id );
        $args = $this->get_args_for_api_request();

        $response = $this->request_with_rate_limit( self::PJ_GET, $url, $args );
        $this->throw_exception_on_error( $response );

        $body = wp_remote_retrieve_body( $response );
        $decoded = json_decode( $body );

        if ( $this->debugging ) {
            PayJunction_Tools::log_debug( "get_transaction_details response for {$transaction_id}: " . substr( $body, 0, 200 ) );
        }

        return $decoded;
    }

    /**
     * Refund a transaction via PayJunction API.
     * Returns response body object on success or WP_Error on failure.
     */
    public function refund_transaction( string $transaction_id, float $amount, string $notes )
    {
        try {
            $url  = $this->get_api_url();
            $args = $this->get_args_for_api_request();
            $args['body'] = self::get_refund_options( $transaction_id, $amount, $notes );

            $response = $this->request_with_rate_limit( self::PJ_POST, $url, $args );
            $this->throw_exception_on_error( $response );

            return $this->is_captured_refund( $response );
        } catch ( Throwable $e ) {
            PayJunction_Tools::log_error( 'Refund failed: ' . $e->getMessage() );
            return new WP_Error( 'error', 'Refund failed: ' . $e->getMessage() );
        }
    }

    /**
     * Charge a single-use token created by PayJunction's JavaScript SDK.
     */
    public function charge_tokenized_transaction( array $transaction_options )
    {
        try {
            $url  = $this->get_api_url();
            $args = $this->get_args_for_api_request();
            $args['body'] = $transaction_options;

            $response = $this->request_with_rate_limit( self::PJ_POST, $url, $args );
            $this->throw_exception_on_error( $response );

            return json_decode( wp_remote_retrieve_body( $response ) );
        } catch ( Throwable $e ) {
            PayJunction_Tools::log_error( 'Tokenized transaction failed: ' . $e->getMessage() );
            return new WP_Error( 'error', 'Tokenized transaction failed: ' . $e->getMessage() );
        }
    }

    /**
     * List existing publishable keys for JavaScript Tokenization.
     */
    public function list_publishable_keys()
    {
        try {
            $response = $this->request_with_rate_limit(
                self::PJ_GET,
                $this->get_api_endpoint_url( self::PUBLISHABLE_KEYS_ENDPOINT ),
                $this->get_args_for_api_request()
            );
            $this->throw_exception_on_error( $response );

            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            return is_array( $body ) && isset( $body['results'] ) && is_array( $body['results'] )
                ? $body['results']
                : array();
        } catch ( Throwable $e ) {
            PayJunction_Tools::log_error( 'Publishable key lookup failed: ' . $e->getMessage() );
            return new WP_Error( 'error', 'Publishable key lookup failed: ' . $e->getMessage() );
        }
    }

    /**
     * Create a reusable publishable key for JavaScript Tokenization.
     */
    public function create_publishable_key()
    {
        try {
            $response = $this->request_with_rate_limit(
                self::PJ_POST,
                $this->get_api_endpoint_url( self::PUBLISHABLE_KEYS_ENDPOINT ),
                $this->get_args_for_api_request()
            );
            $this->throw_exception_on_error( $response );

            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( ! is_array( $body ) || empty( $body['keyValue'] ) ) {
                return new WP_Error( 'error', 'PayJunction did not return a publishable key.' );
            }

            return $body;
        } catch ( Throwable $e ) {
            PayJunction_Tools::log_error( 'Publishable key creation failed: ' . $e->getMessage() );
            return new WP_Error( 'error', 'Publishable key creation failed: ' . $e->getMessage() );
        }
    }

    /**
     * Centralized request loop with simple 429/backoff handling.
     *
     * @throws RuntimeException when retries exhausted
     */
    private function request_with_rate_limit( string $method, string $url, array $args )
    {
        $attempts = 0;

        while ( true ) {
            $response = ( $method === self::PJ_GET ) ? wp_safe_remote_get( $url, $args ) : wp_safe_remote_post( $url, $args );

            $status = wp_remote_retrieve_response_code( $response );

            if ( $status !== 429 ) {
                return $response;
            }

            $attempts++;
            if ( $attempts >= 5 ) {
                $body = wp_remote_retrieve_body( $response );
                throw new RuntimeException( "Could not resolve rate limiting after 5 attempts. Last response: {$body}" );
            }

            PayJunction_Tools::log_error( 'Rate limiting detected, retrying (' . $attempts . ')' );
            usleep( 100000 ); // 100ms backoff then retry
        }
    }

    /**
     * Build headers for API requests.
     */
    private function get_headers_for_api_request(): array
    {
        return [
            'X-PJ-Application-Key' => $this->app_key,
            'Authorization'        => $this->get_basic_authorization(),
            'User-Agent'           => 'WC-PJ-HP ' . $this->version,
            'Accept'               => 'application/json',
        ];
    }

    private function get_basic_authorization(): string
    {
        return 'Basic ' . base64_encode( $this->apilogin . ':' . $this->apipassword );
    }

    private static function get_refund_options( string $transaction_id, float $amount, string $notes ): array
    {
        $refund_options = [
            'action' => 'REFUND',
            'transactionId' => $transaction_id,
        ];

        if ( $notes !== '' ) {
            $refund_options['note'] = $notes;
        }

        return array_merge( self::get_refund_amounts_array( $amount ), $refund_options );
    }

    private static function get_refund_amounts_array( float $amount ): array
    {
        return [
            'amountBase'     => $amount,
            'amountTip'      => 0,
            'amountTax'      => 0,
            'amountSurcharge'=> 0,
            'amountShipping' => 0,
        ];
    }

    private function get_args_for_api_request(): array
    {
        return [ 'headers' => $this->get_headers_for_api_request() ];
    }

    private function get_api_url( $transaction_id = null ): string
    {
        return rtrim( $this->base_url, '/' ) . '/transactions' . ( $transaction_id ? "/{$transaction_id}/" : '' );
    }

    private function get_api_endpoint_url( $path )
    {
        return rtrim( $this->base_url, '/' ) . '/' . ltrim( $path, '/' );
    }

    /**
     * Inspect response and throw RuntimeException on WP_Error or HTTP status >= 400.
     *
     * @throws RuntimeException
     */
    private function throw_exception_on_error( $response )
    {
        if ( is_wp_error( $response ) ) {
            throw new RuntimeException( 'WP_Error: ' . $response->get_error_message() );
        }

        $status = wp_remote_retrieve_response_code( $response );
        if ( $status >= 400 ) {
            $body = wp_remote_retrieve_body( $response );
            throw new RuntimeException( "HTTP {$status}: {$body}" );
        }
    }

    /**
     * Parse refund response; return object on success, WP_Error on failure.
     */
    private function is_captured_refund( $response )
    {
        $body = json_decode( wp_remote_retrieve_body( $response ) );

        if ( isset( $body->status ) && $body->status === self::CAPTURE_POSTURE ) {
            return $body;
        }

        $msg = $body->response->message ?? 'Unknown error';
        $status = $body->status ?? 'unknown';
        return new WP_Error( 'error', "Refund was not captured. posture={$status}, message={$msg}" );
    }
}
