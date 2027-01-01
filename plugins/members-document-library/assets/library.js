/* Searches as people type, and opens previews on the page. Without this, the form still works. */
( () => {
    const enhance = ( form ) => {
        const results = form.querySelector( '.mdl-results' );
        const status = form.querySelector( '.mdl-status' );
        let timer;
        let request;

        const load = async ( submitter ) => {
            clearTimeout( timer );
            request?.abort();
            const current = request = new AbortController();

            const params = new URLSearchParams( new FormData( form ) );
            if ( submitter?.name ) {
                params.set( submitter.name, submitter.value );
            }
            const page = new URL( window.location.href );
            page.search = params;
            page.hash = '';

            const endpoint = new URL( form.dataset.endpoint );
            for ( const [ name, value ] of Object.entries( JSON.parse( form.dataset.options ) ) ) {
                endpoint.searchParams.set( name, value );
            }
            // The form also carries the page's other parameters, which are not for the library.
            for ( const [ name, value ] of params ) {
                if ( name.startsWith( 'mdl_' ) ) {
                    endpoint.searchParams.set( name, value );
                }
            }

            form.setAttribute( 'aria-busy', 'true' );
            try {
                const response = await fetch( endpoint, {
                    headers: form.dataset.nonce ? { 'X-WP-Nonce': form.dataset.nonce } : {},
                    credentials: 'same-origin',
                    signal: current.signal,
                } );
                if ( ! response.ok ) {
                    throw new Error( response.status );
                }
                const data = await response.json();
                results.innerHTML = data.html;
                status.textContent = data.status;
                window.history.replaceState( null, '', page );
                if ( submitter?.name ) {
                    // The button that had the focus is gone.
                    const folder = form.elements.mdl_folder;
                    if ( submitter.name === 'mdl_folder' && folder ) {
                        ( folder.length && ! folder.options ? folder[ 0 ] : folder ).value = submitter.value;
                    }
                    results.focus( { preventScroll: true } );
                    form.scrollIntoView( { block: 'start' } );
                }
            } catch ( error ) {
                if ( error.name !== 'AbortError' ) {
                    // Such as a login that ended while the page was open. Load the page instead.
                    window.location.assign( page );
                }
            } finally {
                if ( current === request ) {
                    form.removeAttribute( 'aria-busy' );
                }
            }
        };

        form.addEventListener( 'submit', ( event ) => {
            event.preventDefault();
            load( event.submitter );
        } );
        form.addEventListener( 'input', ( event ) => {
            if ( event.target.name === 'mdl_s' ) {
                clearTimeout( timer );
                timer = setTimeout( load, 250 );
            }
        } );
        form.addEventListener( 'change', ( event ) => {
            if ( event.target.tagName === 'SELECT' ) {
                load();
            }
        } );
    };

    const preview = ( link ) => {
        const dialog = document.createElement( 'dialog' );
        dialog.className = 'mdl-dialog';
        dialog.setAttribute( 'aria-label', link.dataset.title );

        const close = document.createElement( 'button' );
        close.type = 'button';
        close.textContent = window.membersDocumentLibraryText?.close ?? 'Close';
        close.addEventListener( 'click', () => dialog.close() );

        const isPdf = link.dataset.type === 'pdf';
        const content = document.createElement( isPdf ? 'iframe' : 'img' );
        content[ isPdf ? 'title' : 'alt' ] = link.dataset.title;
        content.src = link.href;

        dialog.append( close, content );
        dialog.addEventListener( 'close', () => {
            dialog.remove();
            link.focus();
        } );
        dialog.addEventListener( 'click', ( event ) => {
            if ( event.target === dialog ) {
                dialog.close();
            }
        } );
        document.body.append( dialog );
        dialog.showModal();
    };

    document.querySelectorAll( 'form.mdl-library' ).forEach( enhance );
    document.addEventListener( 'click', ( event ) => {
        const link = event.target.closest?.( 'a.mdl-preview' );
        // Leave alone clicks that ask for a new tab, and phones, which show no PDFs inside a page.
        const cannotShow = link?.dataset.type === 'pdf' && navigator.pdfViewerEnabled === false;
        if ( link && ! cannotShow && ! event.ctrlKey && ! event.metaKey && ! event.shiftKey && window.HTMLDialogElement ) {
            event.preventDefault();
            preview( link );
        }
    } );
} )();
