/**
 * Copy diagnostics: the button copies the textarea's text (SPEC F9, CORE C8). The textarea already works
 * without this script; the button stays hidden until it runs.
 */
( function () {
	'use strict';

	const __ = window.wp.i18n.__;
	const speak = window.wp.a11y.speak;
	const area = document.getElementById( 'perfserial-diagnostics' );
	const button = document.getElementById( 'perfserial-copy' );
	if ( ! area || ! button ) {
		return;
	}

	// The textarea is selected so the owner can press Ctrl+C or Cmd+C when the clipboard API is refused.
	function fallback() {
		area.focus();
		area.select();
		speak(
			__( 'Press Ctrl+C or Cmd+C to copy.', 'performant-serial-numbers' )
		);
	}

	button.hidden = false;
	button.addEventListener( 'click', function () {
		if ( ! navigator.clipboard || ! navigator.clipboard.writeText ) {
			fallback();
			return;
		}
		navigator.clipboard.writeText( area.value ).then( function () {
			speak( __( 'Copied.', 'performant-serial-numbers' ) );
		}, fallback );
	} );
} )();
