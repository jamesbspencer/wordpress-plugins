/* Checks file sizes before they are sent, and uploads many files one at a time. */
( () => {
    const { url, nonce, maxSize, text } = membersDocumentLibrary;

    // Editing one document: refuse a file that the server would drop.
    const single = document.getElementById( 'mdl_file' );
    single?.addEventListener( 'change', () => {
        if ( maxSize && single.files[ 0 ]?.size > maxSize ) {
            single.value = '';
            window.alert( text.tooLarge );
        }
    } );

    const input = document.getElementById( 'mdl-files' );
    if ( ! input ) {
        return;
    }
    const drop = document.getElementById( 'mdl-drop' );
    const folder = document.getElementById( 'mdl_folder' );
    const results = document.getElementById( 'mdl-results' );
    const queue = [];
    let busy = false;

    const show = ( item, message, extra ) => {
        item.status.textContent = ` – ${ message } `;
        if ( extra ) {
            item.status.append( extra );
        }
    };

    const send = async ( item ) => {
        if ( maxSize && item.file.size > maxSize ) {
            show( item, text.tooLarge );
            return;
        }
        show( item, text.sending );
        const body = new FormData();
        body.append( 'action', 'members_document_library_upload' );
        body.append( 'nonce', nonce );
        body.append( 'folder', item.folder );
        body.append( 'file', item.file );

        let message = text.failed;
        try {
            const response = await fetch( url, { method: 'POST', body } );
            if ( response.status === 413 ) {
                // The web server has a lower limit than PHP.
                message = text.serverLimit;
            }
            const answer = await response.json();
            if ( answer.success ) {
                const link = document.createElement( 'a' );
                link.href = answer.data.edit;
                link.textContent = item.file.name;
                item.name.replaceChildren( link );
                show( item, text.added );
                return;
            }
            message = answer.data?.message ?? message;
        } catch {
            // No connection, or an answer that is not JSON. Keep the general message.
        }
        const retry = document.createElement( 'button' );
        retry.type = 'button';
        retry.className = 'button button-small';
        retry.textContent = text.retry;
        retry.addEventListener( 'click', () => {
            queue.push( item );
            show( item, text.waiting );
            run();
        } );
        show( item, message, retry );
    };

    const run = async () => {
        if ( busy ) {
            return;
        }
        busy = true;
        while ( queue.length ) {
            await send( queue.shift() );
        }
        busy = false;
    };

    const add = ( files ) => {
        for ( const file of files ) {
            // Keep the folder chosen now, even if it is changed while earlier files upload.
            const item = {
                file,
                folder: folder.value,
                name: document.createElement( 'span' ),
                status: document.createElement( 'span' ),
            };
            item.name.textContent = file.name;
            const row = document.createElement( 'li' );
            row.append( item.name, item.status );
            results.append( row );
            show( item, text.waiting );
            queue.push( item );
        }
        run();
    };

    input.addEventListener( 'change', () => {
        add( [ ...input.files ] );
        input.value = '';
    } );
    drop.addEventListener( 'dragover', ( event ) => event.preventDefault() );
    drop.addEventListener( 'drop', ( event ) => {
        event.preventDefault();
        add( [ ...event.dataTransfer.files ] );
    } );
    window.addEventListener( 'beforeunload', ( event ) => {
        if ( busy ) {
            event.preventDefault();
        }
    } );
} )();
