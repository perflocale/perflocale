/**
 * Review update screen, the Preview view (ReviewBlocks.php): each block before and now side by side in the block
 * editor's read-only preview, rendered when it comes into view. "Show changes" marks each changed part in place.
 */
( function () {
	'use strict';

	var data = window.perflocaleReviewVisual || {};
	var i18n = data.i18n || {};

	// Column titles of the section being built ("Before" / "Now", or "Now" / "Proposed").
	var titles = { before: '', now: '' };

	// The Preview view's "Show changes" choice in this browser ('1' = on).
	var SHOW_KEY = 'perflocale-review-show-changes';

	// Room (px) above a marked preview's top block for its tab: a 19px tab on a 2px outline, 1px spare.
	var LIFT = 22;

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
	 * Text folded as the server folds a part's text (spaces and line breaks as one space).
	 *
	 * @param {string} text Text.
	 * @return {string}
	 */
	function folded( text ) {
		return String( text ).replace( /\s+/g, ' ' ).trim();
	}

	/**
	 * A block's own text and media files, inner blocks left out, read from its saved markup in an inert document.
	 *
	 * @param {Object} block A parsed block.
	 * @return {{text: string, media: Array<Array<string>>}}
	 */
	function ownText( block ) {
		var out = { text: '', media: [] };

		try {
			var markup = window.wp.blocks.getBlockContent( Object.assign( {}, block, { innerBlocks: [] } ) );
			var body   = new window.DOMParser().parseFromString( markup, 'text/html' ).body;

			Array.prototype.forEach.call( body.querySelectorAll( 'script,style,template,svg,math,noscript' ), function ( node ) {
				node.parentNode.removeChild( node );
			} );
			Array.prototype.forEach.call( body.querySelectorAll( 'br' ), function ( node ) {
				node.parentNode.replaceChild( body.ownerDocument.createTextNode( ' ' ), node );
			} );
			Array.prototype.forEach.call( body.querySelectorAll( 'img,video,audio,source,embed' ), function ( node ) {
				var file = String( node.getAttribute( 'src' ) || '' ).split( /[?#]/ )[ 0 ].split( '/' ).pop();

				try {
					file = decodeURIComponent( file );
				} catch ( e ) {}

				out.media.push( [ file, String( node.getAttribute( 'alt' ) || '' ) ] );
			} );
			out.text = folded( body.textContent || '' );
		} catch ( e ) {}

		return out;
	}

	/**
	 * Whether a listed part is this block's own content: the same text, or for a media part its file (or alt text).
	 *
	 * @param {Object} own  ownText() of the block.
	 * @param {Object} part The part ({k, text}).
	 * @return {boolean}
	 */
	function owns( own, part ) {
		if ( part.k !== 'media' ) {
			return own.text === part.text;
		}

		return own.media.some( function ( m ) {
			return '' !== m[ 0 ] ? part.text.indexOf( m[ 0 ] ) !== -1 : '' !== m[ 1 ] && part.text.indexOf( m[ 1 ] ) !== -1;
		} );
	}

	/**
	 * The blocks to mark on one side: the top blocks of a whole new or removed row, else the deepest block that owns each
	 * listed part (one not taken yet first). A part no block owns, or more blocks than were listed with its text, is left to
	 * the What changed list.
	 *
	 * @param {Array}  blocks Parsed blocks.
	 * @param {Object} mark   {whole: boolean, line: 'added'|'removed', parts: Array}.
	 * @return {Array<Array<string>>} [clientId, 'added'|'removed'] pairs.
	 */
	function placed( blocks, mark ) {
		if ( mark.whole ) {
			return blocks.map( function ( block ) {
				return [ block.clientId, mark.line ];
			} );
		}

		var all = [];
		var out = [];

		( function walk( list, depth, up ) {
			( list || [] ).forEach( function ( block ) {
				var item = { block: block, depth: depth, own: null, taken: false, up: up };

				all.push( item );
				walk( block.innerBlocks, depth + 1, item );
			} );
		}( blocks, 0, null ) );

		var wanted = ( mark.parts || [] ).map( function ( part ) {
			return {
				k: part.k,
				l: part.l,
				text: folded( ( Array.isArray( part.w ) ? part.w : [] ).map( function ( run ) {
					return String( run[ 1 ] );
				} ).join( '' ) ),
			};
		} );

		wanted.forEach( function ( want ) {
			var best   = null;
			var owners = [];

			if ( '' === want.text ) {
				return;
			}

			all.forEach( function ( item ) {
				item.own = item.own || ownText( item.block );

				if ( ! owns( item.own, want ) ) {
					return;
				}

				// A block inside its owner is the same place, not another one.
				owners = owners.filter( function ( other ) {
					return other !== item.up;
				} ).concat( item );

				if ( ! best || ( best.taken && ! item.taken ) || ( best.taken === item.taken && item.depth > best.depth ) ) {
					best = item;
				}
			} );

			// The same text in an unchanged place too: which one changed is not known.
			if ( owners.length > wanted.filter( function ( other ) {
				return other.k === want.k && other.text === want.text;
			} ).length ) {
				return;
			}

			if ( best && ! best.taken ) {
				best.taken = true;
				out.push( [ best.block.clientId, want.l === 'removed' ? 'removed' : 'added' ] );
			}
		} );

		return out;
	}

	/**
	 * A text as a quoted CSS string: every character but letters, digits and spaces as an escape.
	 *
	 * @param {string} text Text.
	 * @return {string}
	 */
	function cssText( text ) {
		return '"' + Array.from( String( text || '' ) ).map( function ( c ) {
			return /[A-Za-z0-9 ]/.test( c ) ? c : '\\' + c.codePointAt( 0 ).toString( 16 ) + ' ';
		} ).join( '' ) + '"';
	}

	/**
	 * The preview's styles that mark blocks in core's revision colours, each with its word (Added, Removed) as a tab on
	 * the outline's top end; out of flow, so nothing moves and a struck part does not strike it. The outline is drawn
	 * inside the block's box, so the frame's edge never cuts a full-width block's side. The frame gets LIFT px of room on
	 * top for a top block's tab (admin-review.css moves a marked preview up as much).
	 *
	 * @param {Array<Array<string>>} list [clientId, 'added'|'removed'] pairs.
	 * @return {string}
	 */
	function markCss( list ) {
		// Each mark's word as CSS text, read once.
		var said = { added: cssText( i18n.markAdded ), removed: cssText( i18n.markRemoved ) };
		var word = 'position:absolute;bottom:100%;inset-inline-end:0;padding:2px 6px;border-radius:2px 2px 0 0;color:#fff;font:600 11px/15px sans-serif;font-style:normal;text-decoration:none;white-space:nowrap;';

		var marks = list.filter( function ( m ) {
			return /^[A-Za-z0-9-]+$/.test( String( m[ 0 ] ) );
		} ).map( function ( m ) {
			var sel = '[data-block="' + m[ 0 ] + '"]';

			if ( m[ 1 ] === 'removed' ) {
				return sel + '{background-color:#fcf0f1;outline:2px dashed #d63638;outline-offset:-2px;text-decoration:line-through;position:relative}' + sel + '::before{content:' + said.removed + ';' + word + 'background:#b32d2e}';
			}

			return sel + '{background-color:#edfaef;outline:2px solid #00a32a;outline-offset:-2px;position:relative}' + sel + '::before{content:' + said.added + ';' + word + 'background:#007017}';
		} ).join( '' );

		return marks ? 'body{padding-top:' + LIFT + 'px}' + marks : '';
	}

	/**
	 * Render one block's markup into a preview element. With a mark and a view, the view's switch repaints it with the
	 * changed parts marked (found on first use) or as visitors see it.
	 *
	 * @param {Element} target  The preview element.
	 * @param {string}  markup  The block's markup.
	 * @param {string}  text    Its plain text, sent for a block from another plugin.
	 * @param {boolean} classic Whether the markup is classic content (no blocks).
	 * @param {Object}  mark    What to mark on this side (see placed()), or null.
	 * @param {Object}  view    The section's switch state ({show, paints}), or undefined without a switch.
	 */
	function renderPreview( target, markup, text, classic, mark, view ) {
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
			// Classic content (no blocks): core's own conversion, as the editor's "Convert to blocks".
			var blocks = classic ? wp.blocks.rawHandler( { HTML: markup } ) : wp.blocks.parse( markup );
			var width  = Math.max( 320, target.clientWidth || 0 );

			if ( hasUnknown( blocks ) ) {
				textBox( target, text );

				return;
			}

			var root  = wp.element.createRoot( target );
			var css   = null;
			var paint = function ( show ) {
				var props = { blocks: blocks, viewportWidth: width };

				css = show && null === css ? markCss( placed( blocks, mark ) ) : css;

				if ( show && css ) {
					props.additionalStyles = [ { css: css } ];
				}

				target.classList.toggle( 'has-marks', !! ( show && css ) );

				root.render( el( Guard, null, el( wp.blockEditor.BlockPreview, props ) ) );
			};

			if ( view && mark ) {
				view.paints.push( paint );
			}

			paint( !! ( view && mark && view.show ) );
		} catch ( e ) {
			target.appendChild( make( 'p', 'description', i18n.failed || '' ) );
		}
	}

	/**
	 * Render previews when they come into view, or at once without IntersectionObserver.
	 *
	 * @param {Array<Array>} queue [element, markup, text, classic, mark, view] items.
	 */
	function renderWhenSeen( queue ) {
		if ( typeof window.IntersectionObserver !== 'function' ) {
			queue.forEach( function ( item ) {
				renderPreview( item[ 0 ], item[ 1 ], item[ 2 ], item[ 3 ], item[ 4 ], item[ 5 ] );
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
					renderPreview( item[ 0 ], item[ 1 ], item[ 2 ], item[ 3 ], item[ 4 ], item[ 5 ] );
					items.delete( entry.target );
				}
			} );
		}, { rootMargin: '400px 0px' } );

		queue.forEach( function ( item ) {
			observer.observe( item[ 0 ] );
		} );
	}

	/**
	 * What changed on one side of a row, from the server's diff (core's engine): each added or removed part in its line
	 * colour, changed words in ins/del, all set as text. A part still in the source language carries the pill.
	 *
	 * @param {Array} parts [{k: kind, l: 'added'|'removed', w: [['' | 'ins' | 'del', text]], u: untranslated}].
	 * @return {Element}
	 */
	function changes( parts ) {
		var box = make( 'div', 'perflocale-review-visual__changes' );

		box.appendChild( make( 'p', 'perflocale-review-visual__changes-title', i18n.changes || '' ) );
		parts.forEach( function ( part ) {
			var removed = part.l === 'removed';
			var item    = make( 'p', 'perflocale-review-visual__part' );
			var line    = make( 'span', 'perflocale-review-line ' + ( removed ? 'is-removed' : 'is-added' ) );
			var runs    = Array.isArray( part.w ) ? part.w : [];
			var said    = ( removed ? i18n.srRemoved : i18n.srAdded ) || '';

			// A whole new or removed part says so first; a changed one says it on each marked word.
			if ( ! runs.some( function ( run ) {
				return run[ 0 ] === 'ins' || run[ 0 ] === 'del';
			} ) ) {
				line.appendChild( make( 'span', 'screen-reader-text', said + ' ' ) );
			}

			runs.forEach( function ( run ) {
				var tag = run[ 0 ] === 'ins' || run[ 0 ] === 'del' ? run[ 0 ] : '';

				if ( ! tag ) {
					line.appendChild( make( 'span', '', String( run[ 1 ] ) ) );

					return;
				}

				var mark = make( tag, '' );

				mark.appendChild( make( 'span', 'screen-reader-text', ( ( tag === 'del' ? i18n.srRemoved : i18n.srAdded ) || '' ) + ' ' ) );
				mark.appendChild( make( 'span', '', String( run[ 1 ] ) ) );
				line.appendChild( mark );
			} );

			// The colour wraps the text only; the pill follows it.
			item.appendChild( line );

			if ( part.u ) {
				item.appendChild( make( 'span', 'perflocale-review-badge is-untranslated', i18n.untranslated || '' ) );
			}

			box.appendChild( item );
		} );

		return box;
	}

	/**
	 * What the switch marks on one side of a row: the whole side of a new or removed block, else its listed parts.
	 *
	 * @param {string} side 'before' or 'now'.
	 * @param {Object} row  The row.
	 * @return {Object|null} {whole, line, parts}, or null when nothing changed on this side.
	 */
	function markFor( side, row ) {
		var line = side === 'now' ? 'added' : 'removed';

		if ( row.s === 'same' ) {
			return null;
		}

		if ( ( row.s === 'added' && side === 'now' ) || ( row.s === 'removed' && side === 'before' ) ) {
			return { whole: true, line: line, parts: [] };
		}

		return { whole: false, line: line, parts: Array.isArray( row.d ) && Array.isArray( row.d[ side === 'now' ? 1 : 0 ] ) ? row.d[ side === 'now' ? 1 : 0 ] : [] };
	}

	/**
	 * The Preview view's "Show changes" switch: a pressed button that repaints every preview of the section, its state
	 * kept in this browser only.
	 *
	 * @param {Object} view The section's switch state ({show, paints}).
	 * @return {Element}
	 */
	function showChanges( view ) {
		var button = make( 'button', 'perflocale-review-visual__toggle' );
		var track  = make( 'span', 'perflocale-review-visual__switch' );

		button.type = 'button';
		button.setAttribute( 'aria-pressed', view.show ? 'true' : 'false' );
		track.setAttribute( 'aria-hidden', 'true' );
		button.appendChild( track );
		button.appendChild( make( 'span', '', i18n.showChanges || '' ) );
		button.addEventListener( 'click', function () {
			view.show = ! view.show;
			button.setAttribute( 'aria-pressed', view.show ? 'true' : 'false' );

			try {
				window.localStorage.setItem( SHOW_KEY, view.show ? '1' : '0' );
			} catch ( e ) {}

			view.paints.forEach( function ( paint ) {
				paint( view.show );
			} );
		} );

		return button;
	}

	/**
	 * One side of a row: its heading (side, state, block name) and preview, or the "not in this version" box.
	 *
	 * @param {string}      side   'before' or 'now'.
	 * @param {Object}      row    The row.
	 * @param {string|null} markup The side's markup, null when the block is not on this side.
	 * @param {Array}       queue  Previews to render.
	 * @return {Element}
	 */
	function cell( side, row, markup, queue ) {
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

		// A part still in the source language that no listed change shows.
		if ( side === 'now' && row.nu ) {
			head.appendChild( make( 'span', 'perflocale-review-badge is-untranslated', i18n.untranslated || '' ) );
		}

		head.appendChild( make( 'span', 'perflocale-review-block__name', row.l || '' ) );

		var preview = make( 'div', 'perflocale-review-visual__preview' );

		box.appendChild( head );
		box.appendChild( preview );
		queue.push( [ preview, markup, side === 'now' || row.s === 'same' ? row.nt : row.bt, !! row.c, markFor( side, row ) ] );

		var listed = Array.isArray( row.d ) ? row.d[ side === 'now' ? 1 : 0 ] : null;

		if ( Array.isArray( listed ) && listed.length ) {
			box.appendChild( changes( listed ) );
		}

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
	 * @param {Object} row   The row ({s, l, b, n, o: original lines, m: machine translated, d: what changed, nu: pill}).
	 * @param {Array}  queue Previews to render.
	 * @return {Element}
	 */
	function rowElement( row, queue ) {
		var el = make( 'div', 'perflocale-review-visual__row is-' + row.s );

		el.appendChild( cell( 'before', row, row.s === 'same' ? row.n : row.b, queue ) );
		el.appendChild( cell( 'now', row, row.n, queue ) );

		return el;
	}

	/**
	 * A folded group of unchanged blocks: a button shows and hides them; their previews render on first show.
	 *
	 * @param {Object} group The group ({t, items}).
	 * @return {Element}
	 */
	function sameGroup( group ) {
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
					rows.appendChild( rowElement( { s: 'same', l: item.l, n: item.n, nt: item.nt }, queue ) );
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
	 * Build the preview of one section; its note says so when it cannot be built.
	 *
	 * @param {Element} section The section (data-perflocale-review-blocks).
	 */
	function init( section ) {
		var visual = section.querySelector( '.perflocale-review-blocks__panel' );
		var wait   = section.querySelector( '.perflocale-review-blocks__wait' );
		var rows;

		try {
			// Empty when PHP could not encode the rows: the note shows.
			rows = JSON.parse( section.getAttribute( 'data-perflocale-review-blocks' ) || 'null' );
		} catch ( e ) {
			rows = null;
		}

		var ready = !! visual && Array.isArray( rows ) && editorReady();

		if ( ready ) {
			try {
				prepareEditor();
			} catch ( e ) {
				ready = false;
			}
		}

		if ( ! ready ) {
			if ( wait ) {
				wait.textContent = i18n.noPreview || '';
			}

			return;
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
			list.appendChild( row.s === 'same' ? sameGroup( row ) : rowElement( row, queue ) );
		} );
		if ( wait ) {
			wait.parentNode.removeChild( wait );
		}

		var view = { show: false, paints: [] };

		try {
			view.show = window.localStorage.getItem( SHOW_KEY ) === '1';
		} catch ( e ) {}

		queue.forEach( function ( item ) {
			item.push( view );
		} );
		visual.classList.add( 'has-switch' );
		visual.appendChild( showChanges( view ) );
		visual.appendChild( list );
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
