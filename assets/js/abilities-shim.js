/**
 * PerfLocale - JS-side Abilities API shim.
 *
 * Registers the plugin's six PHP-side abilities with the WordPress JS
 * Abilities API (WP 7.0+) so client-side AI tools and editor extensions
 * (Gutenberg sidebar agents, custom block-toolbar plugins, etc.) can
 * invoke them without hardcoding REST endpoints.
 *
 * Feature-detected: if `window.wp.abilities.register` isn't present
 * (every WP version through 7.0.x at the time of writing), this script
 * is a no-op. The shim activates automatically once core ships the JS
 * side of the API - no plugin update required.
 *
 * NOTE (speculative contract): the JS-side `wp.abilities.register` API is
 * not shipped in any released WordPress yet, so the exact register()
 * signature and whether core expects a caller-supplied `invoke`/`run`
 * callback at all are not final. The REST run route this uses
 * (`/wp-abilities/v1/abilities/{name}/run`) IS shipped and verified in WP
 * 7.0.2. If core ships a different register contract (e.g. it wires the
 * REST transport itself, or names the callback differently), revisit the
 * `register()` payload and runAbility() below. Until then this stays a
 * gated no-op with zero runtime effect - see PERFLOCALE_ABILITIES_JS in
 * the release checklist.
 *
 * @package PerfLocale
 */
( function () {
	'use strict';

	if ( typeof window === 'undefined' || ! window.wp ) {
		return;
	}

	var abilitiesApi = window.wp.abilities;

	if ( ! abilitiesApi || typeof abilitiesApi.register !== 'function' ) {
		return;
	}

	var config = window.perflocaleAbilities || null;

	if ( ! config || ! Array.isArray( config.abilities ) ) {
		return;
	}

	var apiFetch = window.wp.apiFetch;
	var wpUrl    = window.wp.url;

	if ( typeof apiFetch !== 'function' || ! wpUrl || typeof wpUrl.buildQueryString !== 'function' ) {
		return;
	}

	/**
	 * Whether value is a plain object from any realm (an editor iframe has its own Object).
	 *
	 * @param {*} value Value.
	 * @returns {boolean} True for {} literals and Object.create( null ).
	 */
	function isPlainObject( value ) {
		if ( Object.prototype.toString.call( value ) !== '[object Object]' ) {
			return false;
		}

		var proto = Object.getPrototypeOf( value );

		return proto === null || Object.getPrototypeOf( proto ) === null;
	}

	/**
	 * Copies plain objects and arrays into this realm, so wp.url.buildQueryString (its check is
	 * `constructor === Object`) nests them as core does. Depth 16; deeper values pass through.
	 *
	 * @param {*}      value Input value.
	 * @param {number} depth Current depth.
	 * @returns {*} The value, with plain objects and arrays from this realm.
	 */
	function toLocal( value, depth ) {
		if ( depth > 16 || ! value || typeof value !== 'object' ) {
			return value;
		}

		if ( Array.isArray( value ) ) {
			return value.map( function ( item ) {
				return toLocal( item, depth + 1 );
			} );
		}

		if ( ! isPlainObject( value ) ) {
			return value;
		}

		var copy = {};

		Object.keys( value ).forEach( function ( key ) {
			// Assignment would run the __proto__ setter for an own "__proto__" key.
			Object.defineProperty( copy, key, {
				value:        toLocal( value[ key ], depth + 1 ),
				enumerable:   true,
				writable:     true,
				configurable: true
			} );
		} );

		return copy;
	}

	/**
	 * A boolean as core's rest_sanitize_boolean() reads it: "false" and "0" are false.
	 *
	 * @param {*} value Input value.
	 * @returns {boolean} The value.
	 */
	function toBool( value ) {
		return !! value && [ 'false', '0' ].indexOf( String( value ).toLowerCase() ) < 0;
	}

	/**
	 * A language as PHP's sanitize_key() reads it.
	 *
	 * @param {*} value Input value.
	 * @returns {string} The slug.
	 */
	function toKey( value ) {
		return String( value || '' ).replace( /[^A-Za-z0-9_-]/g, '' ).toLowerCase();
	}

	/**
	 * Invoke one ability through core's run route; the method follows its annotations.
	 * Core reads GET/DELETE input from query args `input[key]`, POST from the JSON body
	 * (7.2 class-wp-rest-abilities-v1-run-controller.php get_input_from_request()).
	 *
	 * @param {object} ability Config entry ({ name, readonly, destructive, idempotent }).
	 * @param {object} input   Ability input payload.
	 * @returns {Promise<object>} Resolves with the ability's output payload.
	 */
	function runAbility( ability, input ) {
		var encoded = ability.name.split( '/' ).map( encodeURIComponent ).join( '/' );
		var path    = '/wp-abilities/v1/abilities/' + encoded + '/run';
		var payload = input || {};

		var method = 'POST';

		if ( ability.readonly ) {
			method = 'GET';
		} else if ( ability.destructive && ability.idempotent ) {
			method = 'DELETE';
		}

		if ( method === 'POST' ) {
			// The intent nonce only for the post, language and flag it is bound to (Create: copy; translate: replace edits);
			// the server refuses a cookie write without it.
			var intent  = ( config.intents || {} )[ ability.name ];
			var headers = {};
			var flag    = toBool( intent && intent.edited ? payload.include_edited : payload.copy_content );
			var key     = toKey( payload.target_language ) + ( intent && ( intent.copy || intent.edited ) ? ':' + ( flag ? '1' : '0' ) : '' );

			if ( intent && Number( payload[ intent.param ] ) === Number( intent.id ) && ( intent.nonces || {} )[ key ] ) {
				headers[ 'X-PerfLocale-Intent' ] = intent.nonces[ key ];
			}

			return apiFetch( {
				path:    path,
				method:  method,
				headers: headers,
				data:    { input: payload }
			} );
		}

		var query = wpUrl.buildQueryString( { input: toLocal( payload, 0 ) } );

		return apiFetch( {
			path:   query ? path + '?' + query : path,
			method: method
		} );
	}

	config.abilities.forEach( function ( ability ) {
		if ( ! ability || typeof ability.name !== 'string' ) {
			return;
		}

		try {
			abilitiesApi.register( ability.name, {
				label:        ability.label        || ability.name,
				description:  ability.description  || '',
				inputSchema:  ability.inputSchema  || null,
				outputSchema: ability.outputSchema || null,
				invoke:       function ( input ) {
					return runAbility( ability, input );
				}
			} );
		} catch ( e ) {
			// Registration failed (duplicate name, schema validation, etc.).
			// Swallow per-ability so one bad entry doesn't take down the
			// whole shim.
			if ( window.console && typeof window.console.warn === 'function' ) {
				window.console.warn( '[perflocale] failed to register ability ' + ability.name + ': ' + e.message );
			}
		}
	} );
} )();
