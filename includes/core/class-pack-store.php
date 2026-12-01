<?php
/**
 * Finds a pack file and loads it as decoded JSON, cached for the request.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Pack_Store {

    /**
     * The bundled data folder, with a trailing slash.
     *
     * @since 1.0.0
     * @var   string
     */
    private $dir;

    /**
     * The bundled manifest.
     *
     * @since 1.0.0
     * @var   Manifest
     */
    private $manifest;

    /**
     * Loaded files: "key:kind" => decoded array, or null when unusable.
     *
     * @since 1.0.0
     * @var   array
     */
    private $cache = [];

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param string   $dir      The bundled data folder, with a trailing slash.
     * @param Manifest $manifest The bundled manifest.
     */
    public function __construct( $dir, Manifest $manifest ) {
        $this->dir      = $dir;
        $this->manifest = $manifest;
    }

    /**
     * Whether the manifest lists a pack file (e.g. stateless countries omit lookup files).
     *
     * @since  1.0.0
     * @param  string $key  'world' or a country code.
     * @param  string $kind 'display', 'lookup', 'admin2_display' or 'admin2_lookup'.
     * @return bool
     */
    public function expects( $key, $kind ) {
        return (bool) $this->manifest->file( $key, $kind );
    }

    /**
     * Load one pack file.
     *
     * @since  1.0.0
     * @param  string $key  'world' or a country code.
     * @param  string $kind 'display', 'lookup', 'admin2_display' or 'admin2_lookup'.
     * @return array|null   Null when the file doesn't exist, can't be read,
     *                      isn't JSON or belongs to another pack.
     */
    public function get( $key, $kind ) {
        $id = $key . ':' . $kind;

        if ( array_key_exists( $id, $this->cache ) ) {
            return $this->cache[ $id ];
        }

        $file = $this->manifest->file( $key, $kind );
        $path = $file ? $this->dir . $file['name'] : '';

        /**
         * Filters the path of a pack file.
         *
         * @since 1.0.0
         * @param string $path Path of the bundled file, or '' when it isn't bundled.
         * @param string $key  'world' or a country code.
         * @param string $kind 'display', 'lookup', 'admin2_display' or 'admin2_lookup'.
         */
        $path = (string) apply_filters( 'wpsl_region_maps_pack_file', $path, $key, $kind );
        $data = null;

        if ( '' !== $path && is_readable( $path ) ) {
            $json = json_decode( (string) file_get_contents( $path ), true );

            if ( is_array( $json ) && isset( $json['pack'] ) && $json['pack'] === $key ) {
                $data = $json;
            }
        }

        $this->cache[ $id ] = $data;

        return $data;
    }

    /**
     * Load the view of a group ( a continent or the EU ).
     *
     * @since  1.0.0
     * @param  string $key A group, e.g. 'europe'.
     * @return array|null  [ 'group', 'members', 'view' => [ 'viewBox', 'regions', 'offmap' ] ], or null
     *                     when the file doesn't exist, can't be read or belongs to another group.
     */
    public function group( $key ) {
        $id = $key . ':group';

        if ( array_key_exists( $id, $this->cache ) ) {
            return $this->cache[ $id ];
        }

        $file = $this->manifest->group_file( $key );
        $path = $file ? $this->dir . $file['name'] : '';
        $data = null;

        if ( '' !== $path && is_readable( $path ) ) {
            $json = json_decode( (string) file_get_contents( $path ), true );

            if ( is_array( $json ) && isset( $json['group'], $json['view']['viewBox'], $json['view']['regions'] ) && $json['group'] === $key && is_array( $json['view']['regions'] ) ) {
                $data = $json;
            }
        }

        $this->cache[ $id ] = $data;

        return $data;
    }
}