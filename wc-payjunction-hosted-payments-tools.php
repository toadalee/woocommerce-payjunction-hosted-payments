<?php
/**
 * Logging utilities for PayJunction WooCommerce Gateway
 */

defined( 'ABSPATH' ) || exit;

class PayJunction_Tools
{
    private const LOG_SOURCE = 'woocommerce-payjunction-hosted-payments';

    /**
     * Write message to WooCommerce logger.
     */
    public static function log_message( string $level, string $message ): void
    {
        if ( ! function_exists( 'wc_get_logger' ) ) {
            error_log( '[PayJunction] ' . $message );
            return;
        }

        $logger = wc_get_logger();

        $context = [
            'source' => self::LOG_SOURCE,
        ];

        $logger->log( $level, $message, $context );
    }

    /**
     * Debug-level log.
     */
    public static function log_debug( string $message ): void
    {
        self::log_message( 'debug', $message );
    }

    /**
     * Error-level log.
     */
    public static function log_error( string $message ): void
    {
        self::log_message( 'error', $message );
    }

    /**
     * Optional ISO8601 timestamp formatter.
     */
    public static function format_message_with_timestamp( string $message ): string
    {
        return gmdate( 'c' ) . ' :: ' . $message;
    }
}