/**
 * PerfLocale - Settings > URL Bases: "Fill in suggestions" copies each field's suggestion
 * (data-perflocale-suggest) into the fields that are empty, never into a field with a value.
 * Ticking "Use the translated URL bases" on a page that loaded with it off does the same once.
 * Nothing is saved until Save Changes. Without JavaScript the link reloads the tab filled.
 * The button stays enabled: a click with nothing left to fill only says so.
 */
( function () {
	'use strict';

	function fire( el, type ) {
		var ev;

		try {
			ev = new window.Event( type, { bubbles: true } );
		} catch ( e ) {
			return;
		}

		el.dispatchEvent( ev );
	}

	function fill() {
		var fields = document.querySelectorAll( 'input[data-perflocale-suggest]' );
		var first = null, n = 0, i;

		for ( i = 0; i < fields.length; i++ ) {
			if ( '' === String( fields[ i ].value ).trim() ) {
				fields[ i ].value = fields[ i ].getAttribute( 'data-perflocale-suggest' ) || '';
				fire( fields[ i ], 'input' );
				fire( fields[ i ], 'change' );
				first = first || fields[ i ];
				n++;
			}
		}

		return { n: n, first: first };
	}

	function boot() {
		var btn = document.getElementById( 'perflocale-ub-fill' );
		var status = document.getElementById( 'perflocale-ub-fill-status' );
		var on = document.querySelector( 'input[name="ub[on]"]' );
		var autoDone = false;

		if ( ! btn ) {
			return;
		}

		btn.addEventListener( 'click', function ( e ) {
			var texts, done;

			e.preventDefault();
			done = fill();

			try {
				texts = JSON.parse( btn.getAttribute( 'data-perflocale-done' ) || '{}' );
			} catch ( err ) {
				texts = {};
			}

			if ( status ) {
				status.textContent = texts[ done.n ] || '';
			}

			if ( done.first ) {
				done.first.focus();
			}
		} );

		// Focus stays on the checkbox: the note is announced by the live region.
		if ( on && ! on.checked ) {
			on.addEventListener( 'change', function () {
				if ( ! on.checked || autoDone ) {
					return;
				}

				autoDone = true;

				if ( fill().n > 0 && status ) {
					status.textContent = btn.getAttribute( 'data-perflocale-on-note' ) || '';
				}
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
