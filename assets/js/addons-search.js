/**
 * Integrations page - instant search over the cards' name, description and category.
 *
 * The server renders the cards of the chosen status and category (a ?s= miss with `hidden`); this only toggles
 * `hidden` and reads text with textContent.
 */
( function () {
	'use strict';

	var input = document.getElementById( 'perflocale-addons-search-input' );
	var live  = document.getElementById( 'perflocale-addons-search-count' );
	var empty = document.getElementById( 'perflocale-addons-search-empty' );
	var i18n  = window.wp && window.wp.i18n;

	if ( ! input || ! live || ! empty || ! i18n ) {
		return;
	}

	// The same folding as AddonsPage::search_fold(): lowercase, every sigma as σ, space/tab/line-break runs as one space, trimmed.
	// Native case mapping: a few rare code points (28 in Unicode 17) fold differently from the server's fixed table.
	function fold( text ) {
		return text.toLowerCase().replace( /\u03C2/g, '\u03C3' ).replace( /[\t\n\r ]+/g, ' ' ).replace( /^ | $/g, '' );
	}

	var cards = Array.prototype.slice.call( document.querySelectorAll( '[data-perflocale-addon-card]' ) );
	var texts = cards.map( function ( card ) {
		return Array.prototype.map.call( card.querySelectorAll( '[data-perflocale-search-text]' ), function ( el ) {
			return fold( el.textContent );
		} );
	} );
	var timer = 0;

	function apply() {
		var term  = fold( input.value );
		var shown = 0;

		cards.forEach( function ( card, i ) {
			// A plain substring of one text, so a term never spans two.
			var match = '' === term || texts[ i ].some( function ( text ) {
				return -1 !== text.indexOf( term );
			} );

			card.hidden = ! match;
			shown += match ? 1 : 0;
		} );

		empty.hidden = '' === term || shown > 0;

		// Announce once typing pauses, not on every key.
		window.clearTimeout( timer );
		timer = window.setTimeout( function () {
			live.textContent = '' === term
				? ''
				/* translators: %d: number of integrations shown */
				: i18n.sprintf( i18n._n( '%d integration shown', '%d integrations shown', shown, 'perflocale' ), shown );
		}, 400 );
	}

	input.addEventListener( 'input', apply );
	input.addEventListener( 'search', apply );
}() );
