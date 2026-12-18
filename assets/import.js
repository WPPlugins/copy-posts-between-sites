/**
 * Uploads the import zip in chunks small enough for any server body limit,
 * then submits the import form with only the upload token.
 */
( function () {
	const { __, sprintf } = wp.i18n;
	const form = document.getElementById( 'copy-posts-import' );

	if ( ! form ) {
		return;
	}

	// ponytail: 512 KB fits nginx's 1 MB default body limit; raise it if uploads feel slow on hosts with bigger limits.
	const CHUNK_SIZE = 512 * 1024;

	function randomToken() {
		const bytes = crypto.getRandomValues( new Uint8Array( 16 ) );

		return Array.from( bytes, ( byte ) => byte.toString( 16 ).padStart( 2, '0' ) ).join( '' );
	}

	async function sendChunk( file, token, index ) {
		const body = new FormData();

		body.append( 'action', 'copy_posts_chunk' );
		body.append( '_wpnonce', form.elements._wpnonce.value );
		body.append( 'token', token );
		body.append( 'index', index );
		body.append( 'chunk', file.slice( index * CHUNK_SIZE, ( index + 1 ) * CHUNK_SIZE ), 'chunk.bin' );

		const response = await fetch( window.ajaxurl, { method: 'POST', body, credentials: 'same-origin' } ).catch( () => null );
		const json = response && response.ok ? await response.json().catch( () => null ) : null;

		return json && json.success ? '' : String( response ? response.status : __( 'network error', 'copy-posts-between-sites' ) );
	}

	form.addEventListener( 'submit', async ( event ) => {
		const file = document.getElementById( 'copy-posts-file' ).files[ 0 ];
		const button = form.querySelector( 'button' );
		const total = Math.ceil( file.size / CHUNK_SIZE ) || 1;
		const token = randomToken();

		event.preventDefault();
		button.disabled = true;

		for ( let index = 0; index < total; index++ ) {
			/* translators: 1: current chunk number, 2: total chunks. */
			button.textContent = sprintf( __( 'Uploading %1$d/%2$d…', 'copy-posts-between-sites' ), index + 1, total );

			const error = await sendChunk( file, token, index );

			if ( error ) {
				/* translators: %s: HTTP status code or "network error". */
				button.textContent = sprintf( __( 'Upload failed (%s), try again', 'copy-posts-between-sites' ), error );
				button.disabled = false;
				return;
			}
		}

		form.elements.token.value = token;
		button.textContent = __( 'Importing…', 'copy-posts-between-sites' );
		form.submit();
	} );
}() );
