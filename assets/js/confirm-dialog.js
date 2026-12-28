/**
 * The plugin's confirm dialog: window.perflocaleConfirm( message, options ) -> Promise<boolean>.
 *
 * A modal <dialog> in the plugin's card style (admin-confirm.css); Escape, Cancel and a backdrop click answer false.
 * Options: { title, confirm (button text), danger (red button) }. Labels from perflocaleConfirmDialog (localized).
 */
( function () {
	'use strict';

	var open = null;

	function labels() {
		var l = window.perflocaleConfirmDialog || {};
		return { cancel: l.cancel || 'Cancel', confirm: l.confirm || 'Continue' };
	}

	function el( tag, cls, text ) {
		var node = document.createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function perflocaleConfirm( message, options ) {
		options = options || {};

		// One question at a time: a second one while the first is open is answered "no" (so is a browser without <dialog>).
		if ( open || ! document.body || typeof document.createElement( 'dialog' ).showModal !== 'function' ) {
			return Promise.resolve( false );
		}

		return new Promise( function ( resolve ) {
			var l       = labels();
			var dialog  = el( 'dialog', 'perflocale-confirm-dialog' );
			var card    = el( 'div', 'perflocale-confirm__card' + ( options.danger ? ' is-danger' : '' ) );
			var form    = el( 'form', 'perflocale-confirm__actions' );
			var ok      = el( 'button', 'button button-primary' + ( options.danger ? ' perflocale-confirm__danger' : '' ), options.confirm || l.confirm );
			var cancel  = el( 'button', 'button', l.cancel );
			var focused = document.activeElement;
			var lead    = el( 'p', 'perflocale-confirm__lead', options.title || '' );
			var body    = el( 'p', 'perflocale-confirm__note' );

			String( message || '' ).split( '\n' ).forEach( function ( line, i ) {
				if ( i ) {
					body.appendChild( document.createElement( 'br' ) );
				}
				body.appendChild( document.createTextNode( line ) );
			} );

			dialog.setAttribute( 'aria-modal', 'true' );
			form.method = 'dialog';
			ok.type     = 'submit';
			ok.value    = 'ok';
			cancel.type = 'submit';
			cancel.value = 'cancel';
			form.appendChild( ok );
			form.appendChild( cancel );

			if ( options.title ) {
				lead.id = 'perflocale-confirm-dialog-title';
				dialog.setAttribute( 'aria-labelledby', lead.id );
				card.appendChild( lead );
			} else {
				dialog.setAttribute( 'aria-label', String( message || '' ).split( '\n' )[ 0 ] );
			}

			card.appendChild( body );
			card.appendChild( form );
			dialog.appendChild( card );
			document.body.appendChild( dialog );

			// A click on the backdrop (outside the card) is Cancel.
			dialog.addEventListener( 'click', function ( e ) {
				if ( e.target === dialog ) {
					dialog.close( 'cancel' );
				}
			} );

			dialog.addEventListener( 'close', function () {
				var yes = dialog.returnValue === 'ok';
				open    = null;
				dialog.remove();
				if ( focused && typeof focused.focus === 'function' ) {
					focused.focus();
				}
				resolve( yes );
			} );

			open = dialog;
			dialog.showModal();
			( options.danger ? cancel : ok ).focus();
		} );
	}

	window.perflocaleConfirm = perflocaleConfirm;
}() );
