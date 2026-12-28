/**
 * PerfLocale - Gutenberg Editor Sidebar Panel
 *
 * Renders a translation panel directly in the document sidebar (Post tab)
 * using PluginDocumentSettingPanel for a native, integrated feel.
 *
 * @package PerfLocale
 */

/* global wp, perflocaleEditor */
( function() {
	'use strict';

	var registerPlugin = wp.plugins.registerPlugin;
	// wp.editor's panel since 6.6; reading wp.editPost's copy there logs a deprecation.
	var PluginDocumentSettingPanel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || wp.editPost.PluginDocumentSettingPanel;
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var ToggleControl = wp.components.ToggleControl;

	var config = perflocaleEditor || {};
	var i18n = config.i18n || {};
	// The waiting updates of this post and its translations, keyed by post
	// id, read once on the server while the screen rendered.
	var updates = config.updates || {};
	// "Resync from source": present only for a user and post type the
	// handler accepts. The result or estimate step of the previous press
	// arrives as one notice, only after that press's redirect.
	var resync = config.resync || null;
	var resyncNotice = config.resyncNotice || null;

	/**
	 * The "Resync from source" address of a language (or every language):
	 * the handler's arguments, without the nonce (a press posts it).
	 *
	 * @param {string} lang Language slug, or 'all'.
	 * @return {string} URL.
	 */
	function resyncUrl( lang ) {
		return resync.url +
			'?action=perflocale_resync' +
			'&post=' + encodeURIComponent( config.postId ) +
			'&lang=' + encodeURIComponent( lang ) +
			'&return=edit';
	}

	// Set while a posted press's navigation is under way.
	var posting = false;

	window.addEventListener( 'pageshow', function() {
		posting = false;
	} );

	/**
	 * Post an admin-post handler's address with its nonce as `_wpnonce` (the handlers act only on POST). Once until
	 * the page is shown again, or 3 s when the page did not leave.
	 *
	 * @param {string}    url      Address.
	 * @param {string}    nonce    Nonce.
	 * @param {?Function} [onPost] Called once the press is posted, before the form is submitted.
	 * @param {Object}    [fields] More body fields, by name.
	 */
	function postTo( url, nonce, onPost, fields ) {
		if ( posting ) {
			return;
		}
		posting = true;
		window.setTimeout( function() {
			posting = false;
		}, 3000 );

		if ( onPost ) {
			onPost();
		}

		var form = document.createElement( 'form' );
		var field = document.createElement( 'input' );
		form.method = 'post';
		form.action = url;
		form.hidden = true;
		field.type = 'hidden';
		field.name = '_wpnonce';
		field.value = nonce || '';
		form.appendChild( field );
		Object.keys( fields || {} ).forEach( function( name ) {
			var extra = document.createElement( 'input' );
			extra.type = 'hidden';
			extra.name = name;
			extra.value = String( fields[ name ] );
			form.appendChild( extra );
		} );
		document.body.appendChild( form );
		form.submit();
	}

	/**
	 * Whether a click is a plain one (no modifier key, main button): only
	 * that posts; any other opens the address, whose handler then shows a
	 * button that posts it.
	 *
	 * @param {Object} ev Click event.
	 * @return {boolean} Plain.
	 */
	function plainClick( ev ) {
		return ev.button === 0 && ! ev.metaKey && ! ev.ctrlKey && ! ev.shiftKey && ! ev.altKey;
	}

	/**
	 * Fire perflocale.resync.started for a press that posts a run, before the page leaves.
	 *
	 * @param {string} lang Language slug, or 'all'.
	 */
	function resyncStarted( lang ) {
		/**
		 * @hook perflocale.resync.started
		 * @kind action
		 * @since 1.0.8
		 * @cardinality run
		 * @fires A press on a Resync link of the Translations panel that posts a run, before the page leaves (synchronous work only): a plain click, or in machine mode the Start beside the panel's inline estimate. Its result ends the run on the editor load after the redirect; a modifier click opens the handler's page and fires nothing.
		 * @context {EditorContext} context
		 * @property {?Language} context.targetLanguage The translation to update; null for Resync all translations.
		 * @example wp.hooks.addAction( 'perflocale.resync.started', 'acme/log', function ( ctx ) {
		 *     console.log( 'resync', ctx.post.id, ctx.targetLanguage ? ctx.targetLanguage.slug : 'all' );
		 * } );
		 */
		doAction( 'perflocale.resync.started', editorContext( lastRows, {
			targetLanguage: 'all' === lang ? null : rowLanguageBySlug( lastRows, lang )
		} ) );
	}

	/**
	 * Fire perflocale.resync.estimated for the panel's estimate of a press.
	 *
	 * @param {string} lang Language slug, or 'all'.
	 * @param {Object} data The estimate's answer.
	 */
	function resyncEstimated( lang, data ) {
		var notice = data && data.notice ? data.notice : null;

		/**
		 * @hook perflocale.resync.estimated
		 * @kind action
		 * @since 1.0.8.1
		 * @cardinality per-response
		 * @fires Once per estimate the Translations panel receives for Resync from source or Resync all translations, with machine translation as the changed parts, before it shows the estimate or starts a run that sends nothing.
		 * @context {EditorContext} context
		 * @property {?Language} context.targetLanguage The translation to update; null for Resync all translations.
		 * @property {boolean} context.startsAtOnce The run sends nothing, so it starts without a Start.
		 * @property {string} context.status The estimate's status: info, or warning when Start is refused.
		 * @property {string} context.message The estimate's text as one string ('' when it starts at once).
		 * @property {boolean} context.canStart The panel shows Start.
		 * @example wp.hooks.addAction( 'perflocale.resync.estimated', 'acme/log', function ( ctx ) {
		 *     console.log( 'resync estimate', ctx.canStart ? 'Start offered' : 'no Start', ctx.message );
		 * } );
		 */
		doAction( 'perflocale.resync.estimated', editorContext( lastRows, {
			targetLanguage: 'all' === lang ? null : rowLanguageBySlug( lastRows, lang ),
			startsAtOnce:   !! ( data && 'now' === data.start ),
			status:         notice ? String( notice.status || '' ) : '',
			message:        notice ? String( notice.text || '' ) : '',
			canStart:       !! ( notice && notice.start && notice.start.nonce )
		} ) );
	}

	/**
	 * Post a per-post press: the handler starts it at once or shows its estimate step.
	 *
	 * @param {string} lang Language slug, or 'all'.
	 */
	function postResync( lang ) {
		postTo( resyncUrl( lang ), resyncNonce( lang ), function() {
			resyncStarted( lang );
		} );
	}

	/**
	 * The inline estimate of a press (machine mode): `{start: 'now'}`, or `{notice}` with its text and Start.
	 *
	 * @param {string} lang Language slug, or 'all'.
	 * @return {Promise<Object>} The answer's data.
	 */
	function fetchEstimate( lang ) {
		var body = new window.FormData();
		body.append( 'action', 'perflocale_resync_estimate' );
		body.append( '_wpnonce', resyncNonce( lang ) );
		body.append( 'post', String( config.postId ) );
		body.append( 'lang', lang );

		return window.fetch( resync.estimate, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function( response ) {
				return response.json();
			} )
			.then( function( json ) {
				if ( ! json || ! json.success || ! json.data ) {
					throw new Error( 'estimate' );
				}

				return json.data;
			} );
	}

	/**
	 * A resync link, disabled while the post has unsaved changes (the run
	 * reads the saved version); disabled, it stays focusable. A plain
	 * click posts it with the nonce, or calls `onPress` when given. None
	 * without its nonce (the rows read did not send one).
	 *
	 * @param {string}    lang      Language slug, or 'all'.
	 * @param {string}    label     Link text.
	 * @param {boolean}   dirty     Unsaved changes.
	 * @param {string}    extra     Extra class.
	 * @param {?Function} [onPress] Handles a plain click instead of posting.
	 * @return {?Object} Element.
	 */
	function resyncLink( lang, label, dirty, extra, onPress ) {
		if ( ! resyncNonce( lang ) ) {
			return null;
		}

		return el( 'a', {
			key: 'resync-' + lang,
			className: 'perflocale-panel-resync' + ( extra ? ' ' + extra : '' ) + ( dirty ? ' is-disabled' : '' ),
			href: dirty ? undefined : resyncUrl( lang ),
			role: dirty ? 'link' : undefined,
			tabIndex: dirty ? 0 : undefined,
			'aria-disabled': dirty ? 'true' : undefined,
			title: dirty ? ( i18n.saveFirst || __( 'Save first: Resync uses the saved version.', 'perflocale' ) ) : undefined,
			onClick: function( ev ) {
				if ( dirty ) {
					ev.preventDefault();
				} else if ( plainClick( ev ) ) {
					ev.preventDefault();

					if ( onPress ) {
						onPress();
					} else {
						postResync( lang );
					}
				}
			}
		}, label );
	}

	// ---------------------------------------------------------------
	// JavaScript hooks (wp.hooks). Language, PostRef and EditorContext
	// are described in block-toolbar.js.
	// ---------------------------------------------------------------

	var hookWarned = {};

	// The rows of the last accepted Translations response, unfiltered.
	var lastRows = [];

	// That response's intent nonces ({ create, assign }) for the X-PerfLocale-Intent header, and its
	// ReSync nonces per language (`resync`), each bound to this post and language.
	var lastIntent = {};

	/**
	 * The ReSync nonce of a language (or 'all') for this post, from the last rows read; '' when it sent none.
	 *
	 * @param {string} lang Language slug, or 'all'.
	 * @return {string} Nonce.
	 */
	function resyncNonce( lang ) {
		return ( lastIntent.resync && lastIntent.resync[ lang ] ) || '';
	}

	// With SCRIPT_DEBUG: one console warning per hook and page load.
	function hookWarn( name, why ) {
		if ( config.debug && ! hookWarned[ name ] && window.console ) {
			hookWarned[ name ] = true;
			window.console.warn( 'PerfLocale: ' + name + ': ' + why );
		}
	}

	// wp.hooks.applyFilters on a copy of `value` (plain data), in a
	// try/catch: a callback that throws, or a result `accept` refuses, gives
	// the unfiltered value, whatever the callback changed in its copy.
	function applyFilters( name, value, context, accept ) {
		var out;

		try {
			out = wp.hooks.applyFilters( name, JSON.parse( JSON.stringify( value ) ), context );
		} catch ( e ) {
			hookWarn( name, 'a callback threw; the unfiltered value is used.' );
			return value;
		}

		if ( accept( out ) ) {
			return out;
		}

		hookWarn( name, 'a callback returned a value the hook does not accept; the unfiltered value is used.' );
		return value;
	}

	// wp.hooks.doAction in a try/catch: a callback that throws does not stop the panel.
	function doAction( name, context ) {
		try {
			wp.hooks.doAction( name, context );
		} catch ( e ) {
			hookWarn( name, 'a callback threw.' );
		}
	}

	// The previous press's result notice until its hook fired: the server's
	// outcome, as the notice status alone does not tell a refusal from a run.
	var resyncResult = resyncNotice && resyncNotice.text && /^(done|background|failed)$/.test( String( resyncNotice.outcome || '' ) ) ? resyncNotice : null;

	// The result hook of the previous press, once, after the first rows request settled.
	function resyncResultHook() {
		var result = resyncResult;

		if ( ! result ) {
			return;
		}

		resyncResult = null;

		if ( 'failed' === result.outcome ) {
			/**
			 * @hook perflocale.resync.failed
			 * @kind action
			 * @since 1.0.8
			 * @cardinality run
			 * @fires Once on the editor load that shows the result notice of a press that did not run (refused, not allowed or an error), after the panel's first rows request settled.
			 * @context {EditorContext} context
			 * @property {string} context.status The notice's status: warning (refused) or error.
			 * @property {string} context.message The text the notice shows.
			 * @example wp.hooks.addAction( 'perflocale.resync.failed', 'acme/log', function ( ctx ) {
			 *     console.warn( 'resync did not run', ctx.message );
			 * } );
			 */
			doAction( 'perflocale.resync.failed', editorContext( lastRows, {
				status:  String( result.status || '' ),
				message: String( result.text )
			} ) );

			return;
		}

		/**
		 * @hook perflocale.resync.completed
		 * @kind action
		 * @since 1.0.8
		 * @cardinality run
		 * @fires Once on the editor load that shows the result notice of a press that ran, after the panel's first rows request settled. The estimate step fires nothing; a run cancelled there has no terminal action.
		 * @context {EditorContext} context
		 * @property {string} context.status The notice's status: success (every translation done), warning (some not updated: see message) or info (queued).
		 * @property {boolean} context.background The run, or its rest, continues as a background job (perflocale.jobs.statusChanged, type content_resync).
		 * @property {string} context.message The text the notice shows.
		 * @example wp.hooks.addAction( 'perflocale.resync.completed', 'acme/log', function ( ctx ) {
		 *     console.log( 'resync', ctx.status, ctx.background ? 'continues in the background' : 'done' );
		 * } );
		 */
		doAction( 'perflocale.resync.completed', editorContext( lastRows, {
			status:     String( result.status || '' ),
			background: 'background' === result.outcome,
			message:    String( result.text )
		} ) );
	}

	// The Language object of a Translations row.
	function rowLanguage( row ) {
		return {
			slug:       String( row.slug ),
			locale:     String( row.locale || '' ),
			name:       String( row.name || '' ),
			nativeName: String( row.native_name || row.name || '' ),
			isDefault:  !! row.is_default
		};
	}

	function findRow( rows, test ) {
		for ( var i = 0; i < rows.length; i++ ) {
			if ( rows[ i ] && test( rows[ i ] ) ) {
				return rows[ i ];
			}
		}

		return null;
	}

	function rowLanguageBySlug( rows, slug ) {
		var row = findRow( rows, function ( r ) { return r.slug === slug; } );

		return row ? rowLanguage( row ) : null;
	}

	/**
	 * The editor context plus `extra`. The rows are permission-scoped: a
	 * sibling the user may not view has no id, so it is never sourcePost.
	 *
	 * @returns {EditorContext}
	 */
	function editorContext( rows, extra ) {
		var current = findRow( rows, function ( r ) { return r.is_current; } );
		var source  = findRow( rows, function ( r ) { return r.is_default && ! r.is_current && r.post_id; } );

		return Object.assign( {
			version:    1,
			post:       {
				id:       Number( config.postId ) || 0,
				type:     String( config.postType || '' ),
				language: current ? rowLanguage( current ) : null
			},
			sourcePost: ( current && ! current.is_default && source )
				? { id: Number( source.post_id ), language: rowLanguage( source ) }
				: null
		}, extra );
	}

	// A row of the perflocale.editorSidebar.rows filter.
	function hookRow( row ) {
		return {
			language:       rowLanguage( row ),
			isCurrent:      !! row.is_current,
			hasTranslation: !! row.has_translation,
			translation:    row.post_id
				? { id: Number( row.post_id ), status: String( row.post_status || '' ), editUrl: row.edit_url || null }
				: null
		};
	}

	// The server rows to show, in the order the filter returned: each row
	// matched by language.slug at most once, unknown or malformed entries
	// dropped, the current-language row kept at its own position.
	function filterRows( rows ) {
		/**
		 * @hook perflocale.editorSidebar.rows
		 * @kind filter
		 * @since 1.0.7.4
		 * @cardinality per-response
		 * @fires Once per accepted list response of the Translations panel, before it is stored; the result is kept, not applied again on render.
		 * @param {Array<{language: Language, isCurrent: boolean, hasTranslation: boolean, translation: ?{id: number, status: string, editUrl: ?string}}>} rows One row per language; translation is null when there is none or the user may not view it.
		 * @returns {Array<Object>} Rows of the input (matched by language.slug, each at most once): hide or reorder only. Unknown or malformed entries are dropped and the current-language row is always kept; anything but an array leaves the rows unfiltered.
		 * @context {EditorContext} context
		 * @example wp.hooks.addFilter( 'perflocale.editorSidebar.rows', 'acme/hide-fr', function ( rows ) {
		 *     return rows.filter( function ( row ) { return row.language.slug !== 'fr'; } );
		 * } );
		 */
		var out = applyFilters( 'perflocale.editorSidebar.rows', rows.map( hookRow ), editorContext( rows, {} ), Array.isArray );
		var at = {};
		var used = {};
		var result = [];
		var dropped = false;

		rows.forEach( function ( row, i ) { at[ row.slug ] = i; } );

		out.forEach( function ( r ) {
			var slug = r && r.language && typeof r.language.slug === 'string' ? r.language.slug : null;

			if ( slug === null || ! Object.prototype.hasOwnProperty.call( at, slug ) || used[ slug ] ) {
				dropped = true;
				return;
			}

			used[ slug ] = true;
			result.push( rows[ at[ slug ] ] );
		} );

		if ( dropped ) {
			hookWarn( 'perflocale.editorSidebar.rows', 'unknown, repeated or malformed rows were dropped.' );
		}

		rows.forEach( function ( row, i ) {
			if ( row.is_current && ! used[ row.slug ] ) {
				result.splice( Math.min( i, result.length ), 0, row );
			}
		} );

		return result;
	}

	// Why machine translation was not saved, by the Create action for this
	// translation or by auto-translate on publish for this post: the server
	// hands the text over once, when the editor opens the post. Shown as
	// plain text.
	if ( config.mtCreateNotice ) {
		wp.data.dispatch( 'core/notices' ).createNotice(
			'warning',
			String( config.mtCreateNotice ),
			{ id: 'perflocale-mt-create', isDismissible: true }
		);
	}

	// The items that did not copy to this translation (MetaBox's admin notice,
	// which the block editor hides). Dismiss posts the classic button's form.
	var copyWarning = config.copyWarning || null;

	if ( copyWarning && copyWarning.text ) {
		wp.data.dispatch( 'core/notices' ).createWarningNotice(
			String( copyWarning.text ),
			{
				id: 'perflocale-copy-warning',
				isDismissible: true,
				actions: [ {
					label: String( copyWarning.label ),
					onClick: function() {
						postTo( copyWarning.url, copyWarning.nonce, null, { action: copyWarning.action, post: copyWarning.post } );
					}
				} ]
			}
		);
	}

	function PerfLocalePanel() {
		// Per-post sync opt-out flag, read/written through the registered
		// REST meta (all hooks at top level - React rules of hooks).
		var postMeta = useSelect( function ( select ) {
			return select( 'core/editor' ).getEditedPostAttribute( 'meta' );
		}, [] );
		var editPost = useDispatch( 'core/editor' ).editPost;
		var isDirty = useSelect( function ( select ) {
			var editor = select( 'core/editor' );

			return !! ( editor && editor.isEditedPostDirty && editor.isEditedPostDirty() );
		}, [] );

		var stateData = useState( [] );
		var languages = stateData[0];
		var setLanguages = stateData[1];

		var unassignedState = useState( false );
		var isUnassigned = unassignedState[0];
		var setIsUnassigned = unassignedState[1];

		var loadingState = useState( true );
		var isLoading = loadingState[0];
		var setIsLoading = loadingState[1];

		var busyState = useState( null );
		var busySlug = busyState[0];
		var setBusySlug = busyState[1];

		// The resync bar's inline estimate: null, or {lang} plus loading, notice or error.
		var estimateState = useState( null );
		var estimate = estimateState[0];
		var setEstimate = estimateState[1];
		var estimateTokenRef = useRef( 0 );

		// An unsaved change makes a shown estimate stale.
		useEffect( function() {
			if ( isDirty ) {
				++estimateTokenRef.current;
				setEstimate( null );
			}
		}, [ isDirty ] );

		/**
		 * The resync bar's press: without machine mode it posts at once; with it, the estimate shows beside Start,
		 * and a press that sends nothing posts at once.
		 *
		 * @param {string} lang Language slug, or 'all'.
		 */
		function pressResync( lang ) {
			if ( ! resync.estimate ) {
				postResync( lang );
				return;
			}

			var myToken = ++estimateTokenRef.current;

			setEstimate( { lang: lang, loading: true } );
			fetchEstimate( lang ).then( function( data ) {
				if ( myToken !== estimateTokenRef.current ) {
					return;
				}

				resyncEstimated( lang, data );

				if ( 'now' === data.start ) {
					setEstimate( null );
					postResync( lang );
					return;
				}

				setEstimate( { lang: lang, notice: data.notice || null } );
			} ).catch( function() {
				if ( myToken === estimateTokenRef.current ) {
					setEstimate( { lang: lang, error: true } );
				}
			} );
		}

		/**
		 * The inline estimate under the resync bar: its text, Start (posts the stored run) and Cancel (hides it).
		 *
		 * @return {?Object} Element.
		 */
		function estimateBox() {
			if ( ! estimate || isDirty ) {
				return null;
			}

			if ( estimate.loading ) {
				return el( 'p', { className: 'perflocale-panel-resync-estimate', role: 'status' },
					el( 'span', { className: 'perflocale-panel-spinner' } ),
					' ',
					i18n.estimating || __( 'Estimating...', 'perflocale' )
				);
			}

			var notice = estimate.notice;
			var text = estimate.error || ! notice ? ( i18n.estimateError || __( 'The estimate could not be loaded. Try again.', 'perflocale' ) ) : String( notice.text || '' );
			var start = notice && notice.start && notice.start.nonce ? notice.start : null;
			var lang = estimate.lang;

			// The estimate's figures as a list; `text` is the fallback (an error or an older server).
			var lines = ! estimate.error && notice && Array.isArray( notice.lines ) ? notice.lines : [];
			var body = lines.length
				? el( 'div', { 'aria-live': 'polite' },
					notice.title ? el( 'p', null, el( 'strong', null, String( notice.title ) ) ) : null,
					el( 'ul', { className: 'perflocale-panel-resync-estimate-lines' }, lines.map( function( line, i ) {
						return el( 'li', { key: 'line-' + i }, String( line ) );
					} ) ),
					notice.refusal ? el( 'p', null, String( notice.refusal ) ) : null
				)
				: el( 'p', { 'aria-live': 'polite' }, text );

			return el( 'div', { className: 'perflocale-panel-resync-estimate' },
				body,
				( notice && notice.links ? notice.links : [] ).map( function( link, i ) {
					return el( 'p', { key: 'link-' + i },
						el( 'a', {
							href: link.url,
							onClick: link.nonce ? function( ev ) {
								ev.preventDefault();
								postTo( link.url, link.nonce );
							} : undefined
						}, link.label )
					);
				} ),
				el( 'p', { className: 'perflocale-panel-resync-estimate-actions' },
					start ? el( 'button', {
						type: 'button',
						className: 'components-button is-primary',
						onClick: function() {
							postTo( start.url, start.nonce, function() {
								resyncStarted( lang );
							} );
						}
					}, start.label || i18n.start || __( 'Start', 'perflocale' ) ) : null,
					start ? ' ' : null,
					el( 'button', {
						type: 'button',
						className: 'components-button is-secondary',
						onClick: function() {
							++estimateTokenRef.current;
							setEstimate( null );
						}
					}, i18n.cancel || __( 'Cancel', 'perflocale' ) )
				)
			);
		}

		// In-flight request token shared across every fetchTranslations()
		// call site (mount, post-assign, post-publish, etc.). When a new
		// call starts, the prior request's response is discarded - that
		// way a slow in-flight request can't overwrite the state with
		// stale data after a faster follow-up has already settled. The
		// alternative AbortController approach isn't portable across all
		// `apiFetch` middleware chains; an "is this still the latest?"
		// token works everywhere. Stored in a ref so it persists across
		// re-renders - a plain `var` would reset to 0 every render and the
		// stale-response guard would never actually discard an older fetch.
		var fetchTokenRef = useRef( 0 );

		function fetchTranslations() {
			var myToken = ++fetchTokenRef.current;

			setIsLoading( true );
			apiFetch( {
				path: 'perflocale/v1/translations/post/' + config.postId
			} ).then( function( response ) {
				if ( myToken !== fetchTokenRef.current ) {
					// A newer call started after we did; let that one
					// own the final state. We still bail out of our
					// own loading state so the spinner doesn't stick
					// if our request was the slow one.
					return;
				}
				if ( response && response.languages ) {
					lastRows = response.languages;
					lastIntent = response.intent || {};
					setLanguages( filterRows( response.languages ) );
					setIsUnassigned( !! response.is_unassigned );
				}
				resyncResultHook();
				setIsLoading( false );
			} ).catch( function() {
				if ( myToken !== fetchTokenRef.current ) {
					return;
				}
				resyncResultHook();
				setIsLoading( false );
			} );
		}

		function handleAssignLanguage( langSlug ) {
			setBusySlug( langSlug );
			apiFetch( {
				path: 'perflocale/v1/translations/post/' + config.postId + '/language',
				method: 'POST',
				headers: { 'X-PerfLocale-Intent': ( lastIntent.assign && lastIntent.assign[ langSlug ] ) || '' },
				data: { slug: langSlug }
			} ).then( function( res ) {
				setBusySlug( null );

				// A published post moved to a prefixed URL: name both addresses (no redirect is kept).
				if ( res && res.moved && res.moved.from && res.moved.to ) {
					wp.data.dispatch( 'core/notices' ).createNotice(
						'warning',
						wp.i18n.sprintf(
							/* translators: 1: old URL, 2: new URL. */
							__( 'The language change moved this post: its address is now %2$s (it was %1$s).', 'perflocale' ),
							res.moved.from,
							res.moved.to
						),
						{ id: 'perflocale-url-moved', isDismissible: true }
					);
				}

				/**
				 * @hook perflocale.translation.languageAssigned
				 * @kind action
				 * @since 1.0.7.4
				 * @cardinality transition
				 * @fires After Set as <language> succeeded (offered only on a post with no language).
				 * @context {EditorContext} context
				 * @property {?Language} context.language The language the post now has.
				 * @example wp.hooks.addAction( 'perflocale.translation.languageAssigned', 'acme/log', function ( ctx ) {
				 *     console.log( ctx.post.id, ctx.language && ctx.language.slug );
				 * } );
				 */
				doAction( 'perflocale.translation.languageAssigned', editorContext( lastRows, {
					language: rowLanguageBySlug( lastRows, langSlug )
				} ) );

				fetchTranslations();
			} ).catch( function() {
				setBusySlug( null );
				// A 409 means the panel's view is stale (the language was
				// assigned server-side, e.g. on save). Re-fetch so the panel
				// converges on reality instead of keeping dead buttons.
				fetchTranslations();
			} );
		}

		useEffect( function() {
			if ( config.postId ) {
				fetchTranslations();
			}

			// The previous press's result or estimate step, once.
			if ( resyncNotice && resyncNotice.text ) {
				wp.data.dispatch( 'core/notices' ).createNotice(
					resyncNotice.status || 'info',
					resyncNotice.text,
					{
						id: 'perflocale-resync',
						isDismissible: true,
						actions: ( resyncNotice.actions || [] ).map( function( action ) {
							// A handler's action (Start, Cancel, Show the estimate) posts its nonce.
							return action.nonce
								? { label: action.label, onClick: function() { postTo( action.url, action.nonce ); } }
								: { label: action.label, url: action.url };
						} )
					}
				);

				// No rows request to wait for.
				if ( ! config.postId ) {
					resyncResultHook();
				}
			}

			// Watch for post status changes (e.g., publish) to refresh the panel.
			if ( wp.data && wp.data.subscribe ) {
				var lastStatus = '';
				var unsubscribe = wp.data.subscribe( function() {
					var post = wp.data.select( 'core/editor' ).getCurrentPost();
					if ( post && post.status && post.status !== lastStatus ) {
						var prev = lastStatus;
						lastStatus = post.status;
						// Refresh after a publish transition.
						if ( prev && post.status === 'publish' && prev !== 'publish' ) {
							setTimeout( fetchTranslations, 500 );
						}
					}
				} );

				return unsubscribe;
			}
		}, [] );

		function handleCreate( langSlug ) {
			var editor = wp.data && wp.data.select( 'core/editor' );

			if ( editor && editor.getEditedPostAttribute( 'status' ) === 'auto-draft' ) {
				wp.data.dispatch( 'core/notices' ).createNotice(
					'warning',
					__( 'Save the post before creating translations.', 'perflocale' ),
					{ type: 'snackbar', isDismissible: true }
				);
				return;
			}

			var targetLanguage = rowLanguageBySlug( lastRows, langSlug );

			/**
			 * @hook perflocale.translation.beforeCreate
			 * @kind filter
			 * @since 1.0.7.4
			 * @cardinality transition
			 * @fires + Create clicked in the Translations panel, after the unsaved-post check, before the spinner and the request.
			 * @param {{copyContent: boolean}} value { copyContent: true }: the new translation starts as a copy of the original.
			 * @returns {false|{copyContent: boolean}} false cancels: no spinner, no request, no notice. { copyContent: false } creates an empty translation. Anything else is ignored.
			 * @context {EditorContext} context
			 * @property {?Language} context.targetLanguage The language of the translation to create.
			 * @example wp.hooks.addFilter( 'perflocale.translation.beforeCreate', 'acme/empty-de', function ( options, ctx ) {
			 *     return ctx.targetLanguage && ctx.targetLanguage.slug === 'de' ? { copyContent: false } : options;
			 * } );
			 */
			var create = applyFilters( 'perflocale.translation.beforeCreate', { copyContent: true }, editorContext( lastRows, {
				targetLanguage: targetLanguage
			} ), function ( v ) {
				return v === false || ( !! v && typeof v === 'object' && typeof v.copyContent === 'boolean' );
			} );

			if ( create === false ) {
				return;
			}

			setBusySlug( langSlug );
			apiFetch( {
				path: 'perflocale/v1/translations/post/' + config.postId,
				method: 'POST',
				// Bound to the language and to copy (both flags follow copyContent).
				headers: { 'X-PerfLocale-Intent': ( lastIntent.create && lastIntent.create[ langSlug ] && lastIntent.create[ langSlug ][ create.copyContent ? '1' : '0' ] ) || '' },
				// The server machine-translates a copy when "Translate on create" is on, as the classic panel's + Create.
				data: { target_lang: langSlug, copy_content: create.copyContent, translate_on_create: create.copyContent }
			} ).then( function( response ) {
				setBusySlug( null );
				// Why machine translation did not run or was queued; a queued one has no translation yet.
				if ( response && response.mt_notice ) {
					wp.data.dispatch( 'core/notices' ).createNotice( 'warning', response.mt_notice, { type: 'snackbar', isDismissible: true } );
				}
				if ( response && response.queued ) {
					fetchTranslations();
					return;
				}
				if ( response && response.edit_url ) {
					// A window.open() here runs in the apiFetch continuation,
					// past the click's user-activation window - Safari blocks
					// the popup. A snackbar action opens the tab from a fresh
					// user click, which is never blocked.
					wp.data.dispatch( 'core/notices' ).createNotice(
						'success',
						__( 'Translation created.', 'perflocale' ),
						{
							type: 'snackbar',
							isDismissible: true,
							actions: [ {
								label: __( 'Open translation', 'perflocale' ),
								// noopener: a filtered external editor URL gets no handle on this tab.
								onClick: function() { window.open( response.edit_url, '_blank', 'noopener' ); }
							} ]
						}
					);
				}

				/**
				 * @hook perflocale.translation.created
				 * @kind action
				 * @since 1.0.7.4
				 * @cardinality transition
				 * @fires After + Create succeeded.
				 * @context {EditorContext} context
				 * @property {?Language} context.targetLanguage The new translation's language.
				 * @property {{id: number}} context.translation The new translation post.
				 * @property {?string} context.editUrl Its edit link, or null.
				 * @example wp.hooks.addAction( 'perflocale.translation.created', 'acme/log', function ( ctx ) {
				 *     console.log( 'created', ctx.translation.id );
				 * } );
				 */
				doAction( 'perflocale.translation.created', editorContext( lastRows, {
					targetLanguage: targetLanguage,
					translation:    { id: Number( response && response.post_id ) || 0 },
					editUrl:        ( response && response.edit_url ) || null
				} ) );

				fetchTranslations();
			} ).catch( function( err ) {
				setBusySlug( null );
				// Say why: a refusal (for example a translation copied from an
				// original this user may not edit) otherwise just stops the
				// spinner and leaves the row unchanged.
				wp.data.dispatch( 'core/notices' ).createNotice(
					'error',
					( err && err.message ) || __( 'Failed to create translation.', 'perflocale' ),
					{ type: 'snackbar', isDismissible: true }
				);

				/**
				 * @hook perflocale.translation.createFailed
				 * @kind action
				 * @since 1.0.7.4
				 * @cardinality transition
				 * @fires After + Create failed.
				 * @context {EditorContext} context
				 * @property {?Language} context.targetLanguage The language that was not created.
				 * @property {{code: string, message: string, status: ?number}} context.error code ('' if none), the message the notice shows, HTTP status (null without a response).
				 * @example wp.hooks.addAction( 'perflocale.translation.createFailed', 'acme/log', function ( ctx ) {
				 *     console.warn( ctx.error.code, ctx.error.status );
				 * } );
				 */
				doAction( 'perflocale.translation.createFailed', editorContext( lastRows, {
					targetLanguage: targetLanguage,
					error:          {
						code:    ( err && typeof err.code === 'string' ) ? err.code : '',
						message: ( err && err.message ) || __( 'Failed to create translation.', 'perflocale' ),
						status:  ( err && err.data && typeof err.data.status === 'number' ) ? err.data.status : null
					}
				} ) );

				// Re-sync: the translation may already exist (created in
				// another tab) or the source state changed under us.
				fetchTranslations();
			} );
		}

		// The current row and the default-language row decide which resync
		// links show; computed before renderRow() uses them.
		var currentRow = null;
		var defaultRow = null;

		languages.forEach( function( row ) {
			if ( row.is_current ) {
				currentRow = row;
			}
			if ( row.is_default ) {
				defaultRow = row;
			}
		} );

		var isSource = !! ( currentRow && currentRow.is_default );
		var editableTranslations = languages.filter( function( row ) {
			return ! row.is_current && row.has_translation && row.edit_url;
		} );

		function renderRow( lang ) {
			var isCurrent = lang.is_current;
			var hasTranslation = lang.has_translation;

			var actionEl;

			// Unassigned post: every row is a "Set as <lang>" button so the
			// user can anchor this post to a language before translating.
			if ( isUnassigned ) {
				actionEl = el( 'button', {
					className: 'perflocale-panel-create',
					disabled: busySlug === lang.slug,
					onClick: function() { handleAssignLanguage( lang.slug ); }
				},
					busySlug === lang.slug
						? el( 'span', { className: 'perflocale-panel-spinner' } )
						: ( i18n.setAs || 'Set as' ) + ' ' + ( lang.bcp47 || lang.slug.toUpperCase() )
				);

				return el( 'div', {
					key: lang.slug,
					className: 'perflocale-panel-row'
				},
					el( 'div', { className: 'perflocale-panel-row__info' },
						el( 'span', { className: 'perflocale-panel-badge' }, lang.bcp47 || lang.slug.toUpperCase() ),
						el( 'span', { className: 'perflocale-panel-name' }, lang.label || lang.native_name || lang.name )
					),
					el( 'div', { className: 'perflocale-panel-row__action' }, actionEl )
				);
			}

			if ( isCurrent ) {
				// Current post - just show "Current".
				actionEl = el( 'span', {
					className: 'perflocale-panel-status',
					style: { color: '#16a34a', background: '#dcfce7' }
				}, i18n.current || 'Current' );
			} else if ( hasTranslation ) {
				var waiting = updates[ String( lang.post_id ) ];

				actionEl = el( 'span', null,
					el( 'a', {
						className: 'perflocale-panel-edit',
						href: lang.edit_url,
						target: '_blank',
						rel: 'noopener'
					}, i18n.edit || __( 'Edit', 'perflocale' ) ),
					waiting ? el( 'a', {
						className: 'perflocale-panel-update',
						href: waiting.url
					}, i18n.updateWaiting || __( 'Update waiting', 'perflocale' ) ) : null,
					// On the source: resync this language (a translation the user can edit).
					resync && isSource && lang.edit_url ? resyncLink( lang.slug, i18n.resync || __( 'Resync', 'perflocale' ), isDirty ) : null
				);
			} else {
				actionEl = el( 'button', {
					className: 'perflocale-panel-create',
					disabled: busySlug === lang.slug,
					onClick: function() { handleCreate( lang.slug ); }
				},
					busySlug === lang.slug
						? el( 'span', { className: 'perflocale-panel-spinner' } )
						: '+ ' + ( i18n.create || __( 'Create', 'perflocale' ) )
				);
			}

			return el( 'div', {
				key: lang.slug,
				className: 'perflocale-panel-row' + ( isCurrent ? ' perflocale-panel-row--current' : '' )
			},
				el( 'div', { className: 'perflocale-panel-row__info' },
					el( 'span', { className: 'perflocale-panel-badge' }, lang.bcp47 || lang.slug.toUpperCase() ),
					el( 'span', { className: 'perflocale-panel-name' }, lang.label || lang.native_name || lang.name )
				),
				el( 'div', { className: 'perflocale-panel-row__action' }, actionEl )
			);
		}


		var content;

		if ( isLoading ) {
			content = el( 'div', { className: 'perflocale-panel-loading' },
				el( 'span', { className: 'perflocale-panel-spinner' } ),
				' ' + __( 'Loading...', 'perflocale' )
			);
		} else if ( languages.length === 0 ) {
			content = el( 'p', {
				style: { color: '#6b7280', margin: 0, fontSize: '13px' }
			}, __( 'No languages configured.', 'perflocale' ) );
		} else {
			var unassignedNote = isUnassigned
				? el( 'p', {
					className: 'perflocale-panel-note',
					style: { margin: '0 0 10px', padding: '8px 10px', background: '#fef3c7', border: '1px solid #fcd34d', borderRadius: '4px', fontSize: '13px', color: '#78350f' }
				}, i18n.unassignedNote || 'This post has no language yet. Pick the language it is written in:' )
				: null;

			// The opt-out toggles render only when the post type's meta is
			// registered for REST (postMeta is an object then) - they mirror
			// the classic metabox checkboxes, same meta keys, same semantics.
			var syncOptoutToggle = null;

			if ( postMeta && typeof postMeta === 'object' ) {
				syncOptoutToggle = el( 'div', { style: { marginTop: '10px', paddingTop: '10px', borderTop: '1px solid #e5e7eb' } },
					el( ToggleControl, {
						label: __( 'Independent across languages', 'perflocale' ),
						help: __( 'Do not sync this post’s shared fields (featured image, builder layout, configured sync fields) with its translations, in either direction.', 'perflocale' ),
						checked: postMeta._perflocale_sync_optout === 'yes',
						onChange: function ( value ) {
							editPost( { meta: { _perflocale_sync_optout: value ? 'yes' : '' } } );
						},
						__nextHasNoMarginBottom: true
					} ),
					el( ToggleControl, {
						label: __( 'Hide from hreflang & sitemap alternates', 'perflocale' ),
						help: __( 'Search engines will not be told this translation is an alternate of its siblings.', 'perflocale' ),
						checked: postMeta._perflocale_seo_exclude === 'yes',
						onChange: function ( value ) {
							editPost( { meta: { _perflocale_seo_exclude: value ? 'yes' : '' } } );
						},
						__nextHasNoMarginBottom: true
					} )
				);
			}

			// This post's own waiting update: the line and link above the rows.
			var ownUpdate = updates[ String( config.postId ) ];
			var updateNote = ownUpdate
				? el( 'p', { className: 'perflocale-panel-update-note' },
					( i18n.updateNote || __( 'An update from the source is waiting for review.', 'perflocale' ) ) + ' ',
					el( 'a', { href: ownUpdate.url }, i18n.reviewUpdate || __( 'Review update', 'perflocale' ) )
				)
				: null;

			// "Resync from source" on a translation; "Resync all translations"
			// on a source with translations the user can edit.
			var resyncBar = null;

			if ( resync && ! isUnassigned ) {
				if ( isSource && editableTranslations.length ) {
					resyncBar = resyncLink( 'all', i18n.resyncAll || __( 'Resync all translations', 'perflocale' ), isDirty, 'components-button is-secondary', function() {
						pressResync( 'all' );
					} );
				} else if ( currentRow && ! currentRow.is_default && defaultRow && defaultRow.has_translation ) {
					resyncBar = resyncLink( currentRow.slug, i18n.resyncSource || __( 'Resync from source', 'perflocale' ), isDirty, 'components-button is-secondary', function() {
						pressResync( currentRow.slug );
					} );
				}

				if ( resyncBar ) {
					resyncBar = el( 'p', { className: 'perflocale-panel-resync-bar' }, resyncBar );
				}

				if ( resyncBar ) {
					resyncBar = el( 'div', null, resyncBar, estimateBox() );
				}

				if ( resyncBar && isDirty ) {
					resyncBar = el( 'div', null,
						resyncBar,
						el( 'p', { className: 'perflocale-panel-resync-hint' }, i18n.saveFirst || __( 'Save first: Resync uses the saved version.', 'perflocale' ) )
					);
				}
			}

			content = el( 'div', null,
				unassignedNote,
				updateNote,
				resyncBar,
				el( 'div', { className: 'perflocale-panel-rows' },
					languages.map( renderRow )
				),
				syncOptoutToggle
			);
		}

		return el( PluginDocumentSettingPanel, {
			name: 'perflocale-translations',
			title: i18n.panelTitle || 'Translations',
			className: 'perflocale-document-panel'
		}, content );
	}

	registerPlugin( 'perflocale', {
		render: PerfLocalePanel,
		icon: 'translation'
	} );

	// Middleware: inject the current post ID into term + search REST API
	// requests so the server can filter results by the post's language.
	// `search` is what powers the Gutenberg link picker and ToC block - both
	// must list only same-language pages, otherwise authors of a /de/ post
	// get suggestions that link to the default-language URLs.
	//
	// The collection segment stays open-ended so custom taxonomies (whose
	// rest_base can't be enumerated on the client) are still covered. The core
	// boot collections below are never language-scoped server-side, and core
	// preloads them by exact path on editor open; tagging their path would
	// miss that preload and force an avoidable REST round-trip each time.
	// OPTIONS permission probes are likewise never filtered.
	var NEVER_LANGUAGE_FILTERED = {
		types: 1, taxonomies: 1, statuses: 1, themes: 1, settings: 1,
		users: 1, media: 1, blocks: 1, 'block-types': 1, 'block-patterns': 1,
		'block-renderer': 1, templates: 1, 'template-parts': 1,
		'global-styles': 1, menus: 1, 'menu-items': 1, 'menu-locations': 1,
		sidebars: 1, widgets: 1, 'widget-types': 1
	};

	apiFetch.use( function( options, next ) {
		var method = ( options.method || 'GET' ).toUpperCase();
		var match  = ( method === 'GET' && options.path )
			? options.path.match( /\/wp\/v2\/([a-z_-]+)(?:\?|$)/ )
			: null;

		if ( match && ! NEVER_LANGUAGE_FILTERED[ match[ 1 ] ] ) {
			var postId = config.postId;

			if ( ! postId && wp.data ) {
				var editor = wp.data.select( 'core/editor' );
				if ( editor ) {
					postId = editor.getCurrentPostId();
				}
			}

			if ( postId ) {
				var separator = options.path.indexOf( '?' ) !== -1 ? '&' : '?';
				options.path += separator + 'perflocale_post=' + postId;
			}
		}

		return next( options );
	} );

	// After a save, say when its Sync Fields did not reach some translations
	// because the user may not edit them. The save's REST response carries
	// the count as perflocale_sync_skipped (0 when none), which the editor
	// keeps on the current post record.
	var wasSaving = false;

	wp.data.subscribe( function() {
		var editor = wp.data.select( 'core/editor' );

		if ( ! editor || ! editor.isSavingPost ) {
			return;
		}

		var saving   = editor.isSavingPost() && ! editor.isAutosavingPost();
		var finished = wasSaving && ! saving;

		// Recorded before any dispatch: a dispatch runs every subscriber
		// again at once, this one included.
		wasSaving = saving;

		if ( finished && editor.didPostSaveRequestSucceed() ) {
			var skipped = parseInt( editor.getCurrentPost().perflocale_sync_skipped, 10 ) || 0;
			var notices = wp.data.dispatch( 'core/notices' );

			if ( skipped > 0 ) {
				notices.createNotice(
					'warning',
					wp.i18n.sprintf(
						/* translators: %d: number of translations. */
						wp.i18n._n( 'Sync Fields were not copied to %d translation that you cannot edit.', 'Sync Fields were not copied to %d translations that you cannot edit.', skipped, 'perflocale' ),
						skipped
					),
					{ id: 'perflocale-sync-skipped', isDismissible: true }
				);
			} else if ( wp.data.select( 'core/notices' ).getNotices().some( function( notice ) {
				return notice.id === 'perflocale-sync-skipped';
			} ) ) {
				notices.removeNotice( 'perflocale-sync-skipped' );
			}

			// What the save did not copy: one ready sentence per reason.
			var kept = editor.getCurrentPost().perflocale_sync_kept || [];

			kept.forEach( function( text, i ) {
				notices.createNotice( 'warning', text, { id: 'perflocale-sync-kept-' + i, isDismissible: true } );
			} );

			// Those of an earlier save that said more.
			wp.data.select( 'core/notices' ).getNotices().forEach( function( notice ) {
				if ( 0 === String( notice.id ).indexOf( 'perflocale-sync-kept-' ) && parseInt( notice.id.slice( 21 ), 10 ) >= kept.length ) {
					notices.removeNotice( notice.id );
				}
			} );
		}
	} );
} )();
