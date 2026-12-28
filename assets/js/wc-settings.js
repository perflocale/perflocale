/**
 * PerfLocale - WooCommerce settings subtab JS.
 *
 * One interactive widget on the WooCommerce subtab ("Sync Now" is a link
 * to the confirm page, stopped while the form has unsaved changes):
 *
 *   "Create Page Translations" button - POST to admin-ajax.php
 *      (action=perflocale_create_wc_pages), drive a progress bar while
 *      it runs, render the per-page status table on completion.
 *
 * Show/hide of conditional rows (currency-per-lang toggle drives
 * exchange-rate matrix visibility; auto-sync toggle drives provider /
 * interval / status visibility; provider select drives API-key row
 * visibility) is handled by the generic addon-settings-conditional.js
 * via data-perflocale-show-if attrs on the rendered <tr> rows.
 *
 * Localised data on `perflocaleWcData` is set by the PHP enqueue: the
 * nonce + an i18n bag. If it's absent the script no-ops gracefully.
 */
( function () {
	'use strict';

	if ( typeof perflocaleWcData === 'undefined' ) {
		return;
	}

	var d = perflocaleWcData;

	// Escape dynamic text before it ever reaches innerHTML. Server responses
	// (page-creation detail labels) are not
	// guaranteed HTML-safe, so mirror the helper used in jobs.js.
	var escapeHtml = function ( s ) {
		return String( s ).replace( /[&<>"']/g, function ( c ) {
			return ( {
				'&': '&amp;',
				'<': '&lt;',
				'>': '&gt;',
				'"': '&quot;',
				"'": '&#39;'
			} )[ c ];
		} );
	};

	// ── Auto-sync read-only toggling for rate inputs ─────────────
	// When auto-sync is ON, the per-language rate inputs become
	// readonly (the live API owns them). When OFF, users edit them
	// manually. The conditional-fields JS handles row visibility;
	// this one block handles the readonly attribute on the inputs
	// inside the always-visible currency-matrix row.
	function applyRateReadonly() {
		var autoSyncToggle = document.getElementById( 'perflocale-auto-sync-toggle' );
		var currencyToggle = document.getElementById( 'perflocale-wc-currency-toggle' );

		var readonly = (
			autoSyncToggle && autoSyncToggle.checked &&
			currencyToggle && currencyToggle.checked
		);

		// A row ticked Manual stays editable: its rate is never synced.
		document.querySelectorAll( '.perflocale-rate-input' ).forEach( function ( input ) {
			var cell   = input.closest( 'td' );
			var manual = cell ? cell.querySelector( 'input[name$="[manual_rate]"]' ) : null;
			input.readOnly = !! readonly && ! ( manual && manual.checked );
		} );
	}

	// ── Create WC Page Translations button ───────────────────────
	function bindCreatePages() {
		var btn = document.getElementById( 'perflocale-create-wc-pages' );
		if ( ! btn ) { return; }

		btn.addEventListener( 'click', function () {
			var progress = document.getElementById( 'perflocale-wc-progress' );
			var bar      = document.getElementById( 'perflocale-wc-bar' );
			var status   = document.getElementById( 'perflocale-wc-status' );
			var percent  = document.getElementById( 'perflocale-wc-percent' );
			var result   = document.getElementById( 'perflocale-wc-pages-result' );

			btn.disabled = true;
			if ( progress ) progress.style.display = 'block';
			if ( bar )      { bar.style.width = '0'; bar.style.background = '#2271b1'; }
			if ( status )   status.textContent = d.i18nCreatingPages;
			if ( percent )  percent.textContent = '';
			if ( result )   result.innerHTML = '';

			// Indeterminate-ish progress: tick the bar up to 90% while we
			// wait for the response; jump to 100% when it arrives.
			var pct = 0;
			var pInterval = setInterval( function () {
				pct = Math.min( pct + Math.random() * 15, 90 );
				if ( bar )     bar.style.width    = pct + '%';
				if ( percent ) percent.textContent = Math.round( pct ) + '%';
			}, 300 );

			var data = new FormData();
			data.append( 'action', 'perflocale_create_wc_pages' );
			data.append( '_nonce', d.createPagesNonce );

			var send = function () {
				return fetch( ajaxurl, { method: 'POST', body: data, credentials: 'same-origin' } )
					.then( function ( r ) { return r.json(); } );
			};

			// While imported WPML, Polylang or TranslatePress data is missing,
			// the tool answers with a question first; resend only on OK.
			send()
				.then( function ( resp ) {
					if ( resp && ! resp.success && resp.data && resp.data.code === 'perflocale_unimported_source' && typeof window.perflocaleConfirm === 'function' ) {
						return window.perflocaleConfirm( resp.data.message + '\n\n' + ( resp.data.confirm || '' ) ).then( function ( yes ) {
							if ( ! yes ) {
								return resp;
							}
							data.append( 'continue_unimported', '1' );
							return send();
						} );
					}
					return resp;
				} )
				.then( function ( resp ) {
					clearInterval( pInterval );
					if ( bar )     bar.style.width    = '100%';
					if ( percent ) percent.textContent = '100%';
					btn.disabled = false;
					if ( ! result ) { return; }

					if ( ! resp.success ) {
						if ( bar )    bar.style.background = '#d63638';
						if ( status ) status.textContent   = d.i18nFailed;
						result.innerHTML = '<p style="color:#d63638;margin:0;">' + escapeHtml( ( resp.data && resp.data.message ) || d.i18nFailedDot ) + '</p>';
						return;
					}

					if ( bar )    bar.style.background = '#00a32a';
					if ( status ) status.textContent   = resp.data.message || d.i18nDone;

					var html = '';
					if ( resp.data.details && resp.data.details.length ) {
						html += '<table class="widefat striped" style="max-width:420px;"><tbody>';
						resp.data.details.forEach( function ( line ) {
							var parts = line.split( ': ' );
							var label = parts[ 0 ] || '';
							var st    = parts[ 1 ] || '';
							var isNew = st.indexOf( 'created' ) !== -1;
							var color = isNew ? '#00a32a' : '#6b7280';
							var icon  = isNew ? '&#10003;' : '-';
							html += '<tr><td style="padding:4px 8px;">' + escapeHtml( label ) + '</td>';
							html += '<td style="padding:4px 8px;color:' + color + ';white-space:nowrap;">' + icon + ' ' + escapeHtml( st ) + '</td></tr>';
						} );
						html += '</tbody></table>';
					}
					result.innerHTML = html;
				} )
				.catch( function () {
					clearInterval( pInterval );
					if ( bar )     { bar.style.width = '100%'; bar.style.background = '#d63638'; }
					if ( percent ) percent.textContent = '';
					if ( status )  status.textContent  = d.i18nNetworkErr;
					btn.disabled = false;
				} );
		} );
	}

	function init() {
		applyRateReadonly();

		// Re-apply readonly on changes to either toggle.
		var autoSyncToggle = document.getElementById( 'perflocale-auto-sync-toggle' );
		var currencyToggle = document.getElementById( 'perflocale-wc-currency-toggle' );
		if ( autoSyncToggle ) autoSyncToggle.addEventListener( 'change', applyRateReadonly );
		if ( currencyToggle ) currencyToggle.addEventListener( 'change', applyRateReadonly );
		document.querySelectorAll( 'input[name$="[manual_rate]"]' ).forEach( function ( box ) {
			box.addEventListener( 'change', applyRateReadonly );
		} );

		bindRowEdits();
		bindSyncNow();
		bindCreatePages();
	}

	// Whether a field differs from what the page was printed with.
	function isEdited( field ) {
		if ( field.options ) {
			var opts = Array.prototype.slice.call( field.options );
			var none = 'select-one' === field.type && ! opts.some( function ( o ) { return o.defaultSelected; } );
			return opts.some( function ( o, i ) { return o.selected !== ( none ? 0 === i : o.defaultSelected ); } );
		}
		if ( 'checkbox' === field.type || 'radio' === field.type ) { return field.checked !== field.defaultChecked; }
		return undefined !== field.defaultValue && field.value !== field.defaultValue; // A button has no default.
	}

	// The link leaves the page and the sync reads saved settings only: unsaved edits would be lost and prices change.
	function bindSyncNow() {
		var link = document.getElementById( 'perflocale-sync-now' );
		var form = link && link.closest( 'form' );
		var note = document.getElementById( 'perflocale-sync-unsaved' );
		if ( ! form || ! note ) { return; }

		// auxclick: the middle button opens the link in a new tab.
		[ 'click', 'auxclick' ].forEach( function ( type ) {
			link.addEventListener( type, function ( e ) {
				var edited = Array.prototype.some.call( form.elements, isEdited );
				if ( edited ) { e.preventDefault(); }
				note.textContent = edited ? d.i18nUnsaved : '';
			} );
		} );
	}

	// A rate typed into its own input is the owner's number, even when it reads like the shown one; a synced row whose
	// code changes loses the old code's number (the save would refuse it).
	function bindRowEdits() {
		document.querySelectorAll( '.perflocale-rate-input' ).forEach( function ( input ) {
			var row   = input.closest( 'tr' );
			var typed = row ? row.querySelector( '.perflocale-rate-typed' ) : null;
			var code  = row ? row.querySelector( 'input[name$="[currency_code]"]' ) : null;

			input.addEventListener( 'input', function () {
				if ( typed ) { typed.value = '1'; }
			} );

			if ( code && 'r' === input.getAttribute( 'data-mode' ) ) {
				code.addEventListener( 'input', function () {
					input.value = '';
				} );
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
