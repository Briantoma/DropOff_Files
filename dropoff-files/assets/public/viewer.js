/**
 * DropOff Files picture viewer, shared by the drop-off page and the admin's Files box.
 * Shows one picture large with its name, position and comment; ‹ › buttons, the left and right
 * arrow keys and a swipe on a phone go to the previous or next one (wrapping around); Esc,
 * × or a click outside the arrows closes it. Vanilla JS, no dependency.
 *
 *   const viewer = window.dropoffViewer( { picture, previous, next, close } ); // Labels.
 *   viewer.open( [ { src, name, comment } ], index );
 *
 * With save (and the labels commentHint, saved), the comment is a text box saved on change:
 * save( item, text ) resolves to the comment as stored.
 */
( function () {
	'use strict';

	window.dropoffViewer = function ( labels, save ) {
		let dialog = null;
		let items = [];
		let index = 0;
		let swiped = false;

		function part( selector ) {
			return dialog.querySelector( selector );
		}

		function build() {
			dialog = document.createElement( 'dialog' );
			dialog.className = 'dof-viewer';
			dialog.setAttribute( 'aria-label', labels.picture );
			dialog.innerHTML =
				'<button type="button" class="dof-viewer-nav dof-viewer-prev">‹</button>' +
				'<figure><img alt=""><figcaption>' +
				'<span class="dof-viewer-name"></span> <span class="dof-viewer-count"></span>' +
				( save
					? '<textarea class="dof-viewer-edit" rows="2" maxlength="500"></textarea><span class="dof-viewer-saved"></span>'
					: '<span class="dof-viewer-comment"></span>' ) +
				'</figcaption></figure>' +
				'<button type="button" class="dof-viewer-nav dof-viewer-next">›</button>' +
				'<button type="button" class="dof-viewer-close">×</button>';
			part( '.dof-viewer-prev' ).setAttribute( 'aria-label', labels.previous );
			part( '.dof-viewer-next' ).setAttribute( 'aria-label', labels.next );
			part( '.dof-viewer-close' ).setAttribute( 'aria-label', labels.close );
			part( 'img' ).draggable = false; // A mouse swipe would otherwise drag the picture away.
			if ( save ) {
				const edit = part( '.dof-viewer-edit' );
				edit.placeholder = labels.commentHint;
				edit.setAttribute( 'aria-label', labels.commentHint );
				// Change fires on blur, before an arrow click moves on: edit.item is still this picture.
				edit.addEventListener( 'change', async () => {
					const item = edit.item;
					const hint = part( '.dof-viewer-saved' );
					try {
						item.comment = await save( item, edit.value );
						hint.textContent = labels.saved;
					} catch ( err ) {
						hint.textContent = err.message;
					}
					setTimeout( () => ( hint.textContent = '' ), 2000 );
				} );
			}

			dialog.addEventListener( 'click', ( e ) => {
				if ( e.target.closest( '.dof-viewer-edit' ) ) {
					return; // Typing a comment, not closing.
				}
				if ( swiped ) {
					swiped = false; // The end of a swipe is not a click.
					return;
				}
				if ( e.target.closest( '.dof-viewer-prev' ) ) {
					go( -1 );
				} else if ( e.target.closest( '.dof-viewer-next' ) ) {
					go( 1 );
				} else {
					dialog.close();
				}
			} );
			dialog.addEventListener( 'keydown', ( e ) => {
				if ( e.target.closest( '.dof-viewer-edit' ) ) {
					return; // The arrows move the cursor in the comment.
				}
				if ( 'ArrowLeft' === e.key ) {
					e.preventDefault();
					go( -1 );
				} else if ( 'ArrowRight' === e.key ) {
					e.preventDefault();
					go( 1 );
				}
			} );
			let start = null;
			dialog.addEventListener( 'pointerdown', ( e ) => ( start = e.target.closest( '.dof-viewer-edit' ) ? null : { x: e.clientX, y: e.clientY } ) );
			dialog.addEventListener( 'pointercancel', () => ( start = null ) );
			dialog.addEventListener( 'pointerup', ( e ) => {
				if ( ! start ) {
					return;
				}
				const dx = e.clientX - start.x;
				const dy = e.clientY - start.y;
				start = null;
				if ( Math.abs( dx ) > 50 && Math.abs( dx ) > Math.abs( dy ) ) {
					swiped = true;
					go( dx < 0 ? 1 : -1 ); // Swipe left: next, as on a phone's photo app.
				}
			} );
			document.body.append( dialog );
		}

		function show() {
			const item = items[ index ];
			const img = part( 'img' );
			// Hidden until loaded: the browser would otherwise keep showing the previous picture
			// under the new name while a large original arrives.
			if ( img.getAttribute( 'src' ) !== item.src ) {
				img.style.visibility = 'hidden';
				img.onload = () => ( img.style.visibility = '' );
				img.src = item.src;
			}
			img.alt = item.name;
			part( '.dof-viewer-name' ).textContent = item.name;
			part( '.dof-viewer-count' ).textContent = items.length > 1 ? index + 1 + ' / ' + items.length : '';
			if ( save ) {
				const edit = part( '.dof-viewer-edit' );
				edit.item = item;
				edit.value = item.comment || '';
			} else {
				part( '.dof-viewer-comment' ).textContent = item.comment || '';
				part( '.dof-viewer-comment' ).hidden = ! item.comment;
			}
			part( '.dof-viewer-prev' ).hidden = items.length < 2;
			part( '.dof-viewer-next' ).hidden = items.length < 2;
			// The neighbours start loading now, so the next arrow shows them at once.
			[ -1, 1 ].forEach( ( d ) => ( new Image().src = items[ ( index + d + items.length ) % items.length ].src ) );
		}

		function go( delta ) {
			index = ( index + delta + items.length ) % items.length;
			show();
		}

		return {
			open( list, at ) {
				if ( ! list.length ) {
					return;
				}
				if ( ! dialog ) {
					build();
				}
				items = list;
				index = Math.max( 0, at );
				show();
				if ( ! dialog.open ) {
					dialog.showModal();
				}
			},
		};
	};
} )();
