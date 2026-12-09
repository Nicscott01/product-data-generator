<?php
/** Maps SEO fields to the active plugin's product metadata. */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class SEO_Fields {
    public static function keys() {
        if ( defined( 'RANK_MATH_VERSION' ) ) {
            return [
                'meta_title'       => 'rank_math_title',
                'meta_description' => 'rank_math_description',
                'focus_keyword'    => 'rank_math_focus_keyword',
            ];
        }

        if ( class_exists( 'WPSEO_Meta' ) ) {
            return [
                'meta_title'       => '_yoast_wpseo_title',
                'meta_description' => '_yoast_wpseo_metadesc',
                'focus_keyword'    => '_yoast_wpseo_focuskw',
            ];
        }

        return [];
    }

    public static function read( $product_id ) {
        $values = [];
        foreach ( self::keys() as $field => $key ) {
            $values[ $field ] = (string) get_post_meta( $product_id, $key, true );
        }
        return $values;
    }
}
