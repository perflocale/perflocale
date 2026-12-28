/**
 * Help tips of the PerfLocale admin pages: Escape hides the open tip until the pointer or focus leaves its control (WCAG 1.4.13).
 * A tip opens above its control when it fits under the admin bar, else below, shifted sideways to stay in the window.
 */
( function () {
	'use strict';

	var GAP    = 4;
	var EDGE   = 8;
	var tips   = Array.prototype.slice.call( document.querySelectorAll( '[data-perflocale-help]' ) );
	var queued = false;

	var isOpen = function ( help ) {
		var area = help.parentElement || help;

		return area.matches( ':hover' ) || area.contains( document.activeElement );
	};

	var place = function ( help ) {
		var tip  = help.querySelector( '.perflocale-ui-help__tip' );
		var area = help.parentElement || help;

		if ( ! tip ) {
			return;
		}

		tip.style.setProperty( '--perflocale-ui-tip-shift', '0px' );

		var box  = area.getBoundingClientRect();
		var rect = tip.getBoundingClientRect();

		// Not shown (Escape, or no style yet): nothing to measure.
		if ( ! rect.height ) {
			return;
		}

		var bar   = document.getElementById( 'wpadminbar' );
		var limit = bar ? Math.max( 0, bar.getBoundingClientRect().bottom ) : 0;
		var shift = 0;

		help.classList.toggle( 'is-below', box.top - rect.height - GAP < limit );

		if ( rect.right > window.innerWidth - EDGE ) {
			shift = window.innerWidth - EDGE - rect.right;
		}

		if ( rect.left + shift < EDGE ) {
			shift = EDGE - rect.left;
		}

		tip.style.setProperty( '--perflocale-ui-tip-shift', shift + 'px' );
	};

	var refresh = function () {
		if ( queued ) {
			return;
		}

		queued = true;
		window.requestAnimationFrame( function () {
			queued = false;
			tips.filter( isOpen ).forEach( place );
		} );
	};

	tips.forEach( function ( help ) {
		var area  = help.parentElement || help;
		var reset = function () {
			help.classList.remove( 'is-hidden' );
		};

		area.addEventListener( 'mouseleave', reset );
		area.addEventListener( 'focusout', reset );
		area.addEventListener( 'mouseenter', function () {
			place( help );
		} );
		// The tip of a button's form shows only on the icon: the form's own mouseenter found nothing to measure.
		help.addEventListener( 'mouseenter', function () {
			place( help );
		} );
		area.addEventListener( 'focusin', function () {
			place( help );
		} );
	} );

	window.addEventListener( 'scroll', refresh, true );
	window.addEventListener( 'resize', refresh );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' !== event.key ) {
			return;
		}

		tips.forEach( function ( help ) {
			if ( isOpen( help ) ) {
				help.classList.add( 'is-hidden' );
			}
		} );
	} );
}() );
