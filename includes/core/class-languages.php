<?php
/**
 * Maps translated store copies and their originals under WPML or Polylang
 * so Counts and Store_List show each store once per language.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Languages {

    /**
     * The current language: the language of the page or request.
     *
     * @since  1.0.0
     * @return string A language code, '' without WPML or Polylang.
     */
    public function current() {
        if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
            return (string) apply_filters( 'wpml_current_language', null );
        }

        if ( function_exists( 'pll_current_language' ) ) {
            $language = pll_current_language();

            return $language ? (string) $language : $this->fallback();
        }

        return '';
    }

    /**
     * The site's default language, shown for a store without a copy in the
     * current language.
     *
     * @since  1.0.0
     * @return string A language code, '' without WPML or Polylang.
     */
    public function fallback() {
        if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
            return (string) apply_filters( 'wpml_default_language', null );
        }

        if ( function_exists( 'pll_default_language' ) ) {
            return (string) pll_default_language();
        }

        return '';
    }

    /**
     * Whether untranslated stores fall back to another language, via WP Store
     * Locator's filter so the map matches search results.
     *
     * @since  1.0.0
     * @return bool
     */
    public function show_originals() {
        return (bool) apply_filters( 'wpsl_return_original_wpml_id', true );
    }

    /**
     * Group $ids with all their translated copies (including copies outside
     * $ids); stores without a language form single-store groups.
     *
     * @since  1.0.0
     * @param  int[] $ids Store IDs.
     * @return array Group key => [ 'copies' => [ language => store ID ], 'original' => store ID ],
     *               and under 'of', store ID => its group key, for every given ID.
     */
    public function groups( $ids ) {
        $ids    = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
        $groups = [];
        $of     = [];

        foreach ( $this->load( $ids ) as $row ) {
            $key = 'g' . $row['group'];

            if ( ! isset( $groups[ $key ] ) ) {
                $groups[ $key ] = [ 'copies' => [], 'original' => 0 ];
            }

            $groups[ $key ]['copies'][ (string) $row['language'] ] = (int) $row['id'];

            if ( $row['original'] ) {
                $groups[ $key ]['original'] = (int) $row['id'];
            }

            $of[ (int) $row['id'] ] = $key;
        }

        foreach ( $ids as $id ) {
            if ( ! isset( $of[ $id ] ) ) {
                $groups[ 's' . $id ] = [ 'copies' => [ '' => $id ], 'original' => $id ];
                $of[ $id ]           = 's' . $id;
            }
        }

        foreach ( $groups as $key => $group ) {
            // A group whose original isn't known: the default language's copy, or else its first.
            if ( ! $group['original'] ) {
                $default                     = $this->fallback();
                $groups[ $key ]['original'] = isset( $group['copies'][ $default ] ) ? $group['copies'][ $default ] : (int) reset( $group['copies'] );
            }
        }

        return [ 'groups' => $groups, 'of' => $of ];
    }

    /**
     * The language rows of these stores and of their copies.
     *
     * @since  1.0.0
     * @param  int[] $ids Store IDs.
     * @return array[] [ 'id', 'group', 'language', 'original' ] per copy.
     */
    protected function load( $ids ) {
        if ( ! $ids ) {
            return [];
        }

        if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
            return $this->load_wpml( $ids );
        }

        if ( function_exists( 'pll_get_post_translations' ) ) {
            return $this->load_polylang( $ids );
        }

        return [];
    }

    /**
     * WPML's rows: a translation group is a trid, and its original has no
     * source language. One query per 500 stores.
     *
     * @since  1.0.0
     * @param  int[] $ids Store IDs.
     * @return array[]
     */
    private function load_wpml( $ids ) {
        global $wpdb;

        $table = $wpdb->prefix . 'icl_translations';
        $rows  = [];

        foreach ( array_chunk( $ids, 500 ) as $chunk ) {
            $found = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built with array_fill(); WPML has no bulk API for this.
                "SELECT t.element_id, t.trid, t.language_code, t.source_language_code FROM {$table} t"
                . " INNER JOIN ( SELECT DISTINCT trid FROM {$table} WHERE element_type = 'post_wpsl_stores' AND element_id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ) g ON g.trid = t.trid'
                . " WHERE t.element_type = 'post_wpsl_stores'",
                $chunk
            ) );

            foreach ( (array) $found as $row ) {
                $rows[ (int) $row->element_id ] = [
                    'id'       => (int) $row->element_id,
                    'group'    => (string) $row->trid,
                    'language' => (string) $row->language_code,
                    'original' => null === $row->source_language_code || '' === (string) $row->source_language_code,
                ];
            }
        }

        return array_values( $rows );
    }

    /**
     * Polylang's rows: a store's translations, with no original of its own;
     * groups() takes the default language's copy as the original.
     *
     * @since  1.0.0
     * @param  int[] $ids Store IDs.
     * @return array[]
     */
    private function load_polylang( $ids ) {
        $rows = [];

        foreach ( $ids as $id ) {
            if ( isset( $rows[ $id ] ) ) {
                continue;
            }

            $copies = array_map( 'intval', (array) pll_get_post_translations( $id ) );

            if ( ! $copies ) {
                continue;
            }

            $group = (string) min( $copies );

            foreach ( $copies as $language => $copy ) {
                $rows[ $copy ] = [ 'id' => $copy, 'group' => $group, 'language' => (string) $language, 'original' => false ];
            }
        }

        return array_values( $rows );
    }
}
