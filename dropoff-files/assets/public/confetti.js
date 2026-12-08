/**
 * DropOff Files public page: what falls behind the content, chosen per drop-off: confetti,
 * a round image rolling down like snowflakes, both, or nothing. A canvas under everything,
 * never in the way of taps. Off for visitors who ask for reduced motion; the browser pauses
 * it in background tabs (requestAnimationFrame).
 */
( function () {
	'use strict';

	const dataEl = document.getElementById( 'dof-data' );
	const deco = ( dataEl && JSON.parse( dataEl.textContent ).decoration ) || { mode: 'confetti', image: '' };
	if ( 'none' === deco.mode || window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
		return;
	}
	const withConfetti = 'confetti' === deco.mode || 'both' === deco.mode;
	let flake = null; // The round image, once loaded.
	if ( deco.image ) {
		const img = new Image();
		img.onload = () => ( flake = img );
		img.src = deco.image;
	}

	const COLORS = [ '#ff5e7e', '#ffd166', '#06d6a0', '#4cc9f0', '#b388ff', '#ff9f1c' ];
	const canvas = document.createElement( 'canvas' );
	canvas.className = 'dof-confetti';
	canvas.setAttribute( 'aria-hidden', 'true' );
	document.body.prepend( canvas );
	const ctx = canvas.getContext( '2d' );
	let width = 0;
	let height = 0;
	let pieces = [];

	function piece( anywhere, round ) {
		if ( round ) {
			const size = 28 + Math.random() * 20;
			return {
				round: true,
				x: Math.random() * width,
				y: anywhere ? Math.random() * height : -size,
				size,
				fall: 0.5 + Math.random() * 0.7,
				sway: Math.random() * Math.PI * 2,
				swaySpeed: 0.008 + Math.random() * 0.012,
				spin: Math.random() * Math.PI * 2,
				// Rolling: it turns in the direction it drifts.
				spinSpeed: ( 0.01 + Math.random() * 0.025 ) * ( Math.random() < 0.5 ? -1 : 1 ),
			};
		}
		return {
			x: Math.random() * width,
			y: anywhere ? Math.random() * height : -20,
			w: 5 + Math.random() * 6,
			h: 8 + Math.random() * 8,
			color: COLORS[ Math.floor( Math.random() * COLORS.length ) ],
			fall: 0.4 + Math.random() * 0.9, // Pixels per frame: a gentle drift.
			sway: Math.random() * Math.PI * 2,
			swaySpeed: 0.01 + Math.random() * 0.02,
			spin: Math.random() * Math.PI,
			spinSpeed: ( Math.random() - 0.5 ) * 0.08,
		};
	}

	function resize() {
		const ratio = window.devicePixelRatio || 1;
		width = window.innerWidth;
		height = window.innerHeight;
		canvas.width = width * ratio;
		canvas.height = height * ratio;
		ctx.setTransform( ratio, 0, 0, ratio, 0, 0 );
		// Confetti: one piece per 25 px of width; round images: one per 60 px (fewer, bigger).
		// Sparse on a phone, never crowded.
		const confetti = withConfetti ? Math.min( 70, Math.round( width / 25 ) ) : 0;
		const rounds = deco.image ? Math.min( 30, Math.round( width / 60 ) ) : 0;
		pieces = pieces.filter( ( p ) => ! p.round ).slice( 0, confetti ).concat( pieces.filter( ( p ) => p.round ).slice( 0, rounds ) );
		while ( pieces.filter( ( p ) => ! p.round ).length < confetti ) {
			pieces.push( piece( true, false ) );
		}
		while ( pieces.filter( ( p ) => p.round ).length < rounds ) {
			pieces.push( piece( true, true ) );
		}
	}

	function frame() {
		ctx.clearRect( 0, 0, width, height );
		for ( const p of pieces ) {
			p.sway += p.swaySpeed;
			p.spin += p.spinSpeed;
			p.y += p.fall;
			p.x += Math.sin( p.sway ) * 0.6;
			if ( p.y > height + ( p.round ? p.size : 20 ) ) {
				Object.assign( p, piece( false, p.round ) );
			}
			if ( p.round ) {
				if ( flake ) {
					ctx.save();
					ctx.translate( p.x, p.y );
					ctx.rotate( p.spin );
					ctx.drawImage( flake, -p.size / 2, -p.size / 2, p.size, p.size );
					ctx.restore();
				}
				continue;
			}
			ctx.save();
			ctx.translate( p.x, p.y );
			ctx.rotate( p.spin );
			// Flipping in 3D, faked by squeezing the width.
			ctx.scale( Math.cos( p.sway * 2 ), 1 );
			ctx.fillStyle = p.color;
			ctx.fillRect( -p.w / 2, -p.h / 2, p.w, p.h );
			ctx.restore();
		}
		window.requestAnimationFrame( frame );
	}

	window.addEventListener( 'resize', resize );
	resize();
	window.requestAnimationFrame( frame );
} )();
