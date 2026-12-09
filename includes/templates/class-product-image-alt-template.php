<?php
/** Generates descriptive alt text for one product attachment at a time. */

namespace ProductDataGenerator\Templates;

use ProductDataGenerator\Draft_Fields;
use ProductDataGenerator\Template;

defined( 'ABSPATH' ) || exit;

class Product_Image_Alt_Template extends Template {
    public function __construct() {
        parent::__construct(
            Draft_Fields::IMAGE_TEMPLATE,
            __( 'Product Image Alt Text', 'product-data-generator' ),
            __( 'Draft accessible alt text for the featured and gallery images.', 'product-data-generator' )
        );
    }

    protected function aggregate_product_data() {
        $attachment_id = $this->context['attachment_id'] ?? 0;
        return [
            'name' => $this->product ? $this->product->get_name() : '',
            'existing_alt' => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
        ];
    }

    protected function build_system_prompt() {
        return 'Write a short, factual alt text for a WooCommerce product image. Describe the visible subject and details that distinguish this view. Use the supplied image as evidence. Avoid guessing at materials, origins or details, keyword stuffing, and phrases such as "image of". Return only the plain-text alt text.';
    }

    protected function build_user_prompt() {
        $data = $this->aggregate_product_data();
        return "Describe the attached image.\nProduct: {$data['name']}\nCurrent alt text for reference: {$data['existing_alt']}";
    }

    /** Read a bounded local image from the WordPress uploads directory. */
    public static function image_data( $attachment_id ) {
        $uploads = wp_get_upload_dir();
        $base = realpath( $uploads['basedir'] );
        $original = get_attached_file( $attachment_id, true );
        if ( $base && $original ) {
            $medium = image_get_intermediate_size( $attachment_id, 'medium_large' );
            $paths = $medium ? [ dirname( $original ) . '/' . wp_basename( $medium['file'] ), $original ] : [ $original ];
            foreach ( $paths as $path ) {
                $file = realpath( $path );
                if ( ! $file || 0 !== strpos( $file, $base . DIRECTORY_SEPARATOR ) || ! is_file( $file ) || ! is_readable( $file ) || filesize( $file ) > 4 * MB_IN_BYTES ) {
                    continue;
                }
                $mime = wp_get_image_mime( $file );
                if ( in_array( $mime, [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ], true ) ) {
                    $bytes = file_get_contents( $file, false, null, 0, 4 * MB_IN_BYTES + 1 );
                    if ( false !== $bytes && strlen( $bytes ) <= 4 * MB_IN_BYTES ) {
                        return 'data:' . $mime . ';base64,' . base64_encode( $bytes );
                    }
                }
            }
        }
        return new \WP_Error( 'pdg_image_unavailable', __( 'Alt text generation requires a local JPEG, PNG, WebP, or GIF image no larger than 4 MB.', 'product-data-generator' ), [
            'status' => 422,
            'attachment_id' => $attachment_id,
        ] );
    }
}
