/**
 * Review update screen: the "Hide unchanged blocks" switch. Without this script each group of unchanged blocks still
 * opens on its own; the switch shows only when the script runs. The choice is not saved.
 *
 * @package PerfLocale
 */
( function () {
	'use strict';

	/**
	 * Wire one switch to the groups of unchanged blocks in the Content section.
	 *
	 * @param {HTMLElement} box The switch's label.
	 */
	function init( box ) {
		var input   = box.querySelector( 'input[type="checkbox"]' );
		var content = document.querySelector( '[data-perflocale-review-content]' );
		var live    = document.querySelector( '[data-perflocale-review-live]' );

		if ( ! input || ! content ) {
			return;
		}

		var groups = content.querySelectorAll( 'details.perflocale-review-same, .perflocale-review-block.is-same > details' );

		if ( ! groups.length ) {
			return;
		}

		// One group opened by hand: the switch says so.
		function sync() {
			input.checked = ! Array.prototype.some.call( groups, function ( group ) {
				return group.open;
			} );
		}

		box.hidden = false;
		sync();
		Array.prototype.forEach.call( groups, function ( group ) {
			group.addEventListener( 'toggle', sync );
		} );
		input.addEventListener( 'change', function () {
			Array.prototype.forEach.call( groups, function ( group ) {
				group.open = ! input.checked;
			} );

			if ( live ) {
				live.textContent = box.getAttribute( input.checked ? 'data-perflocale-review-hidden' : 'data-perflocale-review-shown' ) || '';
			}
		} );
	}

	function boot() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-perflocale-review-hide]' ), init );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
