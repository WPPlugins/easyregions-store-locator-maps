/**
 * EasyRegions: the Region Maps page's copy button, which puts
 * the shortcode on the clipboard and says so for a moment, and the number
 * beside the Settings tab's slider.
 *
 * @since 1.0.0
 */
( function( window, document ) {
    'use strict';

    /**
     * Say "Copied" on the button, then put its label back.
     *
     * @param {HTMLElement} button The copy button.
     */
    function copied( button ) {
        const label = button.textContent;

        button.textContent = button.getAttribute( 'data-copied' );

        window.setTimeout( function() {
            button.textContent = label;
        }, 1500 );
    }

    document.addEventListener( 'click', function( event ) {
        const button = event.target.closest ? event.target.closest( '.wpsl-region-copy' ) : null;
        const input  = button ? document.getElementById( button.getAttribute( 'data-target' ) ) : null;

        if ( ! input ) {
            return;
        }

        input.select();

        if ( window.navigator.clipboard && window.isSecureContext ) {
            window.navigator.clipboard.writeText( input.value ).then( function() {
                copied( button );
            } );
        } else if ( document.execCommand( 'copy' ) ) {
            copied( button );
        }
    } );

    // The Add the map box: where the map starts goes in the shortcode.
    const start     = document.getElementById( 'wpsl-region-start' );
    const shortcode = document.getElementById( 'wpsl-region-shortcode' );

    if ( start && shortcode ) {
        start.addEventListener( 'change', function() {
            const tag = shortcode.getAttribute( 'data-tag' );

            shortcode.value = 'auto' === start.value ? '[' + tag + ']' : '[' + tag + ' region="' + start.value + '"]';
        } );
    }

    // The slider's value, with its unit ( "%d px" ), in the span after it.
    document.addEventListener( 'input', function( event ) {
        const slider = event.target;

        if ( ! slider.classList || ! slider.classList.contains( 'wpsl-region-slider' ) ) {
            return;
        }

        slider.nextElementSibling.textContent = slider.getAttribute( 'data-unit' ).replace( '%d', slider.value );
    } );

    /*
     * The Settings tab's nav, like WP Store Locator's Settings page: one
     * section at a time, the one in the URL's hash first. The form's
     * hidden field takes the open section, so saving comes back to it.
     */
    const nav = document.querySelector( '.wpsl-region-settings #wpsl-nav' );

    if ( nav ) {
        const show = function( id ) {
            const section = id ? document.getElementById( id ) : null;
            const field   = document.getElementById( 'wpsl-region-section' );

            if ( ! section || ! section.closest( '#wpsl-settings-content' ) ) {
                return;
            }

            document.querySelectorAll( '#wpsl-settings-content > form > section, #wpsl-settings-content > section' ).forEach( function( other ) {
                other.classList.toggle( 'active', other === section );
            } );

            nav.querySelectorAll( 'li' ).forEach( function( item ) {
                const link = item.querySelector( 'a' );

                item.classList.toggle( 'wpsl-active-nav-item', link.getAttribute( 'href' ) === '#' + id );
            } );

            if ( field ) {
                field.value = id.replace( 'wpsl-region-', '' );
            }
        };

        nav.addEventListener( 'click', function( event ) {
            const link = event.target.closest( 'a' );

            if ( ! link ) {
                return;
            }

            event.preventDefault();
            show( link.getAttribute( 'href' ).slice( 1 ) );
            window.history.replaceState( null, '', link.getAttribute( 'href' ) );
        } );

        if ( window.location.hash ) {
            show( window.location.hash.slice( 1 ) );
        }
    }

    /*
     * The Status tab's "and 152 more": a dialog with every country, a
     * search field and pages. All rows are in the page; this shows a page
     * of the ones that match.
     */
    const dialog = document.getElementById( 'wpsl-region-where-dialog' );

    if ( dialog && 'function' === typeof dialog.showModal ) {
        const rows    = Array.prototype.slice.call( dialog.querySelectorAll( '.wpsl-region-where-list li' ) );
        const search  = dialog.querySelector( '#wpsl-region-where-search' );
        const prev    = dialog.querySelector( '.wpsl-region-where-prev' );
        const next    = dialog.querySelector( '.wpsl-region-where-next' );
        const range   = dialog.querySelector( '.wpsl-region-where-range' );
        const none    = dialog.querySelector( '.wpsl-region-where-none' );
        const perPage = parseInt( dialog.getAttribute( 'data-per-page' ), 10 ) || 15;
        let page      = 0;

        const render = function() {
            const term    = search.value.trim().toLowerCase();
            const matches = rows.filter( function( row ) {
                return '' === term || -1 !== row.getAttribute( 'data-name' ).indexOf( term );
            } );
            const pages   = Math.max( 1, Math.ceil( matches.length / perPage ) );

            page = Math.min( page, pages - 1 );

            rows.forEach( function( row ) {
                row.hidden = true;
            } );

            matches.slice( page * perPage, ( page + 1 ) * perPage ).forEach( function( row ) {
                row.hidden = false;
            } );

            none.hidden    = matches.length > 0;
            prev.disabled  = 0 === page;
            next.disabled  = page >= pages - 1;
            range.textContent = matches.length ? dialog.getAttribute( 'data-range' )
                .replace( '%1$s', ( page * perPage + 1 ).toLocaleString() )
                .replace( '%2$s', Math.min( ( page + 1 ) * perPage, matches.length ).toLocaleString() )
                .replace( '%3$s', matches.length.toLocaleString() ) : '';
        };

        document.addEventListener( 'click', function( event ) {
            if ( event.target.closest( '.wpsl-region-where-open' ) ) {
                page          = 0;
                search.value  = '';
                render();
                dialog.showModal();
            }
        } );

        // The close button, and a click on the backdrop around the dialog.
        dialog.addEventListener( 'click', function( event ) {
            if ( event.target === dialog || event.target.closest( '.wpsl-region-where-close' ) ) {
                dialog.close();
            }
        } );

        search.addEventListener( 'input', function() {
            page = 0;
            render();
        } );

        prev.addEventListener( 'click', function() {
            page--;
            render();
        } );

        next.addEventListener( 'click', function() {
            page++;
            render();
        } );
    }

    // Region pages: the page choice shows while the checkbox is ticked, with an example address for the page picked.
    const regionPages = document.getElementById( 'wpsl-region-pages-active' );
    const regionPage  = document.getElementById( 'wpsl-region-page' );

    if ( regionPages ) {
        regionPages.addEventListener( 'change', function() {
            const options = document.querySelector( '.wpsl-region-pages-options' );

            if ( options ) {
                options.hidden = ! regionPages.checked;
            }
        } );
    }

    if ( regionPage ) {
        regionPage.addEventListener( 'change', function() {
            const example = document.getElementById( 'wpsl-region-page-example' );
            const option  = regionPage.options[ regionPage.selectedIndex ];

            if ( example && option ) {
                example.textContent = option.getAttribute( 'data-example' );

                // A page that can't be used now has no example address.
                example.parentNode.hidden = ! example.textContent;
            }
        } );
    }

    /*
     * The sample data buttons: add or remove the stores a batch at a time
     * and fill the progress bar, then load the page that shows the result.
     * Without fetch the form posts as it is, and the server does it all.
     */
    document.addEventListener( 'submit', function( event ) {
        const form = event.target;

        if ( ! form.classList || ! form.classList.contains( 'wpsl-region-sample-form' ) || ! window.fetch || ! window.FormData || ! window.ajaxurl ) {
            return;
        }

        event.preventDefault();

        const task     = form.getAttribute( 'data-task' );
        const total    = parseInt( form.getAttribute( 'data-total' ), 10 ) || 0;
        const submit   = form.querySelector( '.submit' );
        const progress = form.querySelector( '.wpsl-region-progress' );
        const bar      = progress.querySelector( '.wpsl-progress-bar' );
        const fill     = progress.querySelector( '.wpsl-progress-fill' );
        const count    = progress.querySelector( '.wpsl-region-progress-count' );
        const error    = progress.querySelector( '.wpsl-region-progress-error' );
        const data     = new window.FormData( form );
        let left       = Infinity;

        data.set( 'action', 'wpsl_region_sample_step' );
        data.set( 'task', task );

        const show = function( done ) {
            const share = total ? Math.min( 100, done / total * 100 ) : 100;

            fill.style.width = share + '%';
            bar.setAttribute( 'aria-valuenow', String( done ) );
            count.textContent = done.toLocaleString() + ' / ' + total.toLocaleString();
        };

        const fail = function() {
            error.textContent = error.getAttribute( 'data-message' );
            error.hidden = false;
            submit.hidden = false;
        };

        const step = function( offset ) {
            data.set( 'offset', String( offset ) );

            window.fetch( window.ajaxurl, { method: 'POST', body: data, credentials: 'same-origin' } ).then( function( response ) {
                return response.json();
            } ).then( function( result ) {
                if ( ! result || ! result.success ) {
                    throw new Error( 'step' );
                }

                const reply = result.data;

                show( 'remove' === task ? total - reply.left : reply.done || total );

                if ( reply.finished ) {
                    const inside = 'string' === typeof reply.html ? form.closest( '.inside' ) : null;

                    // The Settings tab stays as it is: only the section changes, to its notice and the other button.
                    if ( inside ) {
                        // Escaped HTML from this plugin's own admin-ajax handler, for admins only ( Page::sample_data_inside() ).
                        inside.innerHTML = reply.html;

                        // WordPress gives notices that can be closed their × on this event too.
                        if ( window.jQuery ) {
                            window.jQuery( document ).trigger( 'wp-updates-notice-added' );
                        }

                        const next = inside.querySelector( 'input[type="submit"]' );

                        if ( next ) {
                            next.focus();
                        }

                        return;
                    }

                    window.location.assign( reply.redirect );
                    return;
                }

                // A remove that took nothing away would go round for ever.
                if ( 'remove' === task ) {
                    if ( reply.left >= left ) {
                        throw new Error( 'stuck' );
                    }

                    left = reply.left;
                }

                // A retry after a failed batch goes on from here.
                if ( 'add' === task ) {
                    form.setAttribute( 'data-offset', String( reply.done ) );
                }

                step( 'remove' === task ? 0 : reply.done );
            } ).catch( fail );
        };

        submit.hidden = true;

        // The notice of the last add or remove would contradict the bar.
        form.closest( '.inside' ).querySelectorAll( '.notice' ).forEach( function( notice ) {
            notice.style.display = 'none';
        } );

        error.hidden  = true;
        progress.hidden = false;
        const start = parseInt( form.getAttribute( 'data-offset' ), 10 ) || 0;

        show( start );
        step( start );
    } );

    // WP Store Locator's info icons, with the script it loads on every admin page ( in the footer too, so wait for it ).
    window.addEventListener( 'load', function() {
        if ( window.jQuery && window.wpslSharedFuncs && 'function' === typeof window.wpslSharedFuncs.bindInfoPopup ) {
            window.wpslSharedFuncs.bindInfoPopup( window.jQuery( '.wpsl-region-settings .wpsl-info' ) );
        }

        // Its toggle switch for the checkboxes, as on its Settings page; a plain checkbox when the script is missing.
        const checkboxes = document.querySelectorAll( '.wpsl-region-settings input.wpsl-toggle-pending' );

        if ( window.jQuery && window.wpslSharedFuncs && 'function' === typeof window.wpslSharedFuncs.createToggleSliders ) {
            window.wpslSharedFuncs.createToggleSliders( window.jQuery( checkboxes ) );
        } else {
            checkboxes.forEach( function( checkbox ) {
                checkbox.classList.remove( 'wpsl-toggle-pending' );
            } );
        }
    } );
}( window, document ) );
