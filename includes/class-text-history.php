<?php
/**
 * What a queue run changed, per product, so it can be undone.
 *
 * One option per queue, run and product, outside product data like drafts. Each product lists its
 * own records, and the queue lists the runs that have any.
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class Text_History {
    const OPTION_PREFIX = 'pdg-history-';
    const RECORDS_META = '_pdg_history';
    const CLEANUP_HOOK = 'pdg_history_cleanup';
    const CLEANUP_GROUP = 'pdg_history';
    const CLEANUP_CURSOR = 'pdg_history_cursor';

    public static function init() {
        add_action( 'before_delete_post', [ __CLASS__, 'delete_for_product' ], 10, 2 );
        add_action( 'deleted_post', [ __CLASS__, 'delete_for_queue' ], 10, 2 );
        add_action( self::CLEANUP_HOOK, [ __CLASS__, 'clean_up' ] );
        add_action( 'admin_init', [ __CLASS__, 'schedule_cleanup' ] );
    }

    /** Every history option of one run starts with this; the product ID completes it. */
    public static function run_key( $queue_id, $run_token ) {
        return self::OPTION_PREFIX . (int) $queue_id . '-' . $run_token . '-';
    }

    /** Runs of a queue that recorded history: run token => start time. */
    public static function runs( $queue_id ) {
        return self::queue_list( $queue_id, '_pdg_runs' );
    }

    /** Undo reports of a queue: run token => counts and products left. A run listed here takes no more writes. */
    public static function reports( $queue_id ) {
        return self::queue_list( $queue_id, '_pdg_undone' );
    }

    public static function is_undone( $queue_id, $run_token ) {
        return isset( self::reports( $queue_id )[ $run_token ] );
    }

    /** Days a run's history is kept. */
    public static function days() {
        return max( 1, (int) apply_filters( 'product_data_generator_history_days', 30 ) );
    }

    /**
     * Record a field before it is written. Call under the product lock.
     *
     * @param array  $before Stored value and whether it existed.
     * @param string $new    The value about to be written.
     * @return array|\WP_Error The record as it was, for forget(). On error the field must not be written.
     */
    public static function before_write( $run_key, $product_id, $template_id, $field, array $before, $new ) {
        if ( ! preg_match( '/^' . self::OPTION_PREFIX . '(\d+)-(\w*)-$/', $run_key, $match ) ) {
            return self::not_recorded();
        }
        list( , $queue_id, $token ) = $match;
        return self::in_run( $queue_id, $token, static function() use ( $run_key, $queue_id, $token, $product_id, $template_id, $field, $before, $new ) {
            if ( self::is_undone( $queue_id, $token ) ) {
                return new \WP_Error( 'pdg_run_undone', __( 'This run was undone.', 'product-data-generator' ) );
            }
            $name = $run_key . $product_id;
            $prior = self::record( $name );
            $record = $prior;
            $entry = $record['fields'][ $field ] ?? null;
            // A second write in one run keeps the text from before the run, unless someone edited in between.
            if ( ! $entry || $entry['written'] !== $before['value'] ) {
                $entry = [ 'previous' => $before['value'], 'existed' => $before['exists'], 'template' => $template_id ];
            }
            $entry['written'] = $new;
            $record['fields'][ $field ] = $entry;
            if ( ! isset( $record['templates'] ) || ! array_key_exists( $template_id, $record['templates'] ) ) {
                $generations = get_post_meta( $product_id, '_pdg_generations', true );
                $record['templates'][ $template_id ] = is_array( $generations ) ? ( $generations[ $template_id ] ?? null ) : null;
            }

            $runs = self::runs( $queue_id );
            if ( ! isset( $runs[ $token ] ) ) {
                $runs[ $token ] = current_time( 'timestamp' );
                update_post_meta( $queue_id, '_pdg_runs', $runs );
                if ( ! isset( self::runs( $queue_id )[ $token ] ) ) {
                    return self::not_recorded();
                }
            }
            if ( ! in_array( $name, get_post_meta( $product_id, self::RECORDS_META ), true ) && ! add_post_meta( $product_id, self::RECORDS_META, $name ) ) {
                return self::not_recorded();
            }
            return self::store( $name, $record ) ? $prior : self::not_recorded();
        } );
    }

    /** Nothing was written after all: put the record back as before_write() found it. */
    public static function forget( $run_key, $product_id, array $prior ) {
        if ( $prior ) {
            self::store( $run_key . $product_id, $prior );
        } else {
            self::delete( $run_key . $product_id, $product_id );
        }
    }

    /** The field changed before the run could write it. Undo leaves it alone and names it. */
    public static function mark_kept( $run_key, $product_id, $field ) {
        $record = self::record( $run_key . $product_id );
        $record['fields'][ $field ]['kept'] = true;
        return self::store( $run_key . $product_id, $record );
    }

    /** Something else adjusted the value while it was saved: Undo must compare with what is stored. */
    public static function written( $run_key, $product_id, $field, $value ) {
        $record = self::record( $run_key . $product_id );
        $record['fields'][ $field ]['written'] = $value;
        return self::store( $run_key . $product_id, $record );
    }

    /** Number of products a run has history for, counted only up to $max. */
    public static function changed_products( $queue_id, $run_token, $max = 500 ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM (SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT %d) AS pdg_records",
            $wpdb->esc_like( self::run_key( $queue_id, $run_token ) ) . '%', $max
        ) );
    }

    /**
     * Restore each field whose stored value is still what the run wrote.
     *
     * @param int    $limit Products to handle now.
     * @param string $after Where the previous batch stopped.
     * @return array|\WP_Error Fields restored now; fields left, failed, denied and stored twice; products
     *                         busy in any batch of this pass; and where to continue, or ''.
     */
    public static function undo( $queue_id, $run_token, $limit = 50, $after = '' ) {
        if ( 'pdg_processing' === get_post_status( $queue_id ) ) {
            return new \WP_Error( 'pdg_undo_busy', __( 'Wait for the queue to finish, or pause it, before undoing.', 'product-data-generator' ) );
        }

        // Closing the run first means every write it can still make already has a record.
        $closed = self::in_run( $queue_id, $run_token, static function() use ( $queue_id, $run_token, $after ) {
            $reports = self::reports( $queue_id );
            $report = $reports[ $run_token ] ?? [ 'restored' => 0, 'left' => [] ];
            if ( '' === $after ) {
                $report['failed'] = $report['denied'] = $report['duplicate'] = [];
                $report['busy'] = 0;
            }
            $report['unfinished'] = true; // Until no record of the run is left.
            $reports[ $run_token ] = $report;
            update_post_meta( $queue_id, '_pdg_undone', wp_slash( $reports ) );
            return self::is_undone( $queue_id, $run_token ) ? true : self::not_recorded();
        } );
        if ( is_wp_error( $closed ) ) {
            return $closed;
        }
        // Checked after closing: a worker is marked running before its own last check, so there is no gap.
        if ( self::worker_running( $queue_id ) ) {
            return new \WP_Error( 'pdg_run_finishing', __( 'This run is still finishing a product. Try again in a minute.', 'product-data-generator' ) );
        }

        $run_key = self::run_key( $queue_id, $run_token );
        $names = self::names( $run_key, $limit + 1, $after );
        $more = count( $names ) > $limit;
        $names = array_slice( $names, 0, $limit );
        $result = [ 'restored' => 0, 'left' => [], 'failed' => [], 'denied' => [], 'duplicate' => [], 'busy' => 0, 'next' => '' ];

        foreach ( $names as $name ) {
            $product_id = (int) substr( $name, strlen( $run_key ) );
            $done = Auto_Save_Handler::locked( $product_id, static function() use ( $name, $product_id ) {
                return self::undo_product( $name, $product_id );
            } );
            if ( is_wp_error( $done ) ) {
                ++$result['busy']; // The record stays, so Undo can be run again.
                continue;
            }
            $result['restored'] += $done['restored'];
            foreach ( [ 'left', 'failed', 'denied', 'duplicate' ] as $list ) {
                $result[ $list ] = array_merge( $result[ $list ], $done[ $list ] );
            }
        }
        if ( $more ) {
            $result['next'] = substr( end( $names ), strlen( $run_key ) );
        }

        $reports = self::reports( $queue_id );
        $report = $reports[ $run_token ];
        $report['restored'] += $result['restored'];
        foreach ( [ 'left', 'failed', 'denied', 'duplicate' ] as $list ) {
            $report[ $list ] = array_merge( $report[ $list ] ?? [], $result[ $list ] );
        }
        $report['busy'] = $result['busy'] = ( $report['busy'] ?? 0 ) + $result['busy'];
        if ( '' === $result['next'] && ! self::changed_products( $queue_id, $run_token, 1 ) ) {
            unset( $report['unfinished'] );
        }
        $reports[ $run_token ] = $report;
        update_post_meta( $queue_id, '_pdg_undone', wp_slash( $reports ) );
        return $result;
    }

    /** A product action the scheduler still counts as running; one past its failure period is dead. */
    private static function worker_running( $queue_id ) {
        $period = (int) apply_filters( 'action_scheduler_failure_period', 5 * MINUTE_IN_SECONDS );
        return (bool) as_get_scheduled_actions( [
            'hook'             => Queue\Queue_Processor::HOOK_PROCESS_PRODUCT,
            'group'            => 'pdg_queue_' . (int) $queue_id,
            'status'           => 'in-progress',
            'modified'         => as_get_datetime_object( time() - $period ),
            'modified_compare' => '>',
            'per_page'         => 1,
        ], 'ids' );
    }

    private static function undo_product( $name, $product_id ) {
        $record = self::record( $name );
        $result = [ 'restored' => 0, 'left' => [], 'failed' => [], 'denied' => [], 'duplicate' => [] ];
        $product = get_post( $product_id );
        if ( ! $product ) {
            self::delete( $name, $product_id );
            return $result;
        }
        $allowed = current_user_can( 'edit_post', $product_id );
        $restored = [];
        $untouched = $record['untouched'] ?? [];

        foreach ( $record['fields'] ?? [] as $field => $entry ) {
            $item = [ 'product_id' => $product_id, 'name' => $product->post_title, 'field' => Product_Fields::label( $field ) ];
            if ( ! $allowed ) {
                $result['denied'][] = $item;
                continue;
            }
            $live = Product_Fields::read( $product_id, $field );
            $outcome = 'changed';
            if ( Product_Fields::is_stored_twice( $product_id, $field ) ) {
                $untouched[] = $entry['template'];
                $result['duplicate'][] = $item;
                continue; // Which row to restore cannot be known. Keep the record.
            }
            if ( empty( $entry['kept'] ) ) {
                // For SEO fields, absent and present but empty are different states.
                if ( $live['value'] === $entry['previous'] && ( in_array( $field, Product_Fields::COLUMNS, true ) || $live['exists'] === $entry['existed'] ) ) {
                    unset( $record['fields'][ $field ] ); // Already reads as before.
                    continue;
                }
                if ( $live['value'] === $entry['written'] ) {
                    $outcome = Product_Fields::swap( $product_id, $field, $live, $entry['previous'], ! $entry['existed'] );
                }
            }
            if ( 'written' === $outcome ) {
                ++$result['restored'];
                $restored[] = $entry['template'];
                if ( in_array( $field, Product_Fields::COLUMNS, true ) ) {
                    do_action( 'woocommerce_update_product', $product_id, wc_get_product( $product_id ) );
                }
            } else {
                $untouched[] = $entry['template'];
                $result[ 'failed' === $outcome ? 'failed' : 'left' ][] = $item;
                if ( 'failed' === $outcome ) {
                    continue; // Keep the record so Undo can try again.
                }
            }
            unset( $record['fields'][ $field ] );
        }

        // An undone template can be generated again, once none of its fields is still to restore.
        foreach ( $record['fields'] ?? [] as $entry ) {
            $untouched[] = $entry['template'];
        }
        $generations = get_post_meta( $product_id, '_pdg_generations', true );
        if ( $allowed && is_array( $generations ) ) {
            foreach ( array_diff( array_unique( $restored ), $untouched ) as $template_id ) {
                if ( isset( $record['templates'][ $template_id ] ) ) {
                    $generations[ $template_id ] = $record['templates'][ $template_id ];
                } else {
                    unset( $generations[ $template_id ] );
                }
            }
            update_post_meta( $product_id, '_pdg_generations', $generations );
        }

        if ( empty( $record['fields'] ) ) {
            self::delete( $name, $product_id );
        } elseif ( $allowed ) {
            $record['untouched'] = array_values( array_unique( $untouched ) );
            self::store( $name, $record );
        }
        return $result;
    }

    /**
     * Remove expired history a batch at a time, never from a run that is active or has an unfinished
     * Undo. Each pass looks at a few queues and runs, and the next continues where it stopped.
     */
    public static function clean_up( $limit = 100, $max_queues = 10, $max_runs = 50 ) {
        global $wpdb;
        $limit = (int) $limit ?: 100;
        $cutoff = current_time( 'timestamp' ) - self::days() * DAY_IN_SECONDS;
        $cursor = get_option( self::CLEANUP_CURSOR, [] );
        list( $from, $skip ) = is_array( $cursor ) && 2 === count( $cursor ) ? $cursor : [ 0, 0 ];
        $queues = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_pdg_runs' AND post_id >= %d ORDER BY post_id LIMIT %d",
            $from, $max_queues
        ) ) );
        foreach ( $queues as $queue_id ) {
            $kept = $queue_id === (int) $from ? (int) $skip : 0;
            foreach ( array_slice( self::runs( $queue_id ), $kept, null, true ) as $token => $started ) {
                if ( $limit <= 0 || $max_runs-- <= 0 ) {
                    self::continue_later( $queue_id, $kept );
                    return;
                }
                if ( $started >= $cutoff
                    || ( 'pdg_processing' === get_post_status( $queue_id ) && (string) get_post_meta( $queue_id, '_pdg_run_token', true ) === (string) $token ) ) {
                    ++$kept;
                    continue;
                }
                $deleted = self::in_run( $queue_id, $token, static function() use ( $queue_id, $token, $limit ) {
                    $reports = self::reports( $queue_id );
                    if ( ! empty( $reports[ $token ]['unfinished'] ) ) {
                        return [ 0, false ];
                    }
                    $run_key = self::run_key( $queue_id, $token );
                    $names = self::names( $run_key, $limit );
                    foreach ( $names as $name ) {
                        self::delete( $name, (int) substr( $name, strlen( $run_key ) ) );
                    }
                    $done = count( $names ) < $limit;
                    if ( $done ) {
                        $runs = self::runs( $queue_id );
                        unset( $runs[ $token ], $reports[ $token ] );
                        update_post_meta( $queue_id, '_pdg_runs', $runs );
                        update_post_meta( $queue_id, '_pdg_undone', wp_slash( $reports ) );
                    }
                    return [ count( $names ), $done ];
                } );
                list( $count, $removed ) = is_wp_error( $deleted ) ? [ 0, false ] : $deleted;
                $limit -= $count;
                if ( ! $removed ) {
                    ++$kept;
                }
            }
        }
        if ( count( $queues ) === $max_queues ) {
            self::continue_later( end( $queues ) + 1, 0 );
        } else {
            delete_option( self::CLEANUP_CURSOR );
        }
    }

    private static function continue_later( $queue_id, $skip ) {
        update_option( self::CLEANUP_CURSOR, [ $queue_id, $skip ], false );
        as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::CLEANUP_HOOK, [], self::CLEANUP_GROUP );
    }

    public static function unschedule_cleanup() {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::CLEANUP_HOOK );
        }
        delete_option( self::CLEANUP_CURSOR );
    }

    public static function schedule_cleanup() {
        if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::CLEANUP_HOOK, [], self::CLEANUP_GROUP ) ) {
            as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::CLEANUP_HOOK, [], self::CLEANUP_GROUP );
        }
    }

    public static function delete_for_product( $post_id, $post ) {
        if ( 'product' !== $post->post_type ) {
            return;
        }
        foreach ( get_post_meta( $post_id, self::RECORDS_META ) as $name ) {
            // A duplicated product carries the original's list; only its own records go.
            if ( substr( $name, -strlen( '-' . (int) $post_id ) ) === '-' . (int) $post_id ) {
                delete_option( $name );
            }
        }
    }

    public static function delete_for_queue( $post_id, $post ) {
        if ( 'pdg_queue' !== $post->post_type ) {
            return;
        }
        $prefix = self::OPTION_PREFIX . (int) $post_id . '-';
        foreach ( self::names( $prefix, PHP_INT_MAX ) as $name ) {
            self::delete( $name, (int) substr( strrchr( $name, '-' ), 1 ) );
        }
    }

    private static function names( $prefix, $limit, $after = '' ) {
        global $wpdb;
        return $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name LIMIT %d",
            $wpdb->esc_like( $prefix ) . '%', $prefix . $after, $limit
        ) );
    }

    private static function delete( $name, $product_id ) {
        delete_option( $name );
        delete_post_meta( $product_id, self::RECORDS_META, $name );
    }

    /** One run's bookkeeping at a time: recording, closing for Undo and cleaning up. */
    private static function in_run( $queue_id, $token, callable $callback ) {
        return Auto_Save_Handler::locked_key( 'run_' . (int) $queue_id . '_' . $token, $callback );
    }

    private static function queue_list( $queue_id, $key ) {
        wp_cache_delete( (int) $queue_id, 'post_meta' );
        $list = get_post_meta( $queue_id, $key, true );
        return is_array( $list ) ? $list : [];
    }

    private static function record( $name ) {
        // A long-running worker must not act on its cached copy.
        wp_cache_delete( $name, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        $record = get_option( $name, [] );
        return is_array( $record ) ? $record : [];
    }

    private static function store( $name, array $record ) {
        return update_option( $name, $record, false ) || $record === self::record( $name );
    }

    private static function not_recorded() {
        return new \WP_Error( 'pdg_no_history', __( 'Nothing was written: the Undo history could not be saved. Try again.', 'product-data-generator' ) );
    }
}
