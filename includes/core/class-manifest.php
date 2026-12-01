<?php
/**
 * Reads the bundled manifest.json: which packs exist, their files
 * with size and SHA-256, and the data version.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Manifest {

    /**
     * What a file name in the manifest looks like: 'us.json',
     * 'us.lookup.json', 'group-europe.json'.
     *
     * @since 1.0.0
     * @var   string
     */
    const FILE_NAME = '/^[a-z0-9][a-z0-9._-]*\.json$/i';

    /**
     * The decoded manifest, or [] when it couldn't be read.
     *
     * @since 1.0.0
     * @var   array
     */
    private $data;

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param string $file Path of manifest.json.
     */
    public function __construct( $file ) {
        $json       = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
        $this->data = is_array( $json ) ? $json : [];
    }

    /**
     * Whether the manifest was read and lists packs.
     *
     * @since  1.0.0
     * @return bool
     */
    public function is_loaded() {
        return isset( $this->data['packs'] ) && is_array( $this->data['packs'] );
    }

    /**
     * The data version, e.g. "2026.1", or '' when not loaded.
     *
     * @since  1.0.0
     * @return string
     */
    public function data_version() {
        return isset( $this->data['data_version'] ) ? (string) $this->data['data_version'] : '';
    }

    /**
     * Every pack key: 'world' and the country codes.
     *
     * @since  1.0.0
     * @return string[]
     */
    public function keys() {
        return $this->is_loaded() ? array_map( 'strval', array_keys( $this->data['packs'] ) ) : [];
    }

    /**
     * The country codes that have a state pack.
     *
     * @since  1.0.0
     * @return string[]
     */
    public function country_keys() {
        return array_values( array_diff( $this->keys(), [ 'world' ] ) );
    }

    /**
     * Whether a pack exists.
     *
     * @since  1.0.0
     * @param  string $key 'world' or a country code.
     * @return bool
     */
    public function has( $key ) {
        return $this->is_loaded() && isset( $this->data['packs'][ $key ] );
    }

    /**
     * A pack's levels, e.g. [ 'admin1' ].
     *
     * @since  1.0.0
     * @param  string $key 'world' or a country code.
     * @return string[]
     */
    public function levels( $key ) {
        return $this->has( $key ) && isset( $this->data['packs'][ $key ]['levels'] ) ? (array) $this->data['packs'][ $key ]['levels'] : [];
    }

    /**
     * One file of a pack.
     *
     * @since  1.0.0
     * @param  string $key  'world' or a country code.
     * @param  string $kind 'display' or 'lookup'.
     * @return array|null   [ 'name' => ..., 'size' => ..., 'sha256' => ... ]
     */
    public function file( $key, $kind ) {
        if ( ! $this->has( $key ) || ! isset( $this->data['packs'][ $key ]['files'][ $kind ] ) ) {
            return null;
        }

        return $this->listed( $this->data['packs'][ $key ]['files'][ $kind ] );
    }

    /**
     * The file of a group view ( a continent or the EU ).
     *
     * @since  1.0.0
     * @param  string $key A group, e.g. 'europe'.
     * @return array|null  [ 'name' => ..., 'size' => ..., 'sha256' => ... ]
     */
    public function group_file( $key ) {
        if ( ! $this->is_loaded() || ! isset( $this->data['groups'][ $key ] ) ) {
            return null;
        }

        return $this->listed( $this->data['groups'][ $key ] );
    }

    /**
     * A file entry, when it names a JSON file in the data folder itself: no
     * folder, no path upwards, no stream wrapper.
     *
     * @since  1.0.0
     * @param  mixed $file The entry as the manifest has it.
     * @return array|null
     */
    private function listed( $file ) {
        if ( ! is_array( $file ) || ! isset( $file['name'] ) || ! is_string( $file['name'] ) || 1 !== preg_match( self::FILE_NAME, $file['name'] ) ) {
            return null;
        }

        return $file;
    }

    /**
     * Check every listed file in $dir against its size and SHA-256.
     *
     * @since  1.0.0
     * @param  string $dir       The data folder, with a trailing slash.
     * @param  bool   $checksums Whether to read every file for its SHA-256 too ( about 15 MB ), or only look at its size.
     * @return array  File name => 'missing', 'size' or 'checksum'. Empty when all match;
     *                [ 'manifest.json' => 'missing' ] when the manifest couldn't be read.
     */
    public function verify( $dir, $checksums = true ) {
        if ( ! $this->is_loaded() ) {
            return [ 'manifest.json' => 'missing' ];
        }

        $problems = [];
        $files    = [];

        foreach ( $this->keys() as $key ) {
            $files[] = $this->file( $key, 'display' );
            $files[] = $this->file( $key, 'lookup' );
        }

        foreach ( array_keys( isset( $this->data['groups'] ) && is_array( $this->data['groups'] ) ? $this->data['groups'] : [] ) as $key ) {
            $files[] = $this->group_file( $key );
        }

        foreach ( array_filter( $files ) as $file ) {
            $path = $dir . $file['name'];

            if ( ! is_readable( $path ) ) {
                $problems[ $file['name'] ] = 'missing';
            } elseif ( filesize( $path ) !== (int) $file['size'] ) {
                $problems[ $file['name'] ] = 'size';
            } elseif ( $checksums && hash_file( 'sha256', $path ) !== $file['sha256'] ) {
                $problems[ $file['name'] ] = 'checksum';
            }
        }

        return $problems;
    }
}