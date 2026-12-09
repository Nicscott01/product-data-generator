<?php
/** Generates and presents reviewable product drafts. */

namespace ProductDataGenerator;

use ProductDataGenerator\Templates\Product_Image_Alt_Template;

defined( 'ABSPATH' ) || exit;

class Drafts {
    const STATUSES = [ 'pending', 'approved', 'rejected', 'superseded' ];

    public static function product( $product_id ) {
        if ( 'product' !== get_post_type( $product_id ) || 'trash' === get_post_status( $product_id ) ) {
            return false;
        }
        return wc_get_product( $product_id );
    }

    public static function default_fields() {
        return array_merge( [ 'description', 'short_description' ], array_keys( SEO_Fields::keys() ), [ 'image_alt' ] );
    }

    public static function available_templates() {
        return array_unique( array_map( static function( $field ) {
            return Draft_Fields::TEMPLATES[ $field ];
        }, self::default_fields() ) );
    }

    public static function find( array $product_ids, $status ) {
        $drafts = [];
        foreach ( $product_ids as $id ) {
            $product = self::product( $id );
            if ( ! $product ) {
                continue;
            }
            foreach ( array_reverse( Draft_Store::get( $id ) ) as $row ) {
                if ( 'all' === $status || $status === $row['status'] ) {
                    $drafts[] = self::present( $product, $row );
                }
            }
        }
        return $drafts;
    }

    public static function generate_for_template( $product, $template_id, $instruction = '', array $options = [] ) {
        $fields = Draft_Fields::for_template( $template_id );
        if ( ! $fields ) {
            return new \WP_Error( 'pdg_draft_template_unsupported', __( 'This template has no reviewable product fields.', 'product-data-generator' ), [ 'status' => 422 ] );
        }
        return self::generate( $product, $fields, $instruction, $options );
    }

    public static function needs_generation( $product, $template_id, $attachment_id = null ) {
        $targets = Draft_Fields::targets( $product, Draft_Fields::for_template( $template_id ), $attachment_id );
        return (bool) self::missing_or_stale( $targets, Draft_Store::pending( Draft_Store::get( $product->get_id() ) ) );
    }

    private static function missing_or_stale( array $targets, array $pending ) {
        return array_filter( $targets, static function( $target, $key ) use ( $pending ) {
            return ! isset( $pending[ $key ] ) || self::is_stale( $pending[ $key ], $target );
        }, ARRAY_FILTER_USE_BOTH );
    }

    public static function generate( $product, array $fields, $instruction = '', array $options = [] ) {
        $options += [
            'only_needed' => false,
            'attachment_id' => null,
            'source' => 'draft_rest',
            'context' => [],
            'temperature' => null,
            'max_tokens' => 1000,
            'output_format' => 'html',
        ];
        $instruction = sanitize_textarea_field( $instruction );
        $product_id = $product->get_id();
        $pending = Draft_Store::pending( Draft_Store::get( $product_id ) );
        if ( array_diff( $fields, self::default_fields() ) ) {
            return new \WP_Error( 'pdg_draft_field_unavailable', __( 'One of the requested draft fields is unavailable. SEO fields require Rank Math or Yoast.', 'product-data-generator' ), [ 'status' => 422 ] );
        }
        $targets = Draft_Fields::targets( $product, $fields, $options['attachment_id'] );
        if ( $options['only_needed'] ) {
            $targets = self::missing_or_stale( $targets, $pending );
        }

        $groups = [];
        foreach ( $targets as $key => $target ) {
            $template = Draft_Fields::TEMPLATES[ $target['field'] ];
            $groups[ Draft_Fields::target_key( $template, $target['attachment_id'] ) ][ $key ] = $target;
        }

        $generated = [];
        foreach ( $groups as $group ) {
            $result = self::generate_group( $product, $group, $instruction, $options );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            $generated += $result;
        }
        if ( ! $generated ) {
            return [];
        }

        return self::with_product( $product_id, function( $product, $rows ) use ( $product_id, $generated, $pending ) {
            $current = Draft_Store::pending( $rows );
            foreach ( $generated as $key => $row ) {
                if ( ( $pending[ $key ] ?? null ) !== ( $current[ $key ] ?? null ) ) {
                    return new \WP_Error( 'pdg_draft_changed', __( 'The pending draft changed during generation. Refresh before regenerating.', 'product-data-generator' ), [ 'status' => 409 ] );
                }
                if ( isset( $current[ $key ] ) ) {
                    if ( self::awaiting_approval( $product, $current[ $key ] ) ) {
                        return self::approval_retry_error();
                    }
                    $old_id = $current[ $key ]['id'];
                    $rows[ $old_id ]['status'] = 'superseded';
                    $rows[ $old_id ]['updated_at'] = self::now();
                }
                $rows[ $row['id'] ] = $row;
            }
            $saved = Draft_Store::save( $product_id, $rows );
            return is_wp_error( $saved ) ? $saved : self::present_many( $product, $generated );
        } );
    }

