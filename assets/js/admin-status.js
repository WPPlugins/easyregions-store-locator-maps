/**
 * EasyRegions: the tagging notice on the admin screens.
 *
 * While stores wait to be tagged, runs the batches over AJAX by itself,
 * so tagging doesn't wait for WP-Cron, and says how many stores are left.
 * When a batch fails, "Try again" goes on from there. On the Region Maps
 * page the summary takes the notice's place: its bar moves with each batch,
 * and the page reloads at the end to show the new numbers.
 *
 * @since 1.0.0
 */
( function( window, document ) {
    'use strict';

    const config = window.wpslRegionAdmin || {};
    const notice = document.getElementById( 'wpsl-region-tagging' );
    const text   = document.getElementById( 'wpsl-region-tagging-text' );
    const retry  = document.getElementById( 'wpsl-region-tag-retry' );

    if ( ! notice || ! text || ! retry ) {
        return;
    }

    let remaining   = Number( notice.getAttribute( 'data-remaining' ) );
    const start     = remaining;
    const total     = Number( notice.getAttribute( 'data-total' ) );
    const tagged    = notice.querySelector( '[data-segment="tagged"]' );
    const waiting   = notice.querySelector( '[data-segment="waiting"]' );

    /**
     * On the Region Maps page, move the summary's bar: each tagged store
     * leaves the waiting part for the tagged part. The reload at the end
     * shows where they really went.
     */
    function progress() {
        if ( ! total || ! tagged || ! waiting ) {
            return;
        }

        const moved = Math.max( 0, start - remaining );

        tagged.style.width  = Math.min( 100, ( Number( tagged.getAttribute( 'data-count' ) ) + moved ) / total * 100 ) + '%';
        waiting.style.width = Math.max( 0, ( Number( waiting.getAttribute( 'data-count' ) ) - moved ) / total * 100 ) + '%';
    }

    /**
     * Show the notice as info, success or warning.
     *
     * @param {string} type 'info', 'success' or 'warning'.
     */
    function show( type ) {
        notice.classList.remove( 'notice-info', 'notice-success', 'notice-warning' );
        notice.classList.add( 'notice-' + type );
    }

    /**
     * Stop, and let "Try again" go on.
     */
    function stop() {
        show( 'warning' );
        text.textContent = config.failed.replace( '%s', remaining.toLocaleString() );
        retry.hidden     = false;
    }

    /**
     * Every store is tagged.
     */
    function done() {
        show( 'success' );
        text.textContent = config.done;

        if ( config.reload ) {
            window.location.reload();
        }
    }

    /**
     * Run one batch, then the next until none are left.
     */
    function run() {
        const body = new FormData();

        body.append( 'action', 'wpsl_region_tag_now' );
        body.append( 'nonce', notice.getAttribute( 'data-nonce' ) );

        window.fetch( config.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
            .then( function( response ) {
                return response.json();
            } )
            .then( function( result ) {
                if ( ! result || ! result.success ) {
                    throw new Error( 'failed' );
                }

                remaining = Number( result.data.remaining );
                progress();

                if ( remaining > 0 ) {
                    text.textContent = config.remaining.replace( '%s', remaining.toLocaleString() );

                    // Another request ( cron, or another screen ) is tagging a batch: ask again in a moment.
                    if ( result.data.busy ) {
                        window.setTimeout( run, 3000 );
                    } else {
                        run();
                    }
                } else {
                    done();
                }
            } )
            .catch( stop );
    }

    retry.addEventListener( 'click', function() {
        retry.hidden = true;
        show( 'info' );
        text.textContent = config.remaining.replace( '%s', remaining.toLocaleString() );
        run();
    } );

    run();
}( window, document ) );
