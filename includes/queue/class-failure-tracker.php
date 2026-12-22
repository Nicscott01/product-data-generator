<?php
/**
 * Per-product, per-template record of failed queue work.
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator\Queue;

defined( 'ABSPATH' ) || exit;

class Failure_Tracker {

    /** One meta key per template, so concurrent workers never overwrite each other. */
    const RECORD_PREFIX = '_pdg_failure_';
    /** Present while any template of the product is set aside. */
    const FLAG = '_pdg_needs_attention';
    const MAX_ATTEMPTS = 3;

    public static function init() {
        add_action( 'product_data_generator_clear_failures', [ __CLASS__, 'clear' ] );
        // Fires only when staff save the product on its edit screen.
        add_action( 'woocommerce_process_product_meta', [ __CLASS__, 'clear' ] );
    }

    /**
     * Count one failed try per queue run and return its original message.
     *
     * @param int    $product_id Product ID.
     * @param string $template_id Template or draft target ID.
     * @param string $run_token Queue run token.
     * @param string $message Failure message.
     * @param bool   $do_not_retry Set aside now.
     */
    public static function record( $product_id, $template_id, $run_token, $message, $do_not_retry = false ) {
        if ( ! get_post( $product_id ) ) {
            return $message;
        }

        $record = self::get( $product_id, $template_id );
        if ( isset( $record['run_messages'][ $run_token ] ) ) {
            // The worker may have stopped after writing the record but before setting the flag.
            if ( $record['set_aside'] && ! metadata_exists( 'post', $product_id, self::FLAG ) ) {
                update_post_meta( $product_id, self::FLAG, time() );
            }
            return $record['run_messages'][ $run_token ];
        }

        $attempts = ( $record ? $record['attempts'] : 0 ) + 1;
        $set_aside = $do_not_retry || $attempts >= self::MAX_ATTEMPTS;
        $run_messages = $record['run_messages'] ?? [];
        $run_messages[ $run_token ] = (string) $message;

        update_post_meta( $product_id, self::RECORD_PREFIX . $template_id, wp_slash( [
            'attempts'     => $attempts,
            'retry_after'  => $set_aside ? 0 : time() + ( 1 === $attempts ? HOUR_IN_SECONDS : DAY_IN_SECONDS ),
            'set_aside'    => $set_aside,
            'reason'       => $do_not_retry ? 'no_match' : 'attempts',
            'message'      => (string) $message,
            'run_messages' => $run_messages,
        ] ) );

        if ( $set_aside ) {
            update_post_meta( $product_id, self::FLAG, time() );
        }
        return $message;
    }

    public static function was_recorded_in_run( $product_id, $template_id, $run_token ) {
        $record = self::get( $product_id, $template_id );
        return isset( $record['run_messages'][ $run_token ] );
    }

    /** Whether this work is set aside or still waiting for its next try. */
    public static function is_blocked( $product_id, $template_id ) {
        $record = self::get( $product_id, $template_id );
        return $record && ( $record['set_aside'] || $record['retry_after'] > time() );
    }

    /** Whether any of these templates has failed and not yet succeeded. */
    public static function has_failures( $product_id, array $template_ids ) {
        foreach ( array_keys( self::records( $product_id ) ) as $work_id ) {
            // Draft image work is recorded as "template:attachment".
            if ( in_array( explode( ':', $work_id )[0], $template_ids, true ) ) {
                return true;
            }
        }
        return false;
    }

    public static function succeeded( $product_id, $template_id ) {
        if ( ! self::get( $product_id, $template_id ) ) {
            return;
        }

        delete_post_meta( $product_id, self::RECORD_PREFIX . $template_id );
        if ( ! self::reasons( $product_id ) ) {
            delete_post_meta( $product_id, self::FLAG );
        }
    }

    /** Forget every failure, so the queue tries the product again. */
    public static function clear( $product_id ) {
        foreach ( array_keys( self::records( $product_id ) ) as $template_id ) {
            delete_post_meta( $product_id, self::RECORD_PREFIX . $template_id );
        }
        delete_post_meta( $product_id, self::FLAG );
    }

    /**
     * Plain reasons a product is set aside.
     *
     * @return string[] Unique reasons; empty when nothing is set aside.
     */
    public static function reasons( $product_id ) {
        $reasons = [];
        foreach ( self::records( $product_id ) as $record ) {
            if ( empty( $record['set_aside'] ) ) {
                continue;
            }
            $reasons[] = 'no_match' === $record['reason']
                ? __( 'No matching book found', 'product-data-generator' )
                /* translators: 1: number of tries, 2: last error message */
                : sprintf( __( 'Failed %1$d times: %2$s', 'product-data-generator' ), $record['attempts'], $record['message'] );
        }
        return array_values( array_unique( $reasons ) );
    }

    private static function get( $product_id, $template_id ) {
        $record = get_post_meta( $product_id, self::RECORD_PREFIX . $template_id, true );
        return is_array( $record ) ? $record : null;
    }

    private static function records( $product_id ) {
        $records = [];
        foreach ( (array) get_post_meta( $product_id ) as $key => $values ) {
            if ( 0 === strpos( $key, self::RECORD_PREFIX ) ) {
                $records[ substr( $key, strlen( self::RECORD_PREFIX ) ) ] = maybe_unserialize( $values[0] );
            }
        }
        return $records;
    }
}