    public static function edit( $product_id, $draft_id, $text ) {
        return self::with_product( $product_id, function( $product, $rows ) use ( $product_id, $draft_id, $text ) {
            $selected = self::select( $rows, [ $draft_id ], 'pending' );
            if ( is_wp_error( $selected ) ) {
                return $selected;
            }
            $row = $selected[ $draft_id ];
            if ( self::awaiting_approval( $product, $row ) ) {
                return self::approval_retry_error();
            }
            unset( $row['_publish_hash'] );
            $row['edited_text'] = Draft_Fields::sanitize( $row['field'], $text );
            $row['editor_id'] = get_current_user_id();
            $row['updated_at'] = self::now();
            $rows[ $draft_id ] = $row;
            $saved = Draft_Store::save( $product_id, $rows );
            return is_wp_error( $saved ) ? $saved : [ self::present( $product, $row ) ];
        } );
    }

    public static function review( $product_id, array $draft_ids, $status ) {
        return self::with_product( $product_id, function( $product, $rows ) use ( $product_id, $draft_ids, $status ) {
            $selected = self::select( $rows, $draft_ids, $status );
            if ( is_wp_error( $selected ) ) {
                return $selected;
            }
            if ( 'approved' === $status ) {
                $locks = [];
                foreach ( array_filter( array_column( $selected, 'attachment_id' ) ) as $id ) {
                    $locks[] = 'attachment_' . $id;
                }
                return Draft_Store::locked( $locks, function() use ( $product, $rows, $selected ) {
                    return self::approve( $product, $rows, $selected );
                } );
            }

            foreach ( $selected as $id => $row ) {
                if ( self::awaiting_approval( $product, $row ) ) {
                    return self::approval_retry_error();
                }
                if ( 'pending' === $row['status'] ) {
                    $rows[ $id ] = self::mark_reviewed( $row, 'rejected' );
                }
            }
            $saved = Draft_Store::save( $product_id, $rows );
            return is_wp_error( $saved ) ? $saved : self::present_many( $product, array_intersect_key( $rows, $selected ) );
        } );
    }

    private static function approve( $product, array $rows, array $selected ) {
        $product_id = $product->get_id();
        $targets = [];
        $stale = [];
        foreach ( $selected as $id => $row ) {
            if ( 'approved' === $row['status'] ) {
                continue;
            }
            $target = self::fresh_target( $product, $row );
            if ( self::is_stale( $row, $target ) ) {
                $stale[] = self::present( $product, $row );
                continue;
            }
            $text = Draft_Fields::sanitize( $row['field'], $row['edited_text'] ?? $row['generated_text'] );
            $targets[ $id ] = $text;
            // Remember the intended value before writing live. A retry can
            // finish recording the approval if the previous request stopped after the write.
            $rows[ $id ]['_publish_hash'] = Draft_Fields::hash( $target, $text );
        }
        if ( $stale ) {
            return self::stale_error( $stale );
        }
        $saved = Draft_Store::save( $product_id, $rows );
        if ( is_wp_error( $saved ) ) {
            return $saved;
        }

        foreach ( $targets as $id => $text ) {
            $row = $rows[ $id ];
            $target = self::fresh_target( $product, $row );
            if ( self::is_stale( $row, $target ) ) {
                return self::stale_error( [ self::present( $product, $row ) ] );
            }
            if ( $row['_publish_hash'] !== $target['hash'] && ! Draft_Fields::publish( $target, $text ) ) {
                return new \WP_Error( 'pdg_draft_publish_failed', __( 'Could not publish the selected field.', 'product-data-generator' ), [
                    'status' => 500,
                    'draft_id' => $id,
                ] );
            }
            $rows[ $id ] = self::mark_reviewed( $row, 'approved' );
            $saved = Draft_Store::save( $product_id, $rows );
            if ( is_wp_error( $saved ) ) {
                return $saved;
            }
        }
        return self::present_many( $product, array_intersect_key( $rows, $selected ) );
    }

