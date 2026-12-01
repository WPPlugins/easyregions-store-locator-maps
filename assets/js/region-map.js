/**
 * EasyRegions: changes a map's level in place.
 *
 * Every region, breadcrumb and "Show more" link works without this script.
 * With it, a click fetches the new level's parts from the REST endpoint and
 * swaps them in, the URL follows through the History API, focus moves to the
 * panel heading and a live region announces the new level.
 *
 * @since 1.0.0
 */
( function( window, document ) {
    'use strict';

    const PARTS = [ 'breadcrumb', 'svg', 'legend', 'panel' ];
    const maps  = [];

    /**
     * The query argument that holds a map's region.
     *
     * @param  {number} instance The map's number on the page, from 1.
     * @return {string}
     */
    function param( instance ) {
        return 1 === instance ? 'wpsl_region' : 'wpsl_region_' + instance;
    }

    /**
     * One map on the page.
     *
     * @param {Element} root The map's .wpsl-region-map element.
     */
    function RegionMap( root ) {
        const params = new URLSearchParams( window.location.search );

        this.root     = root;
        this.instance = parseInt( root.getAttribute( 'data-instance' ), 10 ) || 1;
        this.atts     = JSON.parse( root.getAttribute( 'data-atts' ) || '{}' );
        this.tooltip  = root.querySelector( '.wpsl-region-map__tooltip' );
        this.status   = root.querySelector( '.wpsl-region-map__status' );
        this.region   = params.get( param( this.instance ) ) || '';
        this.page     = parseInt( params.get( param( this.instance ) + '_page' ), 10 ) || 1;

        // On the region page the region is in the path: the server says which.
        this.paths = root.hasAttribute( 'data-requested' );

        if ( this.paths ) {
            this.region = root.getAttribute( 'data-requested' ) || '';
        }
        this.request  = 0;

        root.addEventListener( 'click', this.onClick.bind( this ) );
        root.addEventListener( 'mouseover', this.onPointer.bind( this ) );
        root.addEventListener( 'mousemove', this.onPointer.bind( this ) );
        root.addEventListener( 'mouseout', this.hideTooltip.bind( this ) );
        root.addEventListener( 'focusin', this.onFocus.bind( this ) );
        root.addEventListener( 'focusout', this.hideTooltip.bind( this ) );
    }

    /**
     * Load a link's level in place, unless the visitor asked for a new tab.
     *
     * @param {MouseEvent} event The click.
     */
    RegionMap.prototype.onClick = function( event ) {
        const link = event.target.closest( 'a[data-region]' );

        if ( ! link || ! this.root.contains( link ) || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
            return;
        }

        event.preventDefault();
        const page = parseInt( link.getAttribute( 'data-page' ), 10 ) || 1;

        // "Show more" adds the next page below the stores shown.
        if ( link.classList.contains( 'wpsl-region-map__more' ) ) {
            this.more( link, page );
            return;
        }

        // An SVG link's href is an object: read the attribute.
        this.load( link.getAttribute( 'data-region' ), page, this.target( link.getAttribute( 'href' ) ).href, page > 1 ? 'replace' : 'push' );
    };

    /**
     * Whether a query argument holds the level of a map on the page: wpsl_region,
     * wpsl_region_page, wpsl_region_2, wpsl_region_2_page.
     *
     * @param  {string} key The argument's name.
     * @return {boolean}
     */
    function isMapParam( key ) {
        return /^wpsl_region(_\d+)?(_page)?$/.test( key );
    }

    /**
     * Where one of this map's links leads, with the other maps on the page
     * where they are now. A link was built when the page, or this map, was
     * last drawn; another map may have moved since, and its level is in the
     * address too: as a query argument, or as the path on the region page.
     *
     * @param  {string} href The link's href.
     * @return {URL} A URL on this site.
     */
    RegionMap.prototype.target = function( href ) {
        const current = new URL( window.location.href );
        const target  = new URL( href, window.location.href );
        const own     = param( this.instance );

        // A link to another site never becomes the page the map's links are built on.
        if ( target.origin !== window.location.origin ) {
            return current;
        }

        function others( key ) {
            return isMapParam( key ) && key !== own && key !== own + '_page';
        }

        // Only the map with its region in the path changes the path.
        if ( ! this.paths ) {
            target.pathname = current.pathname;
        }

        Array.from( target.searchParams.keys() ).filter( others ).forEach( function( key ) {
            target.searchParams.delete( key );
        } );

        current.searchParams.forEach( function( value, key ) {
            if ( others( key ) ) {
                target.searchParams.set( key, value );
            }
        } );

        return target;
    };

    /**
     * The REST URL for a level, or for one page of its stores.
     *
     * @param  {string}  region The region, or '' for the map's start.
     * @param  {number}  page   The store list's page, from 1.
     * @param  {URL}     target The URL of that level, on this site.
     * @param  {boolean} append Only that page's stores, for "Show more".
     * @return {URL}
     */
    RegionMap.prototype.restUrl = function( region, page, target, append ) {
        const url  = new URL( ( window.wpslRegionMap || {} ).rest, window.location.href );
        const args = {
            region: region || '',
            start: this.atts.region || 'auto',
            category: this.atts.category || '',
            empty: this.atts.empty || '',
            template: this.atts.template || 'detailed',
            icons: this.atts.icons || 'auto',
            shading: this.atts.shading || '',
            labels: this.atts.labels || '',
            flags: this.atts.flags || '',
            instance: String( this.instance ),
            page: String( page ),
            url: target.pathname + target.search
        };

        if ( append ) {
            args.append = '1';
        }

        Object.keys( args ).forEach( function( key ) {
            url.searchParams.set( key, args[ key ] );
        } );

        return url;
    };

    /**
     * Add the next page of stores below the ones shown, move focus to the
     * first new one, and put the page in the URL. If the request fails, the
     * page loads that page the way a click without this script would.
     *
     * @param {HTMLAnchorElement} link The "Show more" link.
     * @param {number}            page The page it shows.
     */
    RegionMap.prototype.more = function( link, page ) {
        const self    = this;
        const request = ++this.request;
        const target  = this.target( link.getAttribute( 'href' ) );

        this.root.setAttribute( 'aria-busy', 'true' );

        window.fetch( this.restUrl( link.getAttribute( 'data-region' ), page, target, true ).href, { credentials: 'same-origin', headers: { Accept: 'application/json' } } )
            .then( function( response ) {
                if ( ! response.ok ) {
                    throw new Error( 'HTTP ' + response.status );
                }

                return response.json();
            } )
            .then( function( data ) {
                const list = self.root.querySelector( '.wpsl-region-map__stores' );

                if ( request !== self.request ) {
                    return;
                }

                if ( ! list || 'string' !== typeof data.stores ) {
                    throw new Error( 'No store list' );
                }

                // Escaped HTML from the server, like the rest of the panel.
                const shown = list.querySelectorAll( '.wpsl-region-map__store' ).length;
                list.insertAdjacentHTML( 'beforeend', data.stores );
                link.insertAdjacentHTML( 'afterend', data.more || '' );
                link.parentNode.removeChild( link );

                self.page = page;
                window.history.replaceState( levels( self ), '', target.href );
                self.focus( shown );
            } )
            .catch( function() {
                if ( request === self.request ) {
                    window.location.assign( target.href );
                }
            } )
            .then( function() {
                if ( request === self.request ) {
                    self.root.removeAttribute( 'aria-busy' );
                }
            } );
    };

    /**
     * Fetch a level and swap it in. If the request fails, the page loads
     * the level the way a click without this script would.
     *
     * @param  {string} region  The region, or '' for the map's start.
     * @param  {number} page    How far the store list is shown, from 1.
     * @param  {string} href    The URL of that level.
     * @param  {string} history 'push', 'replace' or 'none'.
     * @return {Promise}
     */
    RegionMap.prototype.load = function( region, page, href, history ) {
        const self    = this;
        const request = ++this.request;
        let target    = new URL( href, window.location.href );

        // A link to another site never becomes the page the map's links are built on.
        if ( target.origin !== window.location.origin ) {
            target = new URL( window.location.href );
        }

        const url = this.restUrl( region, page, target, false );

        this.root.setAttribute( 'aria-busy', 'true' );

        return window.fetch( url.href, { credentials: 'same-origin', headers: { Accept: 'application/json' } } )
            .then( function( response ) {
                if ( ! response.ok ) {
                    throw new Error( 'HTTP ' + response.status );
                }

                return response.json();
            } )
            .then( function( data ) {
                // A later click won.
                if ( request !== self.request ) {
                    return;
                }

                const shown = self.root.querySelectorAll( '.wpsl-region-map__store' ).length;
                self.region = region || '';
                self.page   = page;
                self.swap( data );

                if ( 'push' === history ) {
                    window.history.pushState( levels( self ), '', target.href );
                } else if ( 'replace' === history ) {
                    window.history.replaceState( levels( self ), '', target.href );
                }

                // On the region page the tab title names the region, as the server does.
                if ( self.paths && self.root.hasAttribute( 'data-title' ) && 'string' === typeof data.title_label ) {
                    document.title = data.title_label
                        ? self.root.getAttribute( 'data-title-format' ).replace( '%1$s', data.title_label ).replace( '%2$s', self.root.getAttribute( 'data-title' ) )
                        : self.root.getAttribute( 'data-title' );
                }

                if ( self.status && data.announce ) {
                    self.status.textContent = data.announce;
                }

                self.focus( page > 1 ? shown : -1 );
            } )
            .catch( function() {
                if ( request !== self.request ) {
                    return;
                }

                if ( 'none' === history ) {
                    window.location.reload();
                } else {
                    window.location.assign( target.href );
                }
            } )
            .then( function() {
                if ( request === self.request ) {
                    self.root.removeAttribute( 'aria-busy' );
                }
            } );
    };

    /**
     * Swap in the parts of a level.
     *
     * @param {Object} data The REST response.
     */
    RegionMap.prototype.swap = function( data ) {
        const root = this.root;

        // The parts are HTML from this site's own endpoint, which escapes
        // every name and store field (Renderer).

        PARTS.forEach( function( part ) {
            const element = root.querySelector( '[data-part="' + part + '"]' );

            if ( element && 'string' === typeof data[ part ] ) {
                element.innerHTML = data[ part ];
            }
        } );

        if ( data.region ) {
            root.setAttribute( 'data-region', data.region );
        }

        this.fitToShape();
        this.hideTooltip();
    };

    /**
     * Give the map box the shape of the map now shown: its viewBox width
     * divided by its height, which the stylesheet turns into the box's
     * largest width at the height cap.
     */
    RegionMap.prototype.fitToShape = function() {
        const svg  = this.root.querySelector( '[data-part="svg"] svg' );
        const box  = this.root.querySelector( '.wpsl-region-map__map' );
        const size = svg ? ( svg.getAttribute( 'viewBox' ) || '' ).split( /[\s,]+/ ).map( Number ) : [];

        if ( box && 4 === size.length && size[2] > 0 && size[3] > 0 ) {
            box.style.setProperty( '--wpsl-region-ratio', String( Math.round( size[2] / size[3] * 10000 ) / 10000 ) );
        }
    };

    /**
     * Move focus to the panel heading, or to the first store "Show more"
     * added.
     *
     * @param {number} store The index of that store, or -1 for the heading.
     */
    RegionMap.prototype.focus = function( store ) {
        let element = store >= 0 ? this.root.querySelectorAll( '.wpsl-region-map__store' )[ store ] : null;

        element = element || this.root.querySelector( '.wpsl-region-map__heading' );

        if ( element ) {
            if ( ! element.hasAttribute( 'tabindex' ) ) {
                element.setAttribute( 'tabindex', '-1' );
            }

            element.focus();
        }
    };

    /**
     * Show a region's name and count beside the pointer.
     *
     * @param {MouseEvent} event The mouseover or mousemove.
     */
    RegionMap.prototype.onPointer = function( event ) {
        const link = event.target.closest( 'svg a[data-region]' );

        if ( link ) {
            this.showTooltip( link, event.clientX, event.clientY );
        }
    };

    /**
     * Show a region's name and count above it when it gets focus.
     *
     * @param {FocusEvent} event The focusin.
     */
    RegionMap.prototype.onFocus = function( event ) {
        const link = event.target.closest( 'svg a[data-region]' );

        if ( link ) {
            const box = link.getBoundingClientRect();
            this.showTooltip( link, box.left + box.width / 2, box.top );
        }
    };

    /**
     * Show the tooltip at a point on the screen.
     *
     * @param {Element} link The region's link.
     * @param {number}  x    Viewport x.
     * @param {number}  y    Viewport y.
     */
    RegionMap.prototype.showTooltip = function( link, x, y ) {
        if ( ! this.tooltip ) {
            return;
        }

        const box = this.tooltip.parentNode.getBoundingClientRect();

        this.tooltip.textContent = link.getAttribute( 'aria-label' ) || '';
        this.tooltip.style.left  = ( x - box.left ) + 'px';
        this.tooltip.style.top   = ( y - box.top ) + 'px';
        this.tooltip.hidden      = false;
    };

    /**
     * Hide the tooltip.
     */
    RegionMap.prototype.hideTooltip = function() {
        if ( this.tooltip ) {
            this.tooltip.hidden = true;
        }
    };

    /**
     * The history entry of the current levels: every map's region and page,
     * so Back and Forward can find a region that is in the path.
     *
     * @param  {RegionMap} [changed] A map whose level just changed.
     * @return {Object}
     */
    function levels( changed ) {
        const state = { wpslRegionMap: changed ? changed.instance : 0, wpslRegionMaps: {} };

        maps.forEach( function( map ) {
            state.wpslRegionMaps[ map.instance ] = { region: map.region, page: map.page };
        } );

        return state;
    }

    /**
     * Back and Forward: load the level the URL names, for every map whose
     * level changed. A map with the region in its path reads it from the
     * history entry.
     *
     * @param {PopStateEvent} event The event.
     */
    function onPopState( event ) {
        const params = new URLSearchParams( window.location.search );
        const saved  = event && event.state && event.state.wpslRegionMaps ? event.state.wpslRegionMaps : {};

        maps.forEach( function( map ) {
            let region = params.get( param( map.instance ) ) || '';
            let page   = parseInt( params.get( param( map.instance ) + '_page' ), 10 ) || 1;

            if ( map.paths ) {
                if ( ! saved[ map.instance ] ) {
                    return;
                }

                region = saved[ map.instance ].region;
                page   = saved[ map.instance ].page;
            }

            if ( region !== map.region || page !== map.page ) {
                map.load( region, page, window.location.href, 'none' );
            }
        } );
    }

    /**
     * Start every map on the page.
     */
    function init() {
        document.querySelectorAll( '.wpsl-region-map[data-instance]' ).forEach( function( root ) {
            if ( ! root.wpslRegionMap ) {
                root.wpslRegionMap = new RegionMap( root );
                maps.push( root.wpslRegionMap );
            }
        } );

        // The entry the page opened with, for Back to it later.
        if ( maps.length && window.history.replaceState ) {
            window.history.replaceState( Object.assign( {}, window.history.state, levels() ), '' );
        }

        window.addEventListener( 'popstate', onPopState );
    }

    if ( 'loading' === document.readyState ) {
        document.addEventListener( 'DOMContentLoaded', init );
    } else {
        init();
    }
}( window, document ) );
