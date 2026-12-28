/**
 * Shared admin progressive enhancement helpers, delegated at document
 * level so they cover elements added after page load.
 *
 * Triggered via data attributes (no inline JS in PHP - keeps the plugin
 * compliant with the no-inline-scripts repo rule):
 *
 *   data-perflocale-confirm="message", with data-perflocale-confirm-title and data-perflocale-confirm-button
 *     Intercepts clicks (anchors / buttons) and asks in the plugin's dialog
 *     (confirm-dialog.js); a Yes repeats the click. Empty value: no question.
 *
 *   data-perflocale-copy="text"
 *     Copies the attribute value to the clipboard on click / Enter / Space.
 *     Flashes a brief background color to confirm the copy. Silent
 *     fallback when navigator.clipboard is unavailable. Pair with
 *     role="button" + tabindex="0" on non-button host elements.
 *
 *   data-perflocale-submit-busy="busy text"
 *     On click of a form submit button, sets textContent to the
 *     attribute value (or "…" if empty), disables the button, and
 *     submits the parent form. Prevents double-submit on slow handlers.
 *
 *   <details data-perflocale-popover>
 *     Closes on a click outside it and on Escape (the focus returns to its
 *     <summary> when it was inside). Native <details> handles the toggle.
 *
 *   <fieldset data-perflocale-col-action>
 *     Screen Options "Language Columns" (Strings and Translations screens):
 *     the second function below.
 *
 *   data-perflocale-post="nonce"
 *     A link to a POST-only action (Content ReSync): a plain click posts its address with the nonce as `_wpnonce`,
 *     once until the page is shown again; another origin or a modified click is left to the browser.
 */
( function () {
	'use strict';

	// The element whose repeated click is the answered one.
	var confirmed = null;

	function bindConfirm() {
		document.addEventListener( 'click', function ( e ) {
			var el = e.target.closest( '[data-perflocale-confirm]' );
			if ( ! el ) {
				return;
			}
			var message = el.getAttribute( 'data-perflocale-confirm' );
			if ( ! message || confirmed === el ) {
				confirmed = null;
				return;
			}
			e.preventDefault();
			e.stopImmediatePropagation();
			if ( typeof window.perflocaleConfirm !== 'function' ) {
				return;
			}
			window.perflocaleConfirm( message, {
				danger: el.hasAttribute( 'data-perflocale-danger' ),
				title: el.getAttribute( 'data-perflocale-confirm-title' ) || '',
				confirm: el.getAttribute( 'data-perflocale-confirm-button' ) || '',
			} ).then( function ( yes ) {
				if ( yes ) {
					confirmed = el;
					el.click();
				}
			} );
		}, true );
	}

	function flash( el ) {
		var original = el.style.background;
		el.style.background = '#dcfce7';
		setTimeout( function () {
			el.style.background = original;
		}, 800 );
	}

	function copyTarget( el ) {
		var value = el.getAttribute( 'data-perflocale-copy' );
		if ( ! value || ! navigator.clipboard || ! navigator.clipboard.writeText ) {
			return;
		}
		navigator.clipboard.writeText( value ).then( function () {
			flash( el );
		} ).catch( function () {
			// Silent - user can still select+copy manually.
		} );
	}

	function bindClipboard() {
		document.addEventListener( 'click', function ( e ) {
			var el = e.target.closest( '[data-perflocale-copy]' );
			if ( el ) {
				copyTarget( el );
			}
		} );

		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key !== 'Enter' && e.key !== ' ' ) {
				return;
			}
			var el = e.target.closest( '[data-perflocale-copy]' );
			if ( el ) {
				e.preventDefault();
				copyTarget( el );
			}
		} );
	}

	// Keeps each busy button's original inner markup (e.g. a dashicon <span>)
	// so a restore can bring it back instead of leaving the bare busy text.
	var submitBusyOriginal = new WeakMap();

	function restoreSubmitBusy( el ) {
		if ( submitBusyOriginal.has( el ) ) {
			el.innerHTML = submitBusyOriginal.get( el );
			submitBusyOriginal.delete( el );
		}
		el.disabled = false;
	}

	function bindSubmitBusy() {
		// A form.submit() whose navigation never completes would otherwise
		// strand the button disabled with its label swapped and its icon gone.
		// pageshow fires when the browser restores the frozen page from
		// bfcache (Back navigation) - the common way such a button reappears.
		window.addEventListener( 'pageshow', function () {
			var busy = document.querySelectorAll( '[data-perflocale-submit-busy]' );
			for ( var i = 0; i < busy.length; i++ ) {
				restoreSubmitBusy( busy[ i ] );
			}
		} );

		document.addEventListener( 'click', function ( e ) {
			var el = e.target.closest( '[data-perflocale-submit-busy]' );
			if ( ! el || ! el.form || el.disabled ) {
				return;
			}
			if ( ! submitBusyOriginal.has( el ) ) {
				submitBusyOriginal.set( el, el.innerHTML );
			}
			el.textContent = el.getAttribute( 'data-perflocale-submit-busy' ) || '…';
			el.disabled = true;

			// An unsaved-changes guard can cancel the navigation ("Stay"), which
			// fires no pageshow - the button would stay disabled with its icon
			// gone until a manual reload. A cancelled navigation never sent the
			// request, so re-enabling is safe there; pagehide cancels the timer
			// whenever the page really is leaving, so a committed navigation
			// keeps the busy state until it unloads.
			var revive = window.setTimeout( function () {
				restoreSubmitBusy( el );
			}, 3000 );

			window.addEventListener(
				'pagehide',
				function () {
					window.clearTimeout( revive );
				},
				{ once: true }
			);

			el.form.submit();
		} );
	}

	function popovers() {
		return document.querySelectorAll( 'details[data-perflocale-popover]' );
	}

	function bindPopovers() {
		document.addEventListener( 'click', function ( e ) {
			popovers().forEach( function ( d ) {
				if ( d.open && ! d.contains( e.target ) ) {
					d.open = false;
				}
			} );
		} );

		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key !== 'Escape' ) {
				return;
			}
			popovers().forEach( function ( d ) {
				if ( d.open ) {
					var s = d.querySelector( 'summary' );
					var refocus = d.contains( document.activeElement );
					d.open = false;
					if ( refocus && s ) {
						s.focus();
					}
				}
			} );
		} );
	}

	// Set while a posted link's navigation is under way.
	var posting = false;

	function bindPostLinks() {
		window.addEventListener( 'pageshow', function () {
			posting = false;
		} );

		document.addEventListener( 'click', function ( e ) {
			var el = e.target.closest( 'a[data-perflocale-post]' );
			if ( ! el || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
				return;
			}
			var url = new URL( el.href, window.location.href );
			if ( url.origin !== window.location.origin ) {
				return;
			}
			e.preventDefault();
			if ( posting ) {
				return;
			}
			posting = true;

			var form = document.createElement( 'form' );
			var field = document.createElement( 'input' );
			form.method = 'post';
			form.action = url.href;
			form.hidden = true;
			field.type = 'hidden';
			field.name = '_wpnonce';
			field.value = el.getAttribute( 'data-perflocale-post' ) || '';
			form.appendChild( field );
			document.body.appendChild( form );

			// A navigation an unsaved-changes guard cancels ("Stay") fires no
			// pageshow: as with submit-busy, the link works again after 3 s
			// unless the page is leaving.
			var revive = window.setTimeout( function () {
				posting = false;
			}, 3000 );

			window.addEventListener(
				'pagehide',
				function () {
					window.clearTimeout( revive );
				},
				{ once: true }
			);

			form.submit();
		} );
	}

	function init() {
		bindConfirm();
		bindClipboard();
		bindSubmitBusy();
		bindPopovers();
		bindPostLinks();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

/*
 * Screen Options "Language Columns" on the Strings and Translations screens:
 * a checkbox shows or hides that language's column at once and saves the
 * hidden list over admin-ajax. The fieldset carries the AJAX action
 * (data-perflocale-col-action) and its nonce (data-perflocale-col-nonce); a
 * checkbox with data-meta-key sends that key too. No fieldset, nothing runs.
 */
( function () {
	'use strict';

	document.querySelectorAll( 'fieldset[data-perflocale-col-action]' ).forEach( function ( fieldset ) {
		var action = fieldset.getAttribute( 'data-perflocale-col-action' );
		var nonce = fieldset.getAttribute( 'data-perflocale-col-nonce' );
		var boxes = fieldset.querySelectorAll( '.perflocale-col-toggle' );

		boxes.forEach( function ( cb ) {
			cb.addEventListener( 'change', function () {
				var hidden = [];
				boxes.forEach( function ( c ) {
					if ( ! c.checked ) {
						hidden.push( c.value );
					}
				} );

				var fd = new FormData();
				fd.append( 'action', action );
				fd.append( '_wpnonce', nonce );
				var metaKey = cb.getAttribute( 'data-meta-key' );
				if ( metaKey ) {
					fd.append( 'meta_key', metaKey );
				}
				fd.append( 'hidden', JSON.stringify( hidden ) );
				fetch( window.ajaxurl, { method: 'POST', body: fd } );

				var slug = this.value;
				document.querySelectorAll( "[data-perflocale-lang-col='" + slug + "']" ).forEach( function ( el ) {
					el.style.display = cb.checked ? '' : 'none';
				} );
			} );
		} );
	} );
}() );

/*
 * Tab strips with a "More" menu: the Settings sections (nav.perflocale-settings-tabs) and the plugin menu row of the
 * other screens (nav.perflocale-nav-tabs). One row; the tabs that do not fit go into "More".
 *
 * The active tab never moves into the menu. Widths are measured while every tab sits in the row, again only when the
 * tab font or padding changes (a breakpoint), so a resize only moves tabs and the row does not jump. Without this
 * script the tabs wrap (admin-core.css).
 */
( function () {
	'use strict';

	/**
	 * Which tabs stay in the row.
	 *
	 * @param {number[]} widths Tab widths, in order.
	 * @param {number}   avail  Room for the tabs.
	 * @param {number}   moreW  Width of the "More" button.
	 * @param {number}   active Index of the active tab, -1 for none.
	 * @return {boolean[]} True for a tab that stays in the row.
	 */
	function split( widths, avail, moreW, active ) {
		var total = 0;
		var keep  = [];
		var i;

		for ( i = 0; i < widths.length; i++ ) {
			total  += widths[ i ];
			keep[ i ] = true;
		}

		if ( total <= avail ) {
			return keep;
		}

		var budget = avail - moreW - ( active >= 0 ? widths[ active ] : 0 );
		var full   = false;

		for ( i = 0; i < widths.length; i++ ) {
			if ( i === active ) {
				continue;
			}

			// Once one tab does not fit, the later ones go too, so the menu keeps the tab order.
			if ( ! full && widths[ i ] <= budget ) {
				budget -= widths[ i ];
			} else {
				full      = true;
				keep[ i ] = false;
			}
		}

		return keep;
	}

	/**
	 * The menu item a key moves to.
	 *
	 * @param {string} key   KeyboardEvent.key.
	 * @param {number} index Current item, -1 for none.
	 * @param {number} count Number of items.
	 * @return {number} Index, or -1 for a key the menu does not handle.
	 */
	function step( key, index, count ) {
		if ( count < 1 ) {
			return -1;
		}

		switch ( key ) {
			case 'ArrowDown':
				return ( index + 1 ) % count;
			case 'ArrowUp':
				return index <= 0 ? count - 1 : index - 1;
			case 'Home':
				return 0;
			case 'End':
				return count - 1;
		}

		return -1;
	}

	window.perflocaleTabStrip = { split: split, step: step };

	if ( typeof document === 'undefined' || ! document.querySelector ) {
		return;
	}

	/**
	 * Builds the "More" menu of one strip.
	 *
	 * @param {Element} nav   The strip; its data-more-label is the button text.
	 * @param {string}  block Its class, the prefix of the row, button and menu classes.
	 * @return {void}
	 */
	function strip( nav, block ) {
		var row   = nav.querySelector( '.' + block + '__items' );
		var label = nav.getAttribute( 'data-more-label' );

		if ( ! row || ! label ) {
			return;
		}

		var help   = nav.querySelector( '.perflocale-help-tab' );
		var tabs   = Array.prototype.slice.call( row.querySelectorAll( 'a.nav-tab' ) );
		var active = -1;

		tabs.forEach( function ( tab, i ) {
			if ( tab.classList.contains( 'nav-tab-active' ) ) {
				active = i;
			}
		} );

		var wrap   = document.createElement( 'div' );
		var button = document.createElement( 'button' );
		var arrow  = document.createElement( 'span' );
		var menu   = document.createElement( 'div' );

		wrap.className   = block + '__more';
		button.type      = 'button';
		button.className = 'nav-tab ' + block + '__more-button';
		button.id        = block + '-more';
		button.setAttribute( 'aria-haspopup', 'true' );
		button.setAttribute( 'aria-expanded', 'false' );
		button.setAttribute( 'aria-controls', block + '-menu' );
		button.appendChild( document.createTextNode( label ) );
		arrow.className = 'dashicons dashicons-arrow-down-alt2';
		arrow.setAttribute( 'aria-hidden', 'true' );
		button.appendChild( arrow );
		menu.className = block + '__menu';
		menu.id        = block + '-menu';
		menu.setAttribute( 'role', 'menu' );
		menu.setAttribute( 'aria-labelledby', button.id );
		menu.hidden = true;
		wrap.appendChild( button );
		wrap.appendChild( menu );
		row.appendChild( wrap );

		// The one-row CSS keys on this class, not on .js: if this script never runs, the tabs wrap and stay reachable.
		nav.classList.add( 'has-more-menu' );

		var widths = null;
		var moreW  = 0;
		var shown  = null;
		var font   = '';

		// Tab font and padding: they change at a breakpoint, and the widths with them.
		function metrics() {
			if ( ! window.getComputedStyle ) {
				return '';
			}

			var cs = window.getComputedStyle( button );

			return cs.fontSize + ' ' + cs.paddingLeft + ' ' + cs.paddingRight;
		}

		function measure() {
			tabs.forEach( function ( tab ) {
				row.insertBefore( tab, wrap );
			} );
			wrap.hidden = false;
			widths      = tabs.map( function ( tab ) {
				return Math.ceil( tab.getBoundingClientRect().width );
			} );
			moreW       = Math.ceil( button.getBoundingClientRect().width );
			font        = metrics();
			shown       = null;
		}

		function close( focusButton ) {
			menu.hidden = true;
			button.setAttribute( 'aria-expanded', 'false' );

			if ( focusButton ) {
				button.focus();
			}
		}

		function open( focusIndex ) {
			var items = menu.querySelectorAll( 'a' );

			menu.classList.remove( 'is-start' );
			menu.hidden = false;
			button.setAttribute( 'aria-expanded', 'true' );

			// The menu hangs from the button's end edge; when that pushes it past the strip's start, it hangs from the start edge.
			if ( window.getComputedStyle ) {
				var m   = menu.getBoundingClientRect();
				var n   = nav.getBoundingClientRect();
				var rtl = window.getComputedStyle( nav ).direction === 'rtl';

				if ( rtl ? m.right > n.right : m.left < n.left ) {
					menu.classList.add( 'is-start' );
				}
			}

			if ( focusIndex !== null && items.length ) {
				items[ focusIndex < 0 ? items.length - 1 : focusIndex ].focus();
			}
		}

		function layout() {
			// Hidden (the Settings strip below 782px): nothing to fit.
			if ( ! nav.offsetWidth ) {
				return;
			}

			if ( ! widths || widths.indexOf( 0 ) !== -1 || metrics() !== font ) {
				measure();
			}

			var avail = nav.clientWidth - ( help ? Math.ceil( help.getBoundingClientRect().width ) : 0 ) - 1;
			var keep  = split( widths, avail, moreW, active );
			var key   = keep.join( ',' );

			if ( key === shown ) {
				return;
			}

			shown = key;
			close( false );

			tabs.forEach( function ( tab, i ) {
				if ( keep[ i ] ) {
					tab.removeAttribute( 'role' );
					tab.removeAttribute( 'tabindex' );
					row.insertBefore( tab, wrap );
				} else {
					tab.setAttribute( 'role', 'menuitem' );
					tab.setAttribute( 'tabindex', '-1' );
					menu.appendChild( tab );
				}
			} );

			wrap.hidden = keep.indexOf( false ) === -1;
			nav.classList.add( 'is-ready' );
		}

		button.addEventListener( 'click', function ( e ) {
			if ( menu.hidden ) {
				// A keyboard press (Enter or Space) has no pointer detail: focus the first item.
				open( e.detail === 0 ? 0 : null );
			} else {
				close( false );
			}
		} );

		button.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) {
				e.preventDefault();
				open( e.key === 'ArrowDown' ? 0 : -1 );
			} else if ( e.key === 'Escape' && ! menu.hidden ) {
				close( true );
			}
		} );

		menu.addEventListener( 'keydown', function ( e ) {
			var items = Array.prototype.slice.call( menu.querySelectorAll( 'a' ) );

			if ( e.key === 'Escape' ) {
				e.preventDefault();
				close( true );
				return;
			}

			var next = step( e.key, items.indexOf( document.activeElement ), items.length );

			if ( next !== -1 ) {
				e.preventDefault();
				items[ next ].focus();
			}
		} );

		// Tab (or any focus move) out of the button and menu closes it.
		wrap.addEventListener( 'focusout', function ( e ) {
			if ( ! menu.hidden && ! ( e.relatedTarget && wrap.contains( e.relatedTarget ) ) ) {
				close( false );
			}
		} );

		document.addEventListener( 'click', function ( e ) {
			if ( ! menu.hidden && ! wrap.contains( e.target ) ) {
				close( false );
			}
		} );

		var queued = false;

		function queue() {
			if ( queued ) {
				return;
			}

			queued = true;
			window.requestAnimationFrame( function () {
				queued = false;
				layout();
			} );
		}

		if ( window.ResizeObserver ) {
			new window.ResizeObserver( queue ).observe( nav );
		} else {
			window.addEventListener( 'resize', queue );
		}

		layout();
	}

	[ 'perflocale-settings-tabs', 'perflocale-nav-tabs' ].forEach( function ( block ) {
		var nav = document.querySelector( 'nav.' + block );

		if ( nav ) {
			strip( nav, block );
		}
	} );
}() );