    private static function with_product( $id, callable $callback ) {
        return Draft_Store::locked( [ 'product_' . $id ], function() use ( $id, $callback ) {
            wp_cache_delete( $id, 'posts' );
            wp_cache_delete( $id, 'post_meta' );
            $product = self::product( $id );
            return $product ? $callback( $product, Draft_Store::get_fresh( $id ) ) : self::product_not_found();
        } );
    }

    private static function fresh_target( $product, array $row ) {
        $id = $row['attachment_id'] ?? $product->get_id();
        wp_cache_delete( $id, 'posts' );
        wp_cache_delete( $id, 'post_meta' );
        if ( $row['attachment_id'] ) {
            wp_cache_delete( $product->get_id(), 'post_meta' );
        }
        return Draft_Fields::target( $product, $row['field'], $row['attachment_id'] );
    }

    private static function select( array $rows, array $ids, $status ) {
        $selected = [];
        foreach ( $ids as $id ) {
            if ( ! isset( $rows[ $id ] ) ) {
                return new \WP_Error( 'pdg_draft_not_found', __( 'Draft not found for this product.', 'product-data-generator' ), [ 'status' => 404 ] );
            }
            $row = $rows[ $id ];
            if ( 'pending' !== $row['status'] && $status !== $row['status'] ) {
                return new \WP_Error( 'pdg_draft_not_pending', __( 'This draft is no longer pending.', 'product-data-generator' ), [
                    'status' => 409,
                    'draft_id' => $id,
                ] );
            }
            $selected[ $id ] = $row;
        }
        return $selected;
    }

    private static function mark_reviewed( array $row, $status ) {
        unset( $row['_publish_hash'] );
        $row['status'] = $status;
        $row['reviewed_by'] = get_current_user_id();
        $row['reviewed_at'] = $row['updated_at'] = self::now();
        return $row;
    }

    private static function is_stale( array $row, ?array $target ) {
        return ! $target || ( $row['live_hash'] !== $target['hash'] && ( $row['_publish_hash'] ?? null ) !== $target['hash'] );
    }

    private static function awaiting_approval( $product, array $row ) {
        if ( empty( $row['_publish_hash'] ) || $row['_publish_hash'] === $row['live_hash'] ) {
            return false;
        }
        $target = self::fresh_target( $product, $row );
        return ( $target['hash'] ?? null ) === $row['_publish_hash'];
    }

    private static function stale_error( array $drafts ) {
        return new \WP_Error( 'pdg_stale_draft', __( 'Live content changed after draft generation. Regenerate the affected fields before approving.', 'product-data-generator' ), [
            'status' => 409,
            'drafts' => $drafts,
        ] );
    }

    private static function approval_retry_error() {
        return new \WP_Error( 'pdg_finish_approval', __( 'A previous approval already wrote this field. Retry approval to finish recording it.', 'product-data-generator' ), [ 'status' => 409 ] );
    }

