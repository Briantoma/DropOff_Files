/**
 * DropOff Files admin: copy / regenerate the secret link, ZIP building, delete confirmations,
 * the Files box's sections and picture viewer.
 */
( function () {
	'use strict';

	const cfg = window.dropoffFilesAdmin || { i18n: {} };

	function feedback( box, text ) {
		box.querySelector( '.dropoff-files-feedback' ).textContent = text;
	}

	// navigator.clipboard only exists on HTTPS (or localhost) and can be refused by the
	// browser; then the older execCommand API is tried.
	async function copyLink( box ) {
		const input = box.querySelector( '.dropoff-files-link' );
		try {
			await navigator.clipboard.writeText( input.value );
			feedback( box, cfg.i18n.copied );
			return;
		} catch ( e ) {}
		input.focus();
		input.select();
		let ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {}
		feedback( box, ok ? cfg.i18n.copied : cfg.i18n.copyFailed );
	}

	async function regenerate( box, button ) {
		if ( ! window.confirm( cfg.i18n.confirmRegenerate ) ) {
			return;
		}
		button.disabled = true;
		const body = new URLSearchParams( {
			action: 'dropoff_files_regenerate_token',
			post_id: button.dataset.post,
			nonce: button.dataset.nonce,
		} );
		try {
			const res = await fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
			const json = await res.json();
			if ( ! json.success ) {
				throw new Error( ( json.data && json.data.message ) || cfg.i18n.error );
			}
			box.querySelector( '.dropoff-files-link' ).value = json.data.url;
			box.querySelector( '.dropoff-files-view' ).href = json.data.url;
			feedback( box, '' );
		} catch ( e ) {
			window.alert( e.message || cfg.i18n.error );
		} finally {
			button.disabled = false;
		}
	}

	/* ZIP: one request per step (at most 45 s of copying), chained until the archive is ready. */

	async function zipCall( zip, action ) {
		const body = new URLSearchParams( { action, post_id: zip.dataset.post, scope: zip.dataset.scope, nonce: zip.dataset.nonce } );
		const res = await fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
		const json = await res.json().catch( () => null );
		if ( ! json || ! json.success ) {
			throw new Error( ( json && json.data && json.data.message ) || cfg.i18n.error );
		}
		return json.data;
	}

	function zipShow( zip, s ) {
		const ready = s.status === 'ready';
		zip.querySelector( '.dof-zip-build' ).hidden = ready;
		zip.querySelector( '.dof-zip-download' ).hidden = ! ready;
		zip.querySelector( '.dof-zip-delete' ).hidden = s.status === 'none';
		zip.querySelector( '.dof-zip-download' ).href = s.url || '#';
		zip.querySelector( '.dof-zip-size' ).textContent = s.size || '';
		const bar = zip.querySelector( 'progress' );
		bar.hidden = s.status !== 'building';
		bar.value = s.percent;
	}

	async function zipBuild( zip ) {
		const button = zip.querySelector( '.dof-zip-build' );
		const status = zip.querySelector( '.dof-zip-status' );
		button.disabled = true;
		status.textContent = cfg.i18n.building;
		try {
			for ( ;; ) {
				const s = await zipCall( zip, 'dropoff_files_zip_step' );
				zipShow( zip, Object.assign( {}, s, { status: s.status === 'none' ? 'building' : s.status } ) );
				if ( s.status === 'ready' || ! s.files ) {
					break;
				}
				if ( s.busy ) {
					status.textContent = cfg.i18n.waiting;
					await new Promise( ( resolve ) => setTimeout( resolve, 3000 ) );
				}
			}
			status.textContent = '';
		} catch ( e ) {
			status.textContent = e.message;
		} finally {
			button.disabled = false;
		}
	}

	/* Copies a text; the clipboard API can be missing (plain HTTP) or refused: then through a
	   temporary field and the older execCommand. */
	async function copyText( text ) {
		try {
			await navigator.clipboard.writeText( text );
			return true;
		} catch ( e ) {}
		const field = document.createElement( 'textarea' );
		field.value = text;
		document.body.append( field );
		field.select();
		let ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {}
		field.remove();
		return ok;
	}

	/* Files box: each person's section remembers whether it is open (this browser only). */

	const STORE = 'dropoffFilesOpen';
	function openStates() {
		try {
			return JSON.parse( window.localStorage.getItem( STORE ) || '{}' );
		} catch ( e ) {
			return {};
		}
	}
	function saveOpenStates( states ) {
		try {
			window.localStorage.setItem( STORE, JSON.stringify( states ) );
		} catch ( e ) {}
	}
	const sections = document.querySelectorAll( '.dof-admin-uploader[data-key]' );
	const saved = openStates();
	sections.forEach( ( section ) => {
		if ( section.dataset.key in saved ) {
			section.open = saved[ section.dataset.key ];
		}
		section.addEventListener( 'toggle', () => {
			const states = openStates();
			states[ section.dataset.key ] = section.open;
			saveOpenStates( states );
		} );
	} );

	/* Files box: Sort by name (the server's order) or by upload date, people by their latest upload.
	   The choice is remembered by this browser for every drop-off. */

	const SORT = 'dropoffFilesSort';
	const sortSelect = document.querySelector( '.dof-admin-sort select' );
	function sortBy( mode ) {
		const lists = [ sortSelect.closest( '.dof-admin' ) ].concat( Array.from( document.querySelectorAll( '.dof-admin-grid' ) ) );
		lists.forEach( ( list ) => {
			const items = Array.from( list.children ).filter( ( el ) => el.matches( '.dof-admin-uploader, .dof-admin-card' ) );
			items.forEach( ( el, i ) => ( el.dataset.pos = el.dataset.pos || i ) ); // The name order, as served.
			const key = ( el ) => Number( 'name' === mode ? el.dataset.pos : el.dataset.latest || el.dataset.upload );
			const sign = 'newest' === mode ? -1 : 1;
			items.sort( ( a, b ) => sign * ( key( a ) - key( b ) ) );
			items.forEach( ( el ) => list.append( el ) ); // Sections and cards are the last children of their box.
		} );
	}
	if ( sortSelect ) {
		try {
			sortSelect.value = window.localStorage.getItem( SORT ) || 'name';
		} catch ( e ) {}
		if ( ! sortSelect.value ) {
			sortSelect.value = 'name';
		}
		sortBy( sortSelect.value );
		sortSelect.addEventListener( 'change', () => {
			sortBy( sortSelect.value );
			try {
				window.localStorage.setItem( SORT, sortSelect.value );
			} catch ( e ) {}
		} );
	}

	/* Files box: a picture enlarged (assets/public/viewer.js); the arrows go through the pictures
	   of the same person, with their comments. */

	const viewer = window.dropoffViewer ? window.dropoffViewer( { picture: cfg.i18n.picture, previous: cfg.i18n.previous, next: cfg.i18n.next, close: cfg.i18n.close } ) : null;

	document.addEventListener( 'click', function ( event ) {
		const copy = event.target.closest( '.dof-copy-text' );
		if ( copy ) {
			copyText( copy.dataset.copy ).then( ( ok ) => {
				const feedback = copy.parentElement.querySelector( '.dof-copy-feedback' );
				feedback.textContent = ok ? cfg.i18n.copied : cfg.i18n.copyFailed;
				setTimeout( () => ( feedback.textContent = '' ), 3000 );
			} );
			return;
		}
		const toggle = event.target.closest( '.dof-toggle-all' );
		if ( toggle ) {
			sections.forEach( ( section ) => ( section.open = '1' === toggle.dataset.open ) );
			return;
		}
		const thumb = event.target.closest( '.dof-admin-thumb[data-full]' );
		if ( thumb && viewer ) {
			const thumbs = Array.from( thumb.closest( '.dof-admin-uploader' ).querySelectorAll( '.dof-admin-thumb[data-full]' ) );
			viewer.open( thumbs.map( ( b ) => ( { src: b.dataset.full, name: b.dataset.name, comment: b.dataset.comment } ) ), thumbs.indexOf( thumb ) );
			return;
		}
		const confirmLink = event.target.closest( '[data-confirm]' );
		if ( confirmLink && ! window.confirm( confirmLink.dataset.confirm ) ) {
			event.preventDefault();
			return;
		}
		const zip = event.target.closest( '.dof-zip' );
		if ( zip && event.target.closest( '.dof-zip-build' ) ) {
			zipBuild( zip );
			return;
		}
		if ( zip && event.target.closest( '.dof-zip-delete' ) && window.confirm( cfg.i18n.confirmZip ) ) {
			zipCall( zip, 'dropoff_files_zip_delete' ).then( ( s ) => zipShow( zip, s ) ).catch( ( e ) => window.alert( e.message ) );
			return;
		}
		const box = event.target.closest( '.dropoff-files-access' );
		if ( ! box ) {
			return;
		}
		if ( event.target.closest( '.dropoff-files-copy' ) ) {
			copyLink( box );
		} else if ( event.target.closest( '.dropoff-files-regenerate' ) ) {
			regenerate( box, event.target.closest( '.dropoff-files-regenerate' ) );
		}
	} );
} )();
