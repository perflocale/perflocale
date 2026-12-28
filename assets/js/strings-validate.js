/**
 * Sprintf-placeholder chips and the live refusal for the Strings admin page.
 *
 * Two consumers share the extractor:
 *
 *   1. The Edit Translation MODAL - live-highlights placeholders as the
 *      user types (green present, red missing, amber over-counted; a click
 *      on a missing chip inserts it). Whether a save would refuse the text
 *      comes from the server's own check (POST strings/placeholder-check),
 *      so there is no second grammar here; a refusal blocks Apply with the
 *      server's reason, any other chip issue asks to confirm.
 *
 *   2. The PER-ROW INLINE indicator - a red border + warning icon on any
 *      row whose translation is missing a source placeholder, or that the
 *      save would refuse (the same check, once the cell is left).
 *
 * The token regex is PHP's \PerfLocale\Strings\Placeholders::TOKEN
 * (perflocaleStrI18n.token), for the chips only.
 *
 * After the extractor below: the PO notice clean-up (only after a PO notice),
 * then both consumers.
 */
( function ( global ) {
	'use strict';

	var tokenRe = null;

	function i18n() {
		return ( typeof perflocaleStrI18n !== 'undefined' && perflocaleStrI18n ) || global.perflocaleStrI18n || {};
	}

	// Sticky: one token exactly at lastIndex. Null while the screen sent no token.
	function token() {
		if ( tokenRe === null && typeof i18n().token === 'string' ) {
			tokenRe = new RegExp( i18n().token, 'y' );
		}
		return tokenRe;
	}

	// Each token's count in one pass, `%%` left out; keys in order of first occurrence.
	function counts( text ) {
		var re = token();
		var out = new Map();
		var at = re && text ? text.indexOf( '%' ) : -1;
		while ( at !== -1 ) {
			re.lastIndex = at;
			var m = re.exec( text );
			if ( m ) {
				if ( m[ 0 ] !== '%%' ) {
					out.set( m[ 0 ], ( out.get( m[ 0 ] ) || 0 ) + 1 );
				}
				at = text.indexOf( '%', at + m[ 0 ].length );
			} else {
				at = text.indexOf( '%', at + 1 );
			}
		}
		return out;
	}

	function extractPlaceholders( text ) {
		return Array.from( counts( text || '' ).keys() );
	}

	// Count occurrences of a literal substring without regex escaping
	// hassles (placeholders contain regex metacharacters like $).
	function countOccurrences( haystack, needle ) {
		if ( ! haystack || ! needle ) return 0;
		var count = 0;
		var idx = haystack.indexOf( needle );
		while ( idx !== -1 ) {
			count++;
			idx = haystack.indexOf( needle, idx + needle.length );
		}
		return count;
	}

	// One pass per string (a long list of distinct tokens stays linear).
	function comparePlaceholders( source, translation ) {
		var src = counts( source || '' );
		var trg = counts( translation || '' );
		var states = {};
		src.forEach( function ( n, token ) {
			var t = trg.get( token ) || 0;
			states[ token ] = t === 0 || t < n ? 'missing' : ( t > n ? 'extra' : 'present' );
		} );
		return { tokens: Array.from( src.keys() ), states: states };
	}

	/*
	 * The save's own verdict for one cell: resolves { reason, message }, reason
	 * '' when a save would store it. A failed request resolves null (the save
	 * still checks, so this never grants anything).
	 */
	function check( stringId, languageId, forms ) {
		var url = i18n().checkUrl;
		if ( ! url || ! global.fetch ) {
			return Promise.resolve( null );
		}
		return global.fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': i18n().checkNonce || '' },
			body: JSON.stringify( { string_id: stringId, language_id: languageId, forms: forms } ),
		} ).then( function ( res ) {
			return res.ok ? res.json() : null;
		} ).then( function ( data ) {
			return data && typeof data.reason === 'string' ? data : null;
		} ).catch( function () {
			return null;
		} );
	}

	// Public API.
	global.perflocaleStrValidate = {
		extract: extractPlaceholders,
		compare: comparePlaceholders,
		count: countOccurrences,
		check: check,
	};
} )( window );

/*
 * Strings screen, after a PO import or export notice has rendered
 * (window.perflocaleStrPo, localized only then): drop the notice's query
 * arguments from the address bar, so a reload does not show the notice again
 * and pagination links stay clean.
 */
if ( window.perflocaleStrPo ) {
( function () {
	'use strict';

	if ( ! window.history || ! window.history.replaceState ) {
		return;
	}

	var url = new URL( window.location.href );

	[ 'po_message', 'po_upload_err', 'imported', 'skipped', 'errors' ].forEach( function ( key ) {
		url.searchParams.delete( key );
	} );

	window.history.replaceState( {}, document.title, url.toString() );
}() );
}

/*
 * Strings screen: the Edit Translation modal and the per-row placeholder
 * check, both on window.perflocaleStrValidate above. The modal highlights the
 * placeholders live; the row check marks a row input whose value is missing a
 * source placeholder. Data: window.perflocaleStrI18n (wp_localize_script on
 * this script's handle, printed where the screen renders the modal).
 */
( function () {
	'use strict';

	// Modal.
	( function () {
		var modal = document.getElementById( 'perflocale-str-modal' );
		if ( ! modal ) return;
		var textarea = document.getElementById( 'perflocale-str-modal-textarea' );
		var originalEl = document.getElementById( 'perflocale-str-modal-original' );
		var contextEl = document.getElementById( 'perflocale-str-modal-context' );
		var contextWrap = document.getElementById( 'perflocale-str-modal-context-wrap' );
		var phWrap = document.getElementById( 'perflocale-str-modal-ph-wrap' );
		var phList = document.getElementById( 'perflocale-str-modal-ph' );
		var phStatus = document.getElementById( 'perflocale-str-modal-ph-status' );
		var applyBtn = document.getElementById( 'perflocale-str-modal-apply' );
		var refusalEl = document.getElementById( 'perflocale-str-modal-refusal' );
		var modalRefusal = '';
		var langLabel = document.getElementById( 'perflocale-str-modal-lang-label' );
		var targetField = null;
		var modalOriginal = '';
		var modalString = 0;
		var modalLang = 0;
		var validateTimer = null;
		var checkTimer = null;
		var checkSeq = 0;

		// Render chips for `tokens`, attach click-to-insert handlers.
		function renderChips( tokens ) {
			phList.innerHTML = '';
			tokens.forEach( function ( ph ) {
				var chip = document.createElement( 'button' );
				chip.type = 'button';
				chip.className = 'perflocale-str-modal__ph-chip';
				chip.setAttribute( 'data-ph', ph );
				chip.setAttribute( 'role', 'listitem' );
				chip.innerHTML = '<span class="perflocale-str-modal__ph-icon" aria-hidden="true"></span>' +
					'<code>' + ph.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ) + '</code>';
				chip.addEventListener( 'click', function () {
					var start = textarea.selectionStart;
					var end = textarea.selectionEnd;
					var val = textarea.value;
					textarea.value = val.substring( 0, start ) + ph + val.substring( end );
					textarea.focus();
					textarea.setSelectionRange( start + ph.length, start + ph.length );
					runValidate();
				} );
				phList.appendChild( chip );
			} );
		}

		function showRefusal( reason, message ) {
			modalRefusal = reason;
			applyBtn.disabled = reason !== '';
			if ( refusalEl ) {
				refusalEl.textContent = reason ? perflocaleStrI18n.refused.replace( '%s', function () { return message || reason; } ) : '';
				refusalEl.hidden = ! reason;
			}
		}

		// Ask the save's own check; only the newest answer counts. A failed request blocks nothing (the save decides).
		function askServer() {
			var seq = ++checkSeq;
			var value = textarea.value;
			if ( checkTimer ) { clearTimeout( checkTimer ); checkTimer = null; }
			if ( ! value || ! modalString || ! window.perflocaleStrValidate ) {
				showRefusal( '', '' );
				return Promise.resolve( seq );
			}
			return window.perflocaleStrValidate.check( modalString, modalLang, [ value ] ).then( function ( data ) {
				if ( seq === checkSeq ) {
					showRefusal( data ? data.reason : '', data ? data.message : '' );
				}
				return seq;
			} );
		}

		function scheduleCheck() {
			if ( checkTimer ) clearTimeout( checkTimer );
			checkTimer = setTimeout( askServer, 300 );
		}

		// Recompute chip states + status + Apply button warning.
		function runValidate() {
			scheduleCheck();
			if ( ! window.perflocaleStrValidate || ! modalOriginal ) {
				return;
			}
			var result = window.perflocaleStrValidate.compare( modalOriginal, textarea.value );
			var missing = [], extra = [];
			phList.querySelectorAll( '.perflocale-str-modal__ph-chip' ).forEach( function ( chip ) {
				var ph = chip.getAttribute( 'data-ph' );
				var state = result.states[ ph ] || 'missing';
				chip.classList.remove( 'is-present', 'is-missing', 'is-extra' );
				chip.classList.add( 'is-' + state );
				if ( state === 'missing' ) missing.push( ph );
				else if ( state === 'extra' ) extra.push( ph );
			} );
			var hasIssue = missing.length > 0 || extra.length > 0;
			applyBtn.classList.toggle( 'has-warning', hasIssue );
			if ( missing.length === 0 && extra.length === 0 ) {
				phStatus.textContent = perflocaleStrI18n.allPresent;
				phStatus.className = 'perflocale-str-modal__ph-status is-clean';
			} else {
				var parts = [];
				if ( missing.length ) { parts.push( perflocaleStrI18n.someMissing.replace( '%s', missing.join( ', ' ) ) ); }
				if ( extra.length ) { parts.push( perflocaleStrI18n.someExtra.replace( '%s', extra.join( ', ' ) ) ); }
				phStatus.textContent = parts.join( ' · ' );
				phStatus.className = 'perflocale-str-modal__ph-status is-dirty';
			}
		}

		function scheduleValidate() {
			if ( validateTimer ) clearTimeout( validateTimer );
			validateTimer = setTimeout( function () { validateTimer = null; runValidate(); }, 80 );
		}

		var lastOpener = null;
		function openModal( btn ) {
			lastOpener = btn;
			modalOriginal = btn.dataset.original || '';
			modalString = parseInt( btn.dataset.stringId || '0', 10 ) || 0;
			modalLang = parseInt( btn.dataset.languageId || '0', 10 ) || 0;
			showRefusal( '', '' );
			var context = btn.dataset.context || '';
			var placeholders = JSON.parse( btn.dataset.placeholders || '[]' );
			var lang = btn.dataset.lang || '';
			var fieldName = btn.dataset.field || '';
			var moHint = btn.dataset.moHint || '';
			targetField = document.querySelector( '[name="' + fieldName + '"]' );
			originalEl.textContent = modalOriginal;
			textarea.value = targetField ? targetField.value : '';
			textarea.placeholder = moHint || '';
			langLabel.textContent = lang ? perflocaleStrI18n.langTranslation.replace( '%s', function () { return lang; } ) : perflocaleStrI18n.translation;
			if ( context ) { contextEl.textContent = context; contextWrap.style.display = ''; }
			else { contextWrap.style.display = 'none'; }
			if ( placeholders.length > 0 ) {
				phWrap.style.display = '';
				renderChips( placeholders );
				runValidate();
			} else {
				phWrap.style.display = 'none';
				applyBtn.classList.remove( 'has-warning' );
				scheduleCheck();
			}
			modal.style.display = '';
			textarea.focus();
		}
		function closeModal() {
			modal.style.display = 'none';
			targetField = null;
			modalOriginal = '';
			modalString = 0;
			modalLang = 0;
			// An answer still on its way is for a closed dialog: dropped.
			++checkSeq;
			if ( checkTimer ) { clearTimeout( checkTimer ); checkTimer = null; }
			modalRefusal = '';
			applyBtn.disabled = false;
			applyBtn.classList.remove( 'has-warning' );
			// Return keyboard focus to the row button that opened the dialog,
			// so keyboard users are not stranded at the top of the page.
			if ( lastOpener ) { lastOpener.focus(); lastOpener = null; }
		}
		// Set by a Yes to the placeholder warning, for the one apply it answers.
		var applyAnswered = false;
		// Apply waits for the check of the text as it is now. A pending keystroke check runs now: later it would take a
		// newer seq and drop Apply.
		function applyModal() {
			var value = textarea.value;
			if ( validateTimer ) { clearTimeout( validateTimer ); validateTimer = null; runValidate(); }
			askServer().then( function ( seq ) {
				if ( seq === checkSeq && textarea.value === value && targetField ) {
					applyChecked();
				}
			} );
		}
		function applyChecked() {
			if ( modalRefusal ) {
				return;
			}
			if ( applyBtn.classList.contains( 'has-warning' ) && ! applyAnswered ) {
				if ( typeof window.perflocaleConfirm === 'function' ) {
					window.perflocaleConfirm( perflocaleStrI18n.applyConfirm ).then( function ( yes ) {
						if ( yes ) {
							applyAnswered = true;
							applyChecked();
						}
					} );
				}
				return;
			}
			applyAnswered = false;
			if ( targetField ) {
				targetField.value = textarea.value;
				if ( textarea.value ) { targetField.classList.add( 'perflocale-str-input--filled' ); }
				else { targetField.classList.remove( 'perflocale-str-input--filled' ); }
				// The row check listens for input.
				targetField.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			}
			closeModal();
		}

		textarea.addEventListener( 'input', function () {
			// Until the answer for this text arrives, Apply asks again (applyModal()).
			showRefusal( '', '' );
			scheduleValidate();
		} );
		document.querySelectorAll( '.perflocale-str-expand-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () { openModal( this ); } );
		} );
		document.querySelector( '.perflocale-str-modal__close' ).addEventListener( 'click', closeModal );
		document.querySelector( '.perflocale-str-modal__backdrop' ).addEventListener( 'click', closeModal );
		document.getElementById( 'perflocale-str-modal-cancel' ).addEventListener( 'click', closeModal );
		applyBtn.addEventListener( 'click', applyModal );
		document.addEventListener( 'keydown', function ( e ) {
			if ( modal.style.display === 'none' ) { return; }
			// The plugin confirm dialog's keys bubble here: they answer it, not this editor.
			if ( document.querySelector( 'dialog.perflocale-confirm-dialog[open]' ) ) { return; }
			if ( e.key === 'Escape' ) { closeModal(); return; }
			// Focus trap: Tab cycles inside the dialog while it is open
			// (aria-modal promises assistive tech exactly that).
			if ( e.key === 'Tab' ) {
				var f = modal.querySelectorAll( 'button,textarea,input,select,a[href]' );
				if ( ! f.length ) { return; }
				var first = f[ 0 ], last = f[ f.length - 1 ];
				if ( e.shiftKey && document.activeElement === first ) { e.preventDefault(); last.focus(); }
				else if ( ! e.shiftKey && document.activeElement === last ) { e.preventDefault(); first.focus(); }
			}
		} );
	}() );

	// Per-row check: red border + warning icon on rows whose value is missing
	// source placeholders, live on keystroke. validate() reads
	// window.perflocaleStrValidate when an event fires.
	( function () {
		var inputs = document.querySelectorAll( '.perflocale-str-input' );
		if ( ! inputs.length ) return;

		// The source is the row's expand-button data-original (one button per
		// language column, all with the same source).
		function getSource( input ) {
			var wrap = input.closest( '.perflocale-str-input-wrap' );
			if ( ! wrap ) return '';
			var btn = wrap.querySelector( '.perflocale-str-expand-btn' );
			return btn ? ( btn.dataset.original || '' ) : '';
		}

		function ensureWarn( wrap ) {
			var icon = wrap.querySelector( '.perflocale-str-input-warn' );
			if ( ! icon ) {
				icon = document.createElement( 'span' );
				icon.className = 'perflocale-str-input-warn';
				icon.textContent = '⚠';
				icon.setAttribute( 'aria-hidden', 'true' );
				wrap.appendChild( icon );
			}
			return icon;
		}

		// The text of a cell the save's check refused, and its title; it counts for exactly that text.
		var refused = new WeakMap();

		// The reason of a refusal under its cell ('' takes it away), also for a screen reader.
		function sayWhy( input, wrap, text ) {
			var next = wrap && wrap.nextElementSibling;
			var line = next && next.classList.contains( 'perflocale-str-input-why' ) ? next : null;
			if ( ! text ) {
				if ( line ) {
					line.remove();
					input.removeAttribute( 'aria-invalid' );
					input.removeAttribute( 'aria-describedby' );
				}
				return;
			}
			if ( ! line ) {
				line = document.createElement( 'p' );
				line.className = 'perflocale-str-input-why';
				line.id = 'perflocale-str-why-' + input.name.replace( /\D+/g, '-' );
				line.setAttribute( 'role', 'status' );
				wrap.after( line );
				input.setAttribute( 'aria-invalid', 'true' );
				input.setAttribute( 'aria-describedby', line.id );
			}
			line.textContent = text;
		}

		function validate( input ) {
			if ( ! window.perflocaleStrValidate ) return;
			var src = getSource( input );
			var val = input.value;
			var wrap = input.closest( '.perflocale-str-input-wrap' );
			var known = refused.get( input );
			input.rows = Math.min( 4, val.split( '\n' ).length );
			sayWhy( input, wrap, known && known.text === val ? known.title : '' );
			if ( known && known.text === val ) {
				input.classList.add( 'perflocale-str-input--invalid' );
				var icon0 = ensureWarn( wrap );
				icon0.style.display = '';
				icon0.title = known.title;
				return;
			}
			// An empty translation is never invalid (the translator has not
			// started yet). A source with no placeholders has nothing to check.
			if ( ! src || ! val.trim() ) {
				input.classList.remove( 'perflocale-str-input--invalid' );
				var icon = wrap && wrap.querySelector( '.perflocale-str-input-warn' );
				if ( icon ) icon.style.display = 'none';
				return;
			}
			var srcTokens = window.perflocaleStrValidate.extract( src );
			if ( srcTokens.length === 0 ) {
				input.classList.remove( 'perflocale-str-input--invalid' );
				var icon2 = wrap && wrap.querySelector( '.perflocale-str-input-warn' );
				if ( icon2 ) icon2.style.display = 'none';
				return;
			}
			var result = window.perflocaleStrValidate.compare( src, val );
			var missing = [];
			srcTokens.forEach( function ( t ) {
				if ( result.states[ t ] === 'missing' ) missing.push( t );
			} );
			if ( missing.length > 0 ) {
				input.classList.add( 'perflocale-str-input--invalid' );
				var icon3 = ensureWarn( wrap );
				icon3.style.display = '';
				icon3.title = perflocaleStrI18n.inputMissing.replace( '%s', missing.join( ', ' ) );
			} else {
				input.classList.remove( 'perflocale-str-input--invalid' );
				var icon4 = wrap && wrap.querySelector( '.perflocale-str-input-warn' );
				if ( icon4 ) icon4.style.display = 'none';
			}
		}

		// Ask the save's own check; an answer for another text, or none, changes nothing.
		function checkCell( input ) {
			var wrap = input.closest( '.perflocale-str-input-wrap' );
			var btn = wrap && wrap.querySelector( '.perflocale-str-expand-btn' );
			var text = input.value;
			if ( ! btn || text.indexOf( '%' ) === -1 || ! window.perflocaleStrValidate ) return;
			window.perflocaleStrValidate.check( parseInt( btn.dataset.stringId, 10 ), parseInt( btn.dataset.languageId, 10 ), [ text ] ).then( function ( data ) {
				if ( data && data.reason && input.value === text ) {
					refused.set( input, { text: text, title: perflocaleStrI18n.refused.replace( '%s', function () { return data.message || data.reason; } ) } );
					validate( input );
				}
			} );
		}

		// Enter saves, as in a one-line field; Shift+Enter breaks the line. 229: Safari's Enter that confirms a character.
		function saveOnEnter( ev ) {
			var save = Array.from( ev.target.form ? ev.target.form.elements : [] ).find( function ( el ) { return el.type === 'submit'; } );
			if ( ev.key === 'Enter' && ! ev.shiftKey && ! ev.isComposing && 229 !== ev.keyCode && save ) {
				ev.preventDefault();
				save.click();
			}
		}

		inputs.forEach( function ( input ) {
			input.addEventListener( 'input', function () { validate( input ); } );
			input.addEventListener( 'keydown', saveOnEnter );
		} );

		// Initial sweep on the next tick: flags pre-filled rows that are
		// missing a placeholder.
		setTimeout( function () { inputs.forEach( validate ); }, 0 );

		// Re-validate a row input on any change event.
		document.addEventListener( 'change', function ( ev ) {
			if ( ev.target.matches && ev.target.matches( '.perflocale-str-input' ) ) {
				validate( ev.target );
				checkCell( ev.target );
			}
		} );
	}() );
}() );
