/**
 * DropOff Files public page: chunked uploads (2 files at once), "My files", comments, personal link.
 * Vanilla JS, no dependency, no build step.
 */
( function () {
	'use strict';

	const dataEl = document.getElementById( 'dof-data' );
	if ( ! dataEl ) {
		return;
	}
	const data = JSON.parse( dataEl.textContent );
	const t = data.i18n;
	const PARALLEL = 2;
	const RETRY_DELAYS = [ 1000, 3000, 10000 ];

	const $ = ( id ) => document.getElementById( id );
	const filesEl = $( 'dof-files' );
	const queueEl = $( 'dof-queue' );
	const queue = [];
	let running = 0;
	let finished = 0; // Files completed since the last "done".

	/* ------------------------------------------------------------------
	 * Server
	 * --------------------------------------------------------------- */

	class RequestError extends Error {
		constructor( message, status, payload ) {
			super( message );
			this.status = status;
			this.payload = payload || {};
		}
	}

	async function post( action, fields, signal ) {
		const body = new FormData();
		body.append( 'dropoff_files_action', action );
		for ( const [ key, value ] of Object.entries( fields ) ) {
			body.append( key, value );
		}
		let res;
		try {
			res = await fetch( data.url, { method: 'POST', body, credentials: 'same-origin', signal } );
		} catch ( e ) {
			throw new RequestError( t.error, 0 ); // Network error or aborted.
		}
		let json = null;
		try {
			json = await res.json();
		} catch ( e ) {}
		if ( res.ok && json && json.success ) {
			return json.data || {};
		}
		const payload = ( json && json.data ) || {};
		// A closed, regenerated or deleted page answers with its HTML 404.
		const message = payload.message || ( res.status === 404 ? t.gone : t.error );
		throw new RequestError( message, res.status, payload );
	}

	/* ------------------------------------------------------------------
	 * Formatting
	 * --------------------------------------------------------------- */

	function formatSize( bytes ) {
		const units = [ 'B', 'KB', 'MB', 'GB' ];
		let i = 0;
		while ( bytes >= 1024 && i < units.length - 1 ) {
			bytes /= 1024;
			i++;
		}
		return ( i ? bytes.toFixed( 1 ) : bytes ) + ' ' + units[ i ];
	}

	function el( tag, attrs, children ) {
		const node = document.createElement( tag );
		Object.assign( node, attrs || {} );
		( children || [] ).forEach( ( child ) => node.append( child ) );
		return node;
	}

	const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

	/* ------------------------------------------------------------------
	 * Upload queue
	 * --------------------------------------------------------------- */

	function precheck( file ) {
		const ext = ( file.name.split( '.' ).pop() || '' ).toLowerCase();
		const kind = file.name.includes( '.' ) ? data.types[ ext ] : undefined;
		if ( ! kind ) {
			return t.badType;
		}
		if ( file.size <= 0 ) {
			return t.empty;
		}
		if ( file.size > data.max[ kind ] ) {
			return t.tooLarge.replace( '%s', formatSize( data.max[ kind ] ) );
		}
		return '';
	}

	function addFiles( list ) {
		for ( const file of list ) {
			const item = { file, size: file.size, offset: 0, id: 0, controller: null, canceled: false, done: false };
			item.bar = el( 'span', { className: 'dof-bar-fill' } );
			item.state = el( 'span', { className: 'dof-state', textContent: t.waiting } );
			item.actions = el( 'span', { className: 'dof-actions' } );
			item.el = el( 'li', { className: 'dof-item' }, [
				el( 'span', { className: 'dof-item-name', textContent: file.name } ),
				el( 'span', { className: 'dof-bar' }, [ item.bar ] ),
				el( 'span', { className: 'dof-item-foot' }, [ item.state, item.actions ] ),
			] );
			queueEl.append( item.el );
			const problem = precheck( file );
			if ( problem ) {
				fail( item, problem, false );
				continue;
			}
			setButton( item, t.cancel, () => cancel( item ) );
			queue.push( item );
		}
		pump();
	}

	function pump() {
		while ( running < PARALLEL && queue.length ) {
			const item = queue.shift();
			running++;
			upload( item ).finally( () => {
				running--;
				pump();
			} );
		}
		// Queue empty: the end of a batch. The server emails the owner (at most hourly).
		if ( ! running && ! queue.length && finished ) {
			finished = 0;
			post( 'done', {} ).catch( () => {} );
		}
	}

	function setButton( item, label, handler ) {
		item.actions.replaceChildren( el( 'button', { type: 'button', className: 'dof-link-button', textContent: label, onclick: handler } ) );
	}

	function progress( item, text ) {
		item.bar.style.width = ( item.size ? ( 100 * item.offset ) / item.size : 0 ) + '%';
		item.state.textContent = text || formatSize( item.offset ) + ' / ' + formatSize( item.size );
	}

	function fail( item, message, canRetry ) {
		item.el.classList.add( 'is-error' );
		item.state.textContent = message;
		item.actions.replaceChildren();
		if ( canRetry ) {
			item.actions.append( el( 'button', { type: 'button', className: 'dof-link-button', textContent: t.retry, onclick: () => retry( item ) } ) );
		}
		item.actions.append( el( 'button', { type: 'button', className: 'dof-link-button', textContent: t.dismiss, onclick: () => cancel( item ) } ) );
	}

	async function upload( item ) {
		try {
			if ( ! item.id ) {
				progress( item, t.uploading );
				const init = await start( item );
				item.id = init.id;
				item.chunkSize = init.chunkSize;
				item.el.querySelector( '.dof-item-name' ).textContent = init.name;
				showPersonal( init.personal );
			}
			if ( ! ( await sendChunks( item ) ) ) {
				return;
			}
			progress( item, t.checking );
			const res = await post( 'complete', { id: item.id } );
			item.done = true;
			finished++;
			item.el.classList.add( 'is-done' );
			progress( item, t.done );
			item.actions.replaceChildren();
			data.files.unshift( res.file );
			renderFiles();
			setTimeout( () => item.el.remove(), 3000 );
		} catch ( e ) {
			if ( item.canceled ) {
				return;
			}
			// Expired upload: Retry starts over. Network trouble: Retry resumes from the server's offset.
			if ( e.status === 410 ) {
				item.id = 0;
				item.offset = 0;
			}
			// Refused type or limit, page gone, password expired: retrying cannot help.
			fail( item, e.message, ! [ 403, 404, 413, 415 ].includes( e.status ) );
		}
	}

	/**
	 * Starts an upload. Until this browser has an uploader, starts go one at a time: two parallel
	 * first uploads would each create an uploader, and the second cookie would orphan the first file.
	 */
	let startChain = Promise.resolve();
	function start( item ) {
		const send = () => post( 'init', { name: item.file.name, size: item.size } );
		if ( data.personal ) {
			return send();
		}
		const started = startChain.then( send );
		startChain = started.catch( () => {} );
		return started;
	}

	/**
	 * Sends chunks from item.offset. Returns true when every byte is on the server.
	 */
	async function sendChunks( item ) {
		let failures = 0;
		while ( item.offset < item.size ) {
			if ( item.canceled ) {
				return false;
			}
			const end = Math.min( item.offset + item.chunkSize, item.size );
			item.controller = new AbortController();
			try {
				const res = await post( 'chunk', { id: item.id, offset: item.offset, chunk: item.file.slice( item.offset, end ) }, item.controller.signal );
				item.offset = res.offset;
				failures = 0;
				progress( item );
			} catch ( e ) {
				if ( item.canceled ) {
					return false;
				}
				if ( e.status === 409 && typeof e.payload.offset === 'number' ) {
					item.offset = e.payload.offset; // The server knows better: resume from its offset.
					continue;
				}
				if ( e.status === 409 && e.payload.busy ) {
					await sleep( 1000 );
					continue;
				}
				if ( [ 403, 404, 410, 413, 415 ].includes( e.status ) || failures >= RETRY_DELAYS.length ) {
					throw e;
				}
				progress( item, t.retrying );
				await sleep( RETRY_DELAYS[ failures++ ] );
				try {
					item.offset = ( await post( 'status', { id: item.id } ) ).offset;
				} catch ( statusError ) {
					if ( statusError.status === 410 || statusError.status === 404 ) {
						throw statusError;
					}
				}
			} finally {
				item.controller = null;
			}
		}
		return true;
	}

	function retry( item ) {
		item.el.classList.remove( 'is-error' );
		setButton( item, t.cancel, () => cancel( item ) );
		progress( item, t.waiting );
		queue.push( item );
		pump();
	}

	function cancel( item ) {
		item.canceled = true;
		if ( item.controller ) {
			item.controller.abort();
		}
		const index = queue.indexOf( item );
		if ( index >= 0 ) {
			queue.splice( index, 1 );
		}
		if ( item.id && ! item.done ) {
			post( 'cancel', { id: item.id } ).catch( () => {} ); // An abandoned upload is cleaned up after a day anyway.
		}
		item.el.remove();
	}

	window.addEventListener( 'beforeunload', ( event ) => {
		if ( running || queue.length ) {
			event.preventDefault();
			event.returnValue = t.leave;
		}
	} );

	/* ------------------------------------------------------------------
	 * Drop zone
	 * --------------------------------------------------------------- */

	const drop = $( 'dof-drop' );
	if ( drop ) {
		const input = $( 'dof-input' );
		input.addEventListener( 'change', () => {
			addFiles( Array.from( input.files ) );
			input.value = '';
		} );
		// Files dropped anywhere on the window are added; dragged text or links are left alone.
		const isFiles = ( event ) => event.dataTransfer && Array.from( event.dataTransfer.types ).includes( 'Files' );
		const over = ( on ) => {
			drop.classList.toggle( 'is-over', on );
			document.body.classList.toggle( 'dof-dragging', on );
		};
		document.addEventListener( 'dragover', ( event ) => {
			if ( isFiles( event ) ) {
				event.preventDefault();
				over( true );
			}
		} );
		// relatedTarget is null only when the drag leaves the window, not when it crosses an element.
		document.addEventListener( 'dragleave', ( event ) => ! event.relatedTarget && over( false ) );
		document.addEventListener( 'drop', ( event ) => {
			if ( isFiles( event ) ) {
				event.preventDefault();
				over( false );
				addFiles( Array.from( event.dataTransfer.files ) );
			}
		} );
	}

	/* ------------------------------------------------------------------
	 * My files
	 * --------------------------------------------------------------- */

	function savedHint( node, text ) {
		node.textContent = text;
		clearTimeout( node.timer );
		node.timer = setTimeout( () => ( node.textContent = '' ), 2000 );
	}

	function renderFiles() {
		if ( ! data.files.length ) {
			filesEl.replaceChildren( el( 'li', { className: 'dof-empty', textContent: t.noFiles } ) );
			return;
		}
		filesEl.replaceChildren( ...data.files.map( fileItem ) );
	}

	function fileItem( file ) {
		const preview = file.thumb
			? el( 'button', { type: 'button', className: 'dof-enlarge', onclick: () => enlarge( file ) }, [ el( 'img', { src: file.thumb, alt: t.enlarge.replace( '%s', file.name ), loading: 'lazy', decoding: 'async' } ) ] )
			: el( 'span', { className: 'dof-badge', textContent: file.ext } );
		const saved = el( 'span', { className: 'dof-saved' } );
		const comment = el( 'textarea', { rows: 2, maxLength: 500, placeholder: t.commentHint, value: file.comment } );
		comment.setAttribute( 'aria-label', t.commentHint + ' – ' + file.name );
		comment.addEventListener( 'change', async () => {
			try {
				file.comment = ( await post( 'comment', { id: file.id, comment: comment.value } ) ).comment;
				savedHint( saved, t.saved );
			} catch ( e ) {
				savedHint( saved, e.message );
			}
		} );
		const remove = el( 'button', { type: 'button', className: 'dof-link-button dof-delete', textContent: t.delete } );
		remove.addEventListener( 'click', async () => {
			if ( ! window.confirm( t.confirmDelete.replace( '%s', file.name ) ) ) {
				return;
			}
			remove.disabled = true;
			try {
				await post( 'delete', { id: file.id } );
				data.files = data.files.filter( ( f ) => f.id !== file.id );
				renderFiles();
			} catch ( e ) {
				remove.disabled = false;
				savedHint( saved, e.message );
			}
		} );
		const date = new Date( file.date ).toLocaleString( undefined, { dateStyle: 'medium', timeStyle: 'short' } );
		return el( 'li', { className: 'dof-file' }, [
			el( 'span', { className: 'dof-thumb' }, [ preview ] ),
			el( 'span', { className: 'dof-file-body' }, [
				el( 'span', { className: 'dof-file-name', textContent: file.name } ),
				el( 'span', { className: 'dof-file-meta', textContent: formatSize( file.size ) + ' · ' + date } ),
				comment,
				el( 'span', { className: 'dof-file-foot' }, [ saved, remove ] ),
			] ),
		] );
	}

	renderFiles();

	/* ------------------------------------------------------------------
	 * Enlarged picture (the original, already loaded for the thumbnail)
	 * --------------------------------------------------------------- */

	// The comment can be edited in the viewer too; the list below shows it once saved.
	const viewer = window.dropoffViewer( { picture: t.picture, previous: t.previous, next: t.next, close: t.close, commentHint: t.commentHint, saved: t.saved }, async ( item, text ) => {
		item.file.comment = ( await post( 'comment', { id: item.file.id, comment: text } ) ).comment;
		renderFiles();
		return item.file.comment;
	} );
	// Arrows go through every picture of "My files".
	function enlarge( file ) {
		const pictures = data.files.filter( ( f ) => f.thumb );
		viewer.open( pictures.map( ( f ) => ( { src: f.thumb, name: f.name, comment: f.comment, file: f } ) ), pictures.indexOf( file ) );
	}

	/* ------------------------------------------------------------------
	 * General comment and personal link
	 * --------------------------------------------------------------- */

	const general = $( 'dof-general' );
	const generalText = $( 'dof-general-text' );
	generalText.value = data.general;
	generalText.addEventListener( 'change', async () => {
		const saved = general.querySelector( '.dof-saved' );
		try {
			data.general = ( await post( 'general_comment', { comment: generalText.value } ) ).comment;
			savedHint( saved, t.saved );
		} catch ( e ) {
			savedHint( saved, e.message );
		}
	} );

	// The first upload creates the uploader: from then on the personal link and general comment exist.
	function showPersonal( link ) {
		const box = $( 'dof-personal' );
		if ( link && box.hidden ) {
			data.personal = link;
			box.querySelector( '.dof-link' ).value = link;
			box.hidden = false;
			general.hidden = false;
		}
	}

	// Copy the personal link. The clipboard API can be missing (plain HTTP) or refused;
	// then the older execCommand is tried, and the link stays selected for a manual copy.
	document.addEventListener( 'click', async function ( event ) {
		const button = event.target.closest( '.dof-copy' );
		if ( ! button ) {
			return;
		}
		const input = button.parentElement.querySelector( '.dof-link' );
		let ok = false;
		try {
			await navigator.clipboard.writeText( input.value );
			ok = true;
		} catch ( e ) {
			input.focus();
			input.select();
			try {
				ok = document.execCommand( 'copy' );
			} catch ( e2 ) {}
		}
		if ( ok ) {
			const label = button.textContent;
			button.textContent = button.dataset.copied;
			setTimeout( () => ( button.textContent = label ), 2000 );
		}
	} );
} )();
