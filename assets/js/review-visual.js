/**
 * Review update screen, Content section: the Visual and Code tabs (ReviewBlocks.php).
 *
 * Visual shows each block before and now side by side in the block editor's read-only preview; a changed block opens
 * its entry in the Code tab. Previews render when they come into view. Without the editor packages the Code tab
 * stays alone, as without JavaScript.
 */
( function () {
	'use strict';

	var data = window.perflocaleReviewVisual || {};
	var i18n = data.i18n || {};

	// Column titles of the section being built ("Before" / "Now", or "Now" / "Proposed").
	var titles = { before: '', now: '' };

	/**
	 * The tab a key moves to.
	 *
	 * @param {string}  key   KeyboardEvent.key.
	 * @param {number}  index Current tab.
	 * @param {number}  count Number of tabs.
	 * @param {boolean} rtl   Whether the page is right to left (the arrows swap).
	 * @return {number} New index, -1 for a key that does not move.
	 */
	function moveTo( key, index, count, rtl ) {
		var next = rtl ? 'ArrowLeft' : 'ArrowRight';
		var prev = rtl ? 'ArrowRight' : 'ArrowLeft';

		if ( key === next ) {
			return ( index + 1 ) % count;
		}

		if ( key === prev ) {
			return ( index - 1 + count ) % count;
		}

		if ( key === 'Home' ) {
			return 0;
		}

		return key === 'End' ? count - 1 : -1;
	}

	/**
	 * Select a tab and show its panel.
	 *
	 * @param {Element[]} tabs  The tabs.
	 * @param {number}    index Tab to select.
	 * @param {boolean}   focus Whether the tab takes the focus.
	 */
	function select( tabs, index, focus ) {
		tabs.forEach( function ( tab, i ) {
			var panel = document.getElementById( tab.getAttribute( 'aria-controls' ) );
			var on    = i === index;

			tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			tab.setAttribute( 'tabindex', on ? '0' : '-1' );

			if ( panel ) {
				panel.hidden = ! on;
			}
		} );

		if ( focus ) {
			tabs[ index ].focus();
		}
	}

	/**
	 * Whether the editor packages the preview needs are loaded.
	 *
	 * @return {boolean}
	 */
	function editorReady() {
		var wp = window.wp;

		return !! ( wp && wp.element && wp.element.createRoot && wp.blocks && wp.blocks.parse && wp.blockEditor && wp.blockEditor.BlockPreview && wp.data );
	}

	/** Register core's blocks once, give the preview the editor settings, and read classic content as Classic. */
	function prepareEditor() {
		var wp = window.wp;

		if ( wp.blockLibrary && ! wp.blocks.getBlockType( 'core/paragraph' ) ) {
			wp.blockLibrary.registerCoreBlocks();
		}

		if ( ! wp.blocks.getFreeformContentHandlerName() && wp.blocks.getBlockType( 'core/freeform' ) ) {
			wp.blocks.setFreeformContentHandlerName( 'core/freeform' );
		}

		var settings = data.settings && ! Array.isArray( data.settings ) ? data.settings : {};

		wp.data.dispatch( 'core/block-editor' ).updateSettings( settings );
	}

	/**
	 * An element with a class and text.
	 *
	 * @param {string} tag       Tag name.
	 * @param {string} className Class.
	 * @param {string} text      Text ('' for none).
	 * @return {Element}
	 */
	function make( tag, className, text ) {
		var el = document.createElement( tag );

		if ( className ) {
			el.className = className;
		}

		if ( text ) {
			el.textContent = text;
		}

		return el;
	}

	/**
	 * Whether parsed blocks hold a block whose type is not registered on this screen (another plugin's).
	 *
	 * @param {Array} blocks Parsed blocks.
	 * @return {boolean}
	 */
	function hasUnknown( blocks ) {
		var missing = window.wp.blocks.getUnregisteredTypeHandlerName ? window.wp.blocks.getUnregisteredTypeHandlerName() : 'core/missing';

		return ( blocks || [] ).some( function ( block ) {
			return block.name === missing || hasUnknown( block.innerBlocks );
		} );
	}

	/**
	 * Show a block from another plugin as its text, in a labelled box (its preview needs that plugin's editor script).
	 *
	 * @param {Element} target The preview element.
	 * @param {string}  text   The block's plain text from the server ('' for none).
	 */
	function textBox( target, text ) {
		var box = make( 'div', 'perflocale-review-visual__text' );

		box.appendChild( make( 'p', 'perflocale-review-visual__words', text || i18n.noText || '' ) );
		box.appendChild( make( 'p', 'description', i18n.asText || '' ) );
		target.appendChild( box );
	}

	/**
	 * Render one block's markup into a preview element.
	 *
	 * @param {Element} target The preview element.
	 * @param {string}  markup The block's markup.
	 * @param {string}  text   Its plain text, sent for a block from another plugin.
	 */
	function renderPreview( target, markup, text ) {
		var wp = window.wp;
		var el = wp.element.createElement;

		/** Shows the fallback text when the preview throws. */
		function Guard( props ) {
			wp.element.Component.call( this, props );
			this.state = { failed: false };
		}

		Guard.prototype = Object.create( wp.element.Component.prototype );
		Guard.prototype.constructor = Guard;
		Guard.getDerivedStateFromError = function () {
			return { failed: true };
		};
		Guard.prototype.render = function () {
			return this.state.failed ? el( 'p', { className: 'description' }, i18n.failed || '' ) : this.props.children;
		};

		try {
			var blocks = wp.blocks.parse( markup );
			var width  = Math.max( 320, target.clientWidth || 0 );

			if ( hasUnknown( blocks ) ) {
				textBox( target, text );

				return;
			}

			wp.element.createRoot( target ).render( el( Guard, null, el( wp.blockEditor.BlockPreview, { blocks: blocks, viewportWidth: width } ) ) );
		} catch ( e ) {
			target.appendChild( make( 'p', 'description', i18n.failed || '' ) );
		}
	}

	/**
	 * Render previews when they come into view, or at once without IntersectionObserver.
	 *
	 * @param {Array<Array>} queue [element, markup, text] items.
	 */
	function renderWhenSeen( queue ) {
		if ( typeof window.IntersectionObserver !== 'function' ) {
			queue.forEach( function ( item ) {
				renderPreview( item[ 0 ], item[ 1 ], item[ 2 ] );
			} );

			return;
		}

		var items    = new Map( queue.map( function ( item ) {
			return [ item[ 0 ], item ];
		} ) );
		var observer = new window.IntersectionObserver( function ( entries ) {
			entries.forEach( function ( entry ) {
				var item = items.get( entry.target );

				if ( entry.isIntersecting && item ) {
					observer.unobserve( entry.target );
					renderPreview( item[ 0 ], item[ 1 ], item[ 2 ] );
					items.delete( entry.target );
				}
			} );
		}, { rootMargin: '400px 0px' } );

		queue.forEach( function ( item ) {
			observer.observe( item[ 0 ] );
		} );
	}

	/**
	 * One side of a row: its heading (side, state, block name) and preview, or the "not in this version" box.
	 *
	 * @param {string}      side   'before' or 'now'.
	 * @param {Object}      row    The row.
	 * @param {string|null} markup The side's markup, null when the block is not on this side.
	 * @param {Array}       queue  Previews to render.
	 * @param {Function}    open   Opens the row's entry in the Code tab.
	 * @return {Element}
	 */
	function cell( side, row, markup, queue, open ) {
		var box  = make( 'div', 'perflocale-review-visual__cell' );
		var head = make( 'p', 'perflocale-review-visual__head' );

		head.appendChild( make( 'span', 'perflocale-review-visual__side', titles[ side ] ) );

		if ( null === markup || undefined === markup ) {
			box.className += ' is-empty';
			head.appendChild( make( 'span', '', i18n.missing || '' ) );
			box.appendChild( head );

			return box;
		}

		var state = row.s === 'same' ? '' : row.s;

		if ( state ) {
			box.className += ' is-' + state;
			head.appendChild( make( 'span', 'perflocale-review-badge is-' + state, i18n[ state ] || state ) );
		}

		// The proposal's own record: machine translation wrote a part of this block.
		if ( side === 'now' && row.m ) {
			head.appendChild( make( 'span', 'perflocale-review-badge is-machine', i18n.machine || '' ) );
		}

		head.appendChild( make( 'span', 'perflocale-review-block__name', row.l || '' ) );

		if ( state === 'changed' ) {
			// One keyboard stop per row: the link sits on the "now" side; a click anywhere on either side opens the code.
			if ( side === 'now' ) {
				var button = make( 'button', 'button-link perflocale-review-visual__code', i18n.code || '' );

				button.type = 'button';
				button.addEventListener( 'click', function ( event ) {
					event.stopPropagation();
					open();
				} );
				head.appendChild( button );
			}

			box.addEventListener( 'click', open );
		}

		var preview = make( 'div', 'perflocale-review-visual__preview' );

		box.appendChild( head );
		box.appendChild( preview );
		queue.push( [ preview, markup, side === 'now' || row.s === 'same' ? row.nt : row.bt ] );

		// The original's text behind a new or changed block, under the proposed side.
		if ( side === 'now' && Array.isArray( row.o ) ) {
			row.o.forEach( function ( line ) {
				box.appendChild( make( 'p', 'perflocale-review-visual__original', String( line ) ) );
			} );
		}

		return box;
	}

	/**
	 * One row: before and now side by side.
	 *
	 * @param {Object}   row   The row ({s, l, b, n, id, o: original lines, m: machine translated}).
	 * @param {Array}    queue Previews to render.
	 * @param {Function} open  Opens an entry of the Code tab by id.
	 * @return {Element}
	 */
	function rowElement( row, queue, open ) {
		var el     = make( 'div', 'perflocale-review-visual__row is-' + row.s );
		var opener = function () {
			open( row.id );
		};

		el.appendChild( cell( 'before', row, row.s === 'same' ? row.n : row.b, queue, opener ) );
		el.appendChild( cell( 'now', row, row.n, queue, opener ) );

		return el;
	}

	/**
	 * A folded group of unchanged blocks: a button shows and hides them; their previews render on first show.
	 *
	 * @param {Object}   group The group ({t, items}).
	 * @param {Function} open  Opens an entry of the Code tab by id.
	 * @return {Element}
	 */
	function sameGroup( group, open ) {
		var box    = make( 'div', 'perflocale-review-visual__same' );
		var button = make( 'button', 'button', group.t || '' );
		var rows   = make( 'div', '' );
		var built  = false;

		button.type = 'button';
		button.setAttribute( 'aria-expanded', 'false' );
		rows.hidden = true;
		button.addEventListener( 'click', function () {
			var show = rows.hidden;

			if ( show && ! built ) {
				var queue = [];

				built = true;
				( group.items || [] ).forEach( function ( item ) {
					rows.appendChild( rowElement( { s: 'same', l: item.l, n: item.n, nt: item.nt }, queue, open ) );
				} );
				rows.hidden = false;
				renderWhenSeen( queue );
			}

			rows.hidden = ! show;
			button.setAttribute( 'aria-expanded', show ? 'true' : 'false' );
			button.textContent = show ? i18n.hide || '' : group.t || '';
		} );
		box.appendChild( button );
		box.appendChild( rows );

		return box;
	}

	/**
	 * Build the Visual tab and wire the tabs of one section.
	 *
	 * @param {Element} section The section (data-perflocale-review-blocks).
	 */
	function init( section ) {
		var tablist = section.querySelector( '[role="tablist"]' );
		var visual  = section.querySelector( '.perflocale-review-blocks__panel' );
		var rows;

		try {
			rows = JSON.parse( section.getAttribute( 'data-perflocale-review-blocks' ) || '[]' );
		} catch ( e ) {
			return;
		}

		if ( ! tablist || ! visual || ! Array.isArray( rows ) || ! editorReady() ) {
			return;
		}

		try {
			prepareEditor();
		} catch ( e ) {
			return;
		}

		var tabs = Array.prototype.slice.call( tablist.querySelectorAll( '[role="tab"]' ) );
		var rtl  = document.documentElement.getAttribute( 'dir' ) === 'rtl';

		/**
		 * Open an entry of the Code tab and move the focus to it.
		 *
		 * @param {string} id Entry id.
		 */
		function open( id ) {
			var entry = id ? document.getElementById( id ) : null;

			select( tabs, 1, false );

			if ( entry ) {
				entry.scrollIntoView( { block: 'start' } );
				entry.focus( { preventScroll: true } );
			}
		}

		var heads = make( 'div', 'perflocale-review-visual__heads' );
		var list  = make( 'div', 'perflocale-review-visual' );
		var queue = [];

		heads.setAttribute( 'aria-hidden', 'true' );
		titles = {
			before: section.getAttribute( 'data-perflocale-review-left' ) || i18n.before || '',
			now: section.getAttribute( 'data-perflocale-review-right' ) || i18n.now || '',
		};
		heads.appendChild( make( 'span', '', titles.before ) );
		heads.appendChild( make( 'span', '', titles.now ) );
		list.appendChild( heads );
		rows.forEach( function ( row ) {
			list.appendChild( row.s === 'same' ? sameGroup( row, open ) : rowElement( row, queue, open ) );
		} );
		visual.appendChild( list );

		tabs.forEach( function ( tab, i ) {
			tab.addEventListener( 'click', function () {
				select( tabs, i, false );
			} );
			tab.addEventListener( 'keydown', function ( event ) {
				var to = moveTo( event.key, i, tabs.length, rtl );

				if ( to >= 0 ) {
					event.preventDefault();
					select( tabs, to, true );
				}
			} );
		} );

		tablist.hidden = false;
		select( tabs, 0, false );
		renderWhenSeen( queue );
	}

	function boot() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-perflocale-review-blocks]' ), init );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
