<?php
/**
 * Registers the Region Map block. The block is dynamic: it renders through
 * the shortcode, with the same attributes.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Admin;

use WPSL\Region_Maps\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Block {

    /**
     * The booted engine.
     *
     * @since 1.0.0
     * @var   Plugin
     */
    private $plugin;

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param Plugin $plugin The booted engine.
     */
    public function __construct( Plugin $plugin ) {
        $this->plugin = $plugin;
    }

    /**
     * Register the hooks.
     *
     * @since  1.0.0
     * @return void
     */
    public function register() {
        add_action( 'init', [ $this, 'register_block' ] );
        add_action( 'enqueue_block_editor_assets', [ $this, 'editor_style' ] );
    }

    /**
     * The block's sidebar, outside the editor's preview frame: the height
     * slider's Reset button the size of its 80 x 40px number field, which
     * WordPress draws smaller. The two stay level too under a theme that
     * pads every field in the sidebar ( Astra: 5px above the number ).
     *
     * @since  1.0.0
     * @return void
     */
    public function editor_style() {
        wp_register_style( 'wpsl-region-block-editor', false, [], Plugin::VERSION );
        wp_enqueue_style( 'wpsl-region-block-editor' );
        wp_add_inline_style( 'wpsl-region-block-editor', '.wpsl-region-height-control .components-button.components-range-control__reset{box-sizing:border-box;justify-content:center;width:80px;height:40px;min-height:40px}'
            . '.wpsl-region-height-control .components-range-control__number .components-base-control__field{padding-top:0}' );
    }

    /**
     * Register the block from its built block.json.
     *
     * @since  1.0.0
     * @return void
     */
    public function register_block() {
        register_block_type( $this->plugin->dir() . 'assets/dist/blocks/region-map', [
            'render_callback' => [ $this, 'render' ],
        ] );
    }

    /**
     * Render the block.
     *
     * @since  1.0.0
     * @param  array $attributes The block attributes.
     * @return string HTML.
     */
    public function render( $attributes ) {
        $atts = [];

        foreach ( [ 'region', 'category', 'empty', 'template', 'icons', 'shading', 'labels', 'flags' ] as $key ) {
            if ( isset( $attributes[ $key ] ) && is_string( $attributes[ $key ] ) && '' !== $attributes[ $key ] ) {
                $atts[ $key ] = $attributes[ $key ];
            }
        }

        if ( isset( $attributes['height'] ) && is_numeric( $attributes['height'] ) && (int) $attributes['height'] > 0 ) {
            $atts['height'] = (string) (int) $attributes['height'];
        }

        return '<div ' . get_block_wrapper_attributes() . '>' . $this->plugin->shortcode()->render( $atts ) . '</div>';
    }
}