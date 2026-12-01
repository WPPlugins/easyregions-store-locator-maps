/**
 * The Region Map block in the editor: its settings in the sidebar and a
 * preview rendered by the server. The front end renders through the
 * [wpsl_region_map] shortcode.
 *
 * Written without JSX, so the build doesn't need the react-jsx-runtime
 * script that WordPress 6.5 lacks.
 *
 * @since 1.0.0
 */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { Disabled, PanelBody, RangeControl, SelectControl, TextControl } from '@wordpress/components';
import { createElement as el } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';

import metadata from './block.json';

function Edit( { attributes, setAttributes } ) {
    const blockProps = useBlockProps();

    return el(
        'div',
        blockProps,
        el(
            InspectorControls,
            null,
            el(
                PanelBody,
                { title: __( 'Map', 'easyregions-store-locator-maps' ) },
                el( TextControl, {
                    __nextHasNoMarginBottom: true,
                    __next40pxDefaultSize: true,
                    label: __( 'Start at', 'easyregions-store-locator-maps' ),
                    help: __( 'auto, world, a continent ( europe, africa, asia, north-america, south-america, oceania ), eu for the European Union, a country code such as US, or a state such as US-CA.', 'easyregions-store-locator-maps' ),
                    value: attributes.region,
                    onChange: ( value ) => setAttributes( { region: value } ),
                } ),
                el( TextControl, {
                    __nextHasNoMarginBottom: true,
                    __next40pxDefaultSize: true,
                    label: __( 'Store categories', 'easyregions-store-locator-maps' ),
                    help: __( 'Category slugs, separated by commas. Leave empty for all stores.', 'easyregions-store-locator-maps' ),
                    value: attributes.category,
                    onChange: ( value ) => setAttributes( { category: value } ),
                } ),
                el( SelectControl, {
                    __nextHasNoMarginBottom: true,
                    __next40pxDefaultSize: true,
                    label: __( 'Regions without stores', 'easyregions-store-locator-maps' ),
                    value: attributes.empty,
                    options: [
                        { value: '', label: __( 'Use the Region Maps setting', 'easyregions-store-locator-maps' ) },
                        { value: 'show', label: __( 'Show them, muted and not clickable', 'easyregions-store-locator-maps' ) },
                        { value: 'hide', label: __( 'Hide them', 'easyregions-store-locator-maps' ) },
                    ],
                    onChange: ( value ) => setAttributes( { empty: value } ),
                } ),
                el( SelectControl, {
                    __nextHasNoMarginBottom: true,
                    __next40pxDefaultSize: true,
                    label: __( 'Shading', 'easyregions-store-locator-maps' ),
                    value: attributes.shading,
                    options: [
                        { value: '', label: __( 'Use the Region Maps setting', 'easyregions-store-locator-maps' ) },
                        { value: 'steps', label: __( '5 steps, from light to dark', 'easyregions-store-locator-maps' ) },
                        { value: 'gradient', label: __( 'A gradient: a shade for every count', 'easyregions-store-locator-maps' ) },
                    ],
                    onChange: ( value ) => setAttributes( { shading: value } ),
                } ),
                el( SelectControl, {
                    __nextHasNoMarginBottom: true,
                    __next40pxDefaultSize: true,
                    label: __( 'Store counts on the map', 'easyregions-store-locator-maps' ),
                    value: attributes.labels,
                    options: [
                        { value: '', label: __( 'Use the Region Maps setting', 'easyregions-store-locator-maps' ) },
                        { value: 'show', label: __( 'Show them, where they fit', 'easyregions-store-locator-maps' ) },
                        { value: 'hide', label: __( 'Hide them', 'easyregions-store-locator-maps' ) },
                    ],
                    onChange: ( value ) => setAttributes( { labels: value } ),
                } ),
                el( SelectControl, {
                    __nextHasNoMarginBottom: true,
                    __next40pxDefaultSize: true,
                    label: __( 'Country flags', 'easyregions-store-locator-maps' ),
                    value: attributes.flags,
                    options: [
                        { value: '', label: __( 'Use the Region Maps setting', 'easyregions-store-locator-maps' ) },
                        { value: 'show', label: __( 'Show them', 'easyregions-store-locator-maps' ) },
                        { value: 'hide', label: __( 'Hide them', 'easyregions-store-locator-maps' ) },
                    ],
                    onChange: ( value ) => setAttributes( { flags: value } ),
                } ),
                el( RangeControl, {
                    __nextHasNoMarginBottom: true,
                    __next40pxDefaultSize: true,
                    className: 'wpsl-region-height-control',
                    label: __( 'Maximum height of the map', 'easyregions-store-locator-maps' ),
                    help: __( 'In pixels. Reset to use the Region Maps setting.', 'easyregions-store-locator-maps' ),
                    value: attributes.height || undefined,
                    min: 200,
                    max: 1200,
                    step: 50,
                    allowReset: true,
                    resetFallbackValue: undefined,
                    onChange: ( value ) => setAttributes( { height: value ? value : 0 } ),
                } )
            ),
            el(
                PanelBody,
                { title: __( 'Stores', 'easyregions-store-locator-maps' ) },
                el( SelectControl, {
                    __nextHasNoMarginBottom: true,
                    __next40pxDefaultSize: true,
                    label: __( 'Store cards', 'easyregions-store-locator-maps' ),
                    value: attributes.template,
                    options: [
                        { value: 'detailed', label: __( 'Detailed: contact details and buttons', 'easyregions-store-locator-maps' ) },
                        { value: 'simple', label: __( 'Simple: name and address', 'easyregions-store-locator-maps' ) },
                    ],
                    onChange: ( value ) => setAttributes( { template: value } ),
                } ),
                'detailed' === attributes.template && el( SelectControl, {
                    __nextHasNoMarginBottom: true,
                    __next40pxDefaultSize: true,
                    label: __( 'Icons', 'easyregions-store-locator-maps' ),
                    value: attributes.icons,
                    options: [
                        { value: 'auto', label: __( 'Use the Appearance setting', 'easyregions-store-locator-maps' ) },
                        { value: 'true', label: __( 'Show icons', 'easyregions-store-locator-maps' ) },
                        { value: 'false', label: __( 'No icons', 'easyregions-store-locator-maps' ) },
                    ],
                    onChange: ( value ) => setAttributes( { icons: value } ),
                } )
            )
        ),
        el( Disabled, null, el( ServerSideRender, { block: metadata.name, attributes } ) )
    );
}

registerBlockType( metadata.name, {
    edit: Edit,
    save: () => null,
} );