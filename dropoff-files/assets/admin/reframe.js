/**
 * DropOff Files admin: the round image of a drop-off's "Falling decoration" box.
 * A window shows the picture under a round mask: drag to move, slider or wheel to zoom.
 * Save cuts a 256 x 256 PNG (transparent outside the circle) here, in the browser, and sends it
 * with the original (for a new picture) and the framing, so it can be reframed later.
 */
( function () {
	'use strict';

	const cfg = window.dropoffFilesReframe || { i18n: {} };
	const t = cfg.i18n;
	const OUT = 256; // Size of the round image.
	const VIEW = 320; // Size of the framing area on screen, in CSS pixels.

	function loadImage( src ) {
		return new Promise( ( resolve, reject ) => {
			const img = new Image();
			img.onload = () => resolve( img );
			img.onerror = reject;
			img.src = src;
		} );
	}

	function status( box, text ) {
		box.querySelector( '.dof-deco-status' ).textContent = text;
	}

	/**
	 * Framing: the point of the picture (cx, cy as fractions of its width and height) at the centre
	 * of the circle, and a zoom (1 = the picture just covers the circle).
	 */
	function frame( box, img, crop, file ) {
		const w = img.naturalWidth;
		const h = img.naturalHeight;
		const base = Math.max( OUT / w, OUT / h );
		const state = Object.assign( { cx: 0.5, cy: 0.5, zoom: 1 }, crop || {} );

		const dialog = document.createElement( 'dialog' );
		dialog.className = 'dof-reframe';
		dialog.innerHTML =
			'<h2></h2><p class="description"></p>' +
			'<canvas width="' + VIEW * 2 + '" height="' + VIEW * 2 + '"></canvas>' +
			'<label class="dof-reframe-zoom"><span></span> <input type="range" min="1" max="5" step="0.01"></label>' +
			'<p class="dof-reframe-buttons"><button type="button" class="button button-primary dof-reframe-save"></button> <button type="button" class="button dof-reframe-cancel"></button></p>';
		dialog.querySelector( 'h2' ).textContent = t.title;
		dialog.querySelector( '.description' ).textContent = t.hint;
		dialog.querySelector( '.dof-reframe-zoom span' ).textContent = t.zoom;
		dialog.querySelector( '.dof-reframe-save' ).textContent = t.save;
		dialog.querySelector( '.dof-reframe-cancel' ).textContent = t.cancel;
		document.body.append( dialog );

		const canvas = dialog.querySelector( 'canvas' );
		const ctx = canvas.getContext( '2d' );
		const slider = dialog.querySelector( 'input[type=range]' );
		slider.value = state.zoom;

		// Keep the circle covered: the centre cannot come closer to an edge than the circle's radius.
		function clamp() {
			state.zoom = Math.min( 5, Math.max( 1, state.zoom ) );
			const scale = base * state.zoom;
			const rx = OUT / 2 / ( w * scale );
			const ry = OUT / 2 / ( h * scale );
			state.cx = Math.min( 1 - rx, Math.max( rx, state.cx ) );
			state.cy = Math.min( 1 - ry, Math.max( ry, state.cy ) );
		}

		// Draws the framed picture on a square context of side `size`.
		function draw( c, size ) {
			const s = ( base * state.zoom * size ) / OUT;
			c.drawImage( img, size / 2 - state.cx * w * s, size / 2 - state.cy * h * s, w * s, h * s );
		}

		function render() {
			clamp();
			const size = canvas.width;
			ctx.clearRect( 0, 0, size, size );
			draw( ctx, size );
			// Darken outside the circle.
			ctx.fillStyle = 'rgba(0, 0, 0, 0.6)';
			ctx.beginPath();
			ctx.rect( 0, 0, size, size );
			ctx.arc( size / 2, size / 2, size / 2 - 2, 0, Math.PI * 2, true );
			ctx.fill();
			ctx.strokeStyle = '#fff';
			ctx.lineWidth = 2;
			ctx.beginPath();
			ctx.arc( size / 2, size / 2, size / 2 - 2, 0, Math.PI * 2 );
			ctx.stroke();
			slider.value = state.zoom;
		}

		let drag = null;
		canvas.addEventListener( 'pointerdown', ( e ) => {
			drag = { x: e.clientX, y: e.clientY };
			canvas.setPointerCapture( e.pointerId );
		} );
		canvas.addEventListener( 'pointermove', ( e ) => {
			if ( ! drag ) {
				return;
			}
			// Screen pixels → pixels of the round image → fraction of the picture.
			const scale = base * state.zoom;
			const k = OUT / canvas.getBoundingClientRect().width;
			state.cx -= ( ( e.clientX - drag.x ) * k ) / ( w * scale );
			state.cy -= ( ( e.clientY - drag.y ) * k ) / ( h * scale );
			drag = { x: e.clientX, y: e.clientY };
			render();
		} );
		canvas.addEventListener( 'pointerup', () => ( drag = null ) );
		canvas.addEventListener(
			'wheel',
			( e ) => {
				e.preventDefault();
				state.zoom *= Math.exp( -e.deltaY * 0.001 ); // About 10 % per wheel notch.
				render();
			},
			{ passive: false }
		);
		slider.addEventListener( 'input', () => {
			state.zoom = parseFloat( slider.value );
			render();
		} );

		const close = () => {
			dialog.close();
			dialog.remove();
		};
		dialog.querySelector( '.dof-reframe-cancel' ).addEventListener( 'click', close );
		dialog.addEventListener( 'cancel', close );

		dialog.querySelector( '.dof-reframe-save' ).addEventListener( 'click', async ( e ) => {
			const button = e.currentTarget;
			button.disabled = true;
			button.textContent = t.saving;
			try {
				const out = document.createElement( 'canvas' );
				out.width = OUT;
				out.height = OUT;
				const c = out.getContext( '2d' );
				c.beginPath();
				c.arc( OUT / 2, OUT / 2, OUT / 2, 0, Math.PI * 2 );
				c.clip();
				draw( c, OUT );
				const png = await new Promise( ( resolve ) => out.toBlob( resolve, 'image/png' ) );
				const body = new FormData();
				body.append( 'action', 'dropoff_files_flake_upload' );
				body.append( 'post_id', box.dataset.post );
				body.append( 'nonce', box.dataset.nonce );
				body.append( 'crop', JSON.stringify( state ) );
				body.append( 'flake', png, 'flake.png' );
				if ( file ) {
					body.append( 'original', file, file.name );
				}
				const res = await fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
				const json = await res.json().catch( () => null );
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || t.error );
				}
				// The box now shows this framing; Reframe reopens it from the same original.
				const preview = box.querySelector( '.dof-deco-preview' );
				preview.src = URL.createObjectURL( png );
				preview.hidden = false;
				box.querySelector( '.dof-deco-reframe' ).hidden = false;
				box.querySelector( '.dof-deco-remove' ).hidden = false;
				box.dataset.crop = JSON.stringify( state );
				if ( file ) {
					box.dataset.original = URL.createObjectURL( file );
				}
				const mode = box.querySelector( 'input[type=radio]:checked' );
				status( box, mode && [ 'image', 'both' ].includes( mode.value ) ? t.saved : t.savedPickMode );
				close();
			} catch ( err ) {
				window.alert( err.message || t.error );
				button.disabled = false;
				button.textContent = t.save;
			}
		} );

		dialog.showModal();
		render();
	}

	document.addEventListener( 'click', async ( e ) => {
		const box = e.target.closest( '.dof-deco' );
		if ( ! box ) {
			return;
		}
		if ( e.target.closest( '.dof-deco-choose' ) ) {
			box.querySelector( '.dof-deco-file' ).click();
		} else if ( e.target.closest( '.dof-deco-reframe' ) ) {
			try {
				frame( box, await loadImage( box.dataset.original ), JSON.parse( box.dataset.crop || 'null' ), null );
			} catch ( err ) {
				status( box, t.unreadable );
			}
		} else if ( e.target.closest( '.dof-deco-remove' ) && window.confirm( t.confirmRemove ) ) {
			const body = new URLSearchParams( { action: 'dropoff_files_flake_delete', post_id: box.dataset.post, nonce: box.dataset.nonce } );
			const res = await fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
			if ( res.ok ) {
				box.querySelector( '.dof-deco-preview' ).hidden = true;
				box.querySelector( '.dof-deco-reframe' ).hidden = true;
				box.querySelector( '.dof-deco-remove' ).hidden = true;
				box.dataset.original = '';
				status( box, '' );
			}
		}
	} );

	document.addEventListener( 'change', async ( e ) => {
		const input = e.target.closest( '.dof-deco-file' );
		if ( ! input || ! input.files.length ) {
			return;
		}
		const box = input.closest( '.dof-deco' );
		const file = input.files[ 0 ];
		input.value = '';
		try {
			frame( box, await loadImage( URL.createObjectURL( file ) ), null, file );
		} catch ( err ) {
			status( box, t.unreadable );
		}
	} );
} )();
