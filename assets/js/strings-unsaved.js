/**
 * Strings screen: a typed, unsaved translation is not lost without a question. Every way out asks (a link, paging, search,
 * Scan, Import, closing the tab); only the grid's own save does not. What that save did not take stands in its cell again.
 */
( function () {
	'use strict';

	var saving = false;

	// `defaultValue` is what the server printed.
	function dirty() {
		return Array.prototype.some.call( document.querySelectorAll( '.perflocale-str-input' ), function ( input ) {
			return input.value !== input.defaultValue;
		} );
	}

	window.perflocaleStrEdits = { dirty: dirty };

	// The edited cells of the last save, for the page that follows it in this tab.
	var KEY = 'perflocale-strings-typed:' + window.location.pathname;

	// Each cell with its name; the further plural forms of a cell share one name and are counted.
	function cells() {
		var seen = {};

		return Array.prototype.map.call( document.querySelectorAll( '.perflocale-str-input' ), function ( input ) {
			seen[ input.name ] = ( seen[ input.name ] || 0 ) + 1;

			return { id: input.name + '#' + seen[ input.name ], input: input };
		} );
	}

	function keep() {
		var typed = {};

		cells().forEach( function ( cell ) {
			if ( cell.input.value !== cell.input.defaultValue ) {
				typed[ cell.id ] = [ cell.input.defaultValue, cell.input.value ];
			}
		} );

		try {
			window.sessionStorage.setItem( KEY, JSON.stringify( typed ) );
		} catch ( e ) {} // No storage: the notice still names the cells.
	}

	// A cell that shows what it showed before the save was not saved; one that shows another text was, or someone changed it.
	function restore() {
		var typed = null;

		try {
			typed = JSON.parse( window.sessionStorage.getItem( KEY ) );
			window.sessionStorage.removeItem( KEY );
		} catch ( e ) {}

		cells().forEach( function ( cell ) {
			var was = typed && typed[ cell.id ];

			if ( was && was[ 0 ] === cell.input.defaultValue && cell.input.value === cell.input.defaultValue ) {
				cell.input.value = was[ 1 ];
				// strings-validate.js asks the save's own check and says why.
				cell.input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		} );
	}

	restore();

	// Bubbling to the window: every handler that may stop the save has run.
	window.addEventListener( 'submit', function ( ev ) {
		saving = 'perflocale-str-save-form' === ( ev.target && ev.target.id ) && ! ev.defaultPrevented;

		if ( saving ) {
			keep();
		}
	} );

	window.addEventListener( 'beforeunload', function ( ev ) {
		// For the save's own navigation only: one that does not happen leaves the question on.
		if ( saving ) {
			saving = false;
			return;
		}

		if ( dirty() ) {
			ev.preventDefault();
			ev.returnValue = ''; // Required by Chrome for the native prompt.
		}
	} );
}() );