    private static function generate_group( $product, array $targets, $instruction, array $options ) {
        $first = reset( $targets );
        $template_id = Draft_Fields::TEMPLATES[ $first['field'] ];
        $registered = Template_Registry::get( $template_id );
        if ( ! $registered ) {
            return new \WP_Error( 'template_not_found', __( 'Draft template not found.', 'product-data-generator' ), [ 'status' => 404 ] );
        }

        $context = $options['context'];
        $attachment_id = $first['attachment_id'];
        $image = null;
        if ( $attachment_id ) {
            $image = Product_Image_Alt_Template::image_data( $attachment_id );
            if ( is_wp_error( $image ) ) {
                return $image;
            }
            $context['attachment_id'] = $attachment_id;
        }
        if ( 'product_seo' === $template_id ) {
            $context['pdg_draft_seo_fields'] = array_column( $targets, 'field' );
        }
        $template = clone $registered;
        $template->set_product( $product )->set_context( $context );
        $messages = $template->get_messages();
        if ( '' !== $instruction ) {
            $messages[1]['content'] .= "\n\nStaff instruction: " . $instruction;
        }
        $ai_context = [
            'source' => $options['source'],
            'template_id' => $template_id,
            'product_id' => $product->get_id(),
        ];
        if ( isset( $options['queue_id'] ) ) {
            $ai_context['queue_id'] = $options['queue_id'];
        }
        if ( $attachment_id ) {
            $ai_context['attachment_id'] = $attachment_id;
        }
        $result = AI_Client_Adapter::generate_with_metadata( $messages, $options['temperature'], $options['max_tokens'], $ai_context, $image );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        $text = trim( $result['text'] );
        $values = [];
        if ( 'product_seo' === $template_id ) {
            $json = preg_replace( '/\A```(?:json)?\s*(.*?)\s*```\z/is', '$1', $text );
            $values = json_decode( $json, true );
        } else {
            if ( ! $attachment_id && 'html' === $options['output_format'] ) {
                $text = wpautop( $text );
            } elseif ( 'text' === $options['output_format'] ) {
                $text = wp_strip_all_tags( $text );
            }
            $values[ $first['field'] ] = $text;
        }

        $rows = [];
        $now = self::now();
        foreach ( $targets as $key => $target ) {
            $field = $target['field'];
            $value = $values[ $field ] ?? null;
            $value = is_string( $value ) ? Draft_Fields::sanitize( $field, $value ) : '';
            if ( '' === $value ) {
                return new \WP_Error( 'pdg_empty_draft', __( 'The model did not return content for every requested field. Try generating again.', 'product-data-generator' ), [ 'status' => 502 ] );
            }
            $rows[ $key ] = [
                'id' => wp_generate_uuid4(),
                'product_id' => $product->get_id(),
                'field' => $field,
                'attachment_id' => $target['attachment_id'],
                'status' => 'pending',
                'generated_text' => $value,
                'edited_text' => null,
                'live_hash' => $target['hash'],
                'generated_at' => $now,
                'updated_at' => $now,
                'instruction' => $instruction,
                'provider' => $result['provider'],
                'model' => $result['model'],
                'editor_id' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ];
        }
        return $rows;
    }

    private static function present( $product, array $row ) {
        $target = Draft_Fields::target( $product, $row['field'], $row['attachment_id'] );
        $stale = 'pending' === $row['status'] && self::is_stale( $row, $target );
        unset( $row['_publish_hash'] );
        $live_text = $target['live_text'] ?? null;
        if ( 'post' === ( $target['type'] ?? null ) ) {
            $live_text = wp_kses_post( $live_text );
        }
        return $row + [
            'draft_text' => $row['edited_text'] ?? $row['generated_text'],
            'live_text' => $live_text,
            'stale' => $stale,
        ];
    }

    private static function present_many( $product, array $rows ) {
        return array_values( array_map( function( $row ) use ( $product ) {
            return self::present( $product, $row );
        }, $rows ) );
    }

    public static function product_not_found() {
        return new \WP_Error( 'pdg_product_not_found', __( 'Product not found.', 'product-data-generator' ), [ 'status' => 404 ] );
    }

    private static function now() {
        return gmdate( 'Y-m-d\TH:i:s\Z' );
    }
}
