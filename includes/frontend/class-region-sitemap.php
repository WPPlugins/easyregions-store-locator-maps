<?php
/**
 * The region pages in WordPress's own sitemap ( wp-sitemap.xml ): every
 * country and state with stores that the region page's map shows.
 *
 * Loaded only from Region_Urls::sitemap(), where WP_Sitemaps_Provider exists.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Region_Sitemap extends \WP_Sitemaps_Provider {

    /**
     * The provider's name: wp-sitemap-wpslregions-1.xml.
     *
     * @since 1.0.0
     * @var   string
     */
    const NAME = 'wpslregions';

    /**
     * The region URLs.
     *
     * @since 1.0.0
     * @var   Region_Urls
     */
    private $urls;

    /**
     * The sitemap's URLs, once worked out: WordPress asks for the number of
     * pages and for a page in the same request.
     *
     * @since 1.0.0
     * @var   string[]|null
     */
    private $list = null;

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param Region_Urls $urls The region URLs.
     */
    public function __construct( Region_Urls $urls ) {
        $this->name        = self::NAME;
        $this->object_type = self::NAME;
        $this->urls        = $urls;
    }

    /**
     * One page of the sitemap.
     *
     * @since  1.0.0
     * @param  int    $page_num       The page, from 1.
     * @param  string $object_subtype Unused: there are no subtypes.
     * @return array[] [ 'loc' => URL ] each.
     */
    public function get_url_list( $page_num, $object_subtype = '' ) {
        $urls = array_slice( $this->all(), ( max( 1, (int) $page_num ) - 1 ) * wp_sitemaps_get_max_urls( $this->object_type ), wp_sitemaps_get_max_urls( $this->object_type ) );

        return array_map( function ( $url ) {
            return [ 'loc' => $url ];
        }, $urls );
    }

    /**
     * How many pages the sitemap has.
     *
     * @since  1.0.0
     * @param  string $object_subtype Unused.
     * @return int
     */
    public function get_max_num_pages( $object_subtype = '' ) {
        return (int) ceil( count( $this->all() ) / wp_sitemaps_get_max_urls( $this->object_type ) );
    }

    /**
     * Every URL of the sitemap.
     *
     * @since  1.0.0
     * @return string[]
     */
    private function all() {
        if ( null === $this->list ) {
            $this->list = $this->urls->sitemap_urls();
        }

        return $this->list;
    }
}
