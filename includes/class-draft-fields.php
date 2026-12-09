<?php
/** Resolves reviewable fields to their current WordPress storage targets. */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class Draft_Fields {
    const IMAGE_TEMPLATE = 'product_image_alt';
    const TEMPLATES = [
        'description'       => 'product_description',
        'short_description' => 'product_short_description',
        'meta_title'        => 'product_seo',
        'meta_description'  => 'product_seo',
        'focus_keyword'     => 'product_seo',
        'image_alt'         => self::IMAGE_TEMPLATE,
    ];
    private const POST_FIELDS = [
        'description'       => 'post_content',
        'short_description' => 'post_excerpt',
    ];

    public static function for_template( $template_id ) {
        return array_keys( self::TEMPLATES, $template_id, true );
    }

    public static function image_ids( $product ) {
        $product_id = $product->get_id();
        $ids = array_unique( array_map( 'intval', array_merge(
            [ get_post_thumbnail_id( $product_id ) ],
            explode( ',', (string) get_post_meta( $product_id, '_product_image_gallery', true ) )
        ) ) );
        return array_values( array_filter( $ids, static function( $id ) {
            return $id > 0 && wp_attachment_is_image( $id ) && 'trash' !== get_post_status( $id );
        } ) );
    }

    public static function targets( $product, array $fields, $attachment_id = null ) {
        $targets = [];
        foreach ( $fields as $field ) {
            $ids = 'image_alt' === $field ? self::image_ids( $product ) : [ null ];
            if ( 'image_alt' === $field && null !== $attachment_id ) {
                $ids = array_intersect( $ids, [ $attachment_id ] );
            }
            foreach ( $ids as $id ) {
                $target = self::target( $product, $field, $id );
                if ( $target ) {
                    $targets[ self::target_key( $field, $id ) ] = $target;
                }
            }
        }
        return $targets;
    }

    public static function target_key( $field, $attachment_id ) {
        return $attachment_id ? $field . ':' . $attachment_id : $field;
    }

    public static function target( $product, $field, $attachment_id ) {
        $key = self::POST_FIELDS[ $field ] ?? null;
        $type = $key ? 'post' : 'meta';
        $object_id = $product->get_id();
        if ( 'image_alt' === $field ) {
            if ( ! in_array( $attachment_id, self::image_ids( $product ), true ) ) {
                return null;
            }
            $key = '_wp_attachment_image_alt';
            $object_id = $attachment_id;
        } elseif ( ! $key ) {
            $key = SEO_Fields::keys()[ $field ] ?? null;
        }
        if ( ! $key ) {
            return null;
        }

        $target = [
            'field'         => $field,
            'attachment_id' => $attachment_id,
            'type'          => $type,
            'object_id'     => $object_id,
            'key'           => $key,
            'live_text'     => self::read( $type, $object_id, $key ),
        ];
        if ( $attachment_id ) {
            $target['image_source'] = (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) . '|'
                . get_post_field( 'post_modified_gmt', $attachment_id, 'raw' );
        }
        $target['hash'] = self::hash( $target, $target['live_text'] );
        return $target;
    }

    public static function hash( array $target, $text ) {
        return hash( 'sha256', implode( '|', [ $target['type'], $target['object_id'], $target['key'], $target['image_source'] ?? '', $text ] ) );
    }

    public static function sanitize( $field, $text ) {
        return isset( self::POST_FIELDS[ $field ] ) ? trim( wp_kses_post( $text ) ) : sanitize_text_field( $text );
    }

    public static function publish( array $target, $text ) {
        $id = $target['object_id'];
        $key = $target['key'];
        if ( 'post' === $target['type'] ) {
            $result = wp_update_post( wp_slash( [ 'ID' => $id, $key => $text ] ), true );
            if ( is_wp_error( $result ) ) {
                return false;
            }
        } else {
            update_post_meta( $id, $key, wp_slash( $text ) );
        }
        return $text === self::read( $target['type'], $id, $key );
    }

    private static function read( $type, $object_id, $key ) {
        return 'post' === $type
            ? (string) get_post_field( $key, $object_id, 'raw' )
            : (string) get_post_meta( $object_id, $key, true );
    }
}
