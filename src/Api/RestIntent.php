<?php
/**
 * REST write guard: write transport (no GET/HEAD override) and the bound intent nonce of cookie-authenticated writes.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded by a literal require (outside the classmap): RestBoot for a PerfLocale write, a write ability run in a REST
 * request, admin pages that mint nonces.
 *
 * @internal
 */
final class RestIntent {

	/**
	 * Request header with the intent nonce; not in core's CORS allowed headers, so another origin cannot send it.
	 */
	public const HEADER = 'X-PerfLocale-Intent';

	/**
	 * Write callbacks: [ op, target params... ]; false = a POST that writes nothing. A write callback missing here is refused.
	 */
	private const OPS = [
		JobsController::class . '::delete_job'             => [ 'jobs_delete', 'id' ],
		JobsController::class . '::cancel_job'             => [ 'jobs_cancel', 'id' ],
		JobsController::class . '::retry_job'              => [ 'jobs_retry', 'id' ],
		LanguagesController::class . '::create_item'       => [ 'languages_create' ],
		LanguagesController::class . '::update_item'       => [ 'languages_update', 'slug' ],
		LanguagesController::class . '::delete_item'       => [ 'languages_delete', 'slug' ],
		LanguagesController::class . '::reorder_items'     => [ 'languages_reorder' ],
		TranslationsController::class . '::create_translation' => [ 'translations_create', 'type', 'id' ],
		TranslationsController::class . '::assign_language' => [ 'translations_assign', 'type', 'id' ],
		TranslationsController::class . '::update_translation' => [ 'translations_update', 'type', 'id', 'lang' ],
		TranslationsController::class . '::delete_translation' => [ 'translations_delete', 'type', 'id', 'lang' ],
		TranslationsController::class . '::bulk_translate' => [ 'translations_bulk' ],
		WebhookController::class . '::register_webhook'    => [ 'webhooks_register' ],
		WebhookController::class . '::delete_webhook'      => [ 'webhooks_delete', 'id' ],
		StringsController::class . '::scan_strings'        => [ 'strings_scan' ],
		StringsController::class . '::machine_translate_strings' => [ 'strings_mt' ],
		StringsController::class . '::placeholder_check'   => false,
		XliffController::class . '::import'                => [ 'xliff_import' ],
		XliffController::class . '::export'                => false,
		MachineTranslateController::class . '::translate'  => [ 'mt_post', 'post_id' ],
		MachineTranslateController::class . '::translate_object' => [ 'mt_object', 'object_type', 'object_id' ],
		MachineTranslateController::class . '::estimate'   => false,
		BlockTranslateController::class . '::translate'    => [ 'block_translate', 'post_id' ],
		BlockTranslateController::class . '::translate_from_source' => [ 'block_from_source', 'target_post_id' ],
	];

	/**
	 * Inputs that select what an operation does or pays for, bound after its target: param => how the handler reads it
	 * (key: sanitize_key; cast: (bool); true: === true; one: '1' or true; tobool: Helper::to_bool; rest: flag(), core's
	 * rest_sanitize_boolean(), as WordPress 7.2 turns an ability's raw input into a bool; list: ids, one nonce each;
	 * types: post types of a site-wide run, one nonce per type and id). Any other input is payload or a selection core
	 * does not bind either (RestIntentWorkTest lists each).
	 */
	private const WORK = [
		'languages_create'           => [ 'is_default' => 'tobool' ],
		'translations_create'        => [
			'target_lang'         => 'key',
			'copy_content'        => 'cast',
			'translate_on_create' => 'true',
		],
		'translations_assign'        => [ 'slug' => 'key' ],
		'translations_bulk'          => [
			'site_wide'       => 'cast',
			'include_meta'    => 'cast',
			'post_types'      => 'types',
			'target_lang_ids' => 'list',
		],
		'strings_mt'                 => [
			'mode'            => 'key',
			'overwrite'       => 'one',
			'provider_id'     => 'key',
			'target_lang_ids' => 'list',
		],
		'mt_post'                    => [
			'provider'       => 'key',
			'target_lang'    => 'key',
			'include_edited' => 'rest',
		],
		'mt_object'                  => [
			'provider'       => 'key',
			'target_lang'    => 'key',
			'overwrite'      => 'cast',
			'include_edited' => 'rest',
		],
		'block_translate'            => [
			'provider'    => 'key',
			'target_lang' => 'key',
		],
		'block_from_source'          => [
			'provider'    => 'key',
			'target_lang' => 'key',
		],
		'ability_translate_post'     => [
			'target_language' => 'key',
			'include_edited'  => 'rest',
		],
		'ability_create_translation' => [
			'target_language' => 'key',
			'copy_content'    => 'rest',
		],
	];

	/**
	 * Abilities run through core's run route with a write method: [ op, input keys... ].
	 */
	private const ABILITIES = [
		'perflocale/translate-post'     => [ 'ability_translate_post', 'post_id' ],
		'perflocale/create-translation' => [ 'ability_create_translation', 'source_id' ],
	];

	/**
	 * User and action of the ability run verify() has let through, for its execute callback ('' none).
	 *
	 * @var string
	 */
	private static string $judged = '';

	/**
	 * The login cookie core found not valid, per scheme.
	 *
	 * @var array<string, string>
	 */
	private static array $dead = [];

	/**
	 * The nonce action of an operation on its target and work, bound to this site (core's nonce hash has no site in it).
	 *
	 * @param string     $op        Operation.
	 * @param int|string ...$target Target then work values, in the order of the operation's params.
	 * @return string
	 */
	public static function action( string $op, int|string ...$target ): string {
		return 'perflocale_rest_' . $op . ':' . get_current_blog_id() . ( [] === $target ? '' : ':' . implode( ':', $target ) );
	}

	/**
	 * The intent nonce for the header.
	 *
	 * @param string     $op        Operation.
	 * @param int|string ...$target Target values.
	 * @return string
	 */
	public static function nonce( string $op, int|string ...$target ): string {
		return wp_create_nonce( self::action( $op, ...$target ) );
	}

	/**
	 * One intent nonce per value of an operation's list input (target languages), the values before it given.
	 *
	 * @param string            $op      Operation.
	 * @param array<int|string> $values  Target and work values before the list.
	 * @param array<int|string> $offered List values offered.
	 * @return array<int|string, string> Value => nonce.
	 */
	public static function nonces_each( string $op, array $values, array $offered ): array {
		$out = [];

		foreach ( $offered as $value ) {
			$out[ $value ] = self::nonce( $op, ...array_values( $values ), ...[ $value ] );
		}

		return $out;
	}

	/**
	 * A flag as the nonce binds it and every handler reads it: core's rest_sanitize_boolean(); absent is false.
	 *
	 * @param mixed $value Raw or converted input.
	 * @return bool|null Null for a value that is no flag (core's schema refuses it too).
	 */
	public static function flag( mixed $value ): ?bool {
		$value ??= false;

		return is_bool( $value ) || is_int( $value ) || is_string( $value ) ? rest_sanitize_boolean( $value ) : null;
	}

	/**
	 * `rest_request_before_callbacks` (via RestBoot): 405 when the physical HTTP method is not a write method.
	 *
	 * @param mixed $response Response so far.
	 * @return mixed
	 */
	public static function physical_method( mixed $response ): mixed {
		// Core matched the overridden method (`_method`, X-HTTP-Method-Override); the transport is in REQUEST_METHOD.
		$physical = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared only.

		if ( is_string( $physical ) && in_array( strtoupper( $physical ), [ 'POST', 'PUT', 'PATCH', 'DELETE' ], true ) ) {
			return $response;
		}

		add_filter( 'rest_post_dispatch', [ self::class, 'allow_header' ], 11, 2 );

		return new \WP_Error( 'rest_method_not_allowed', __( 'This action must be sent as a POST request.', 'perflocale' ), [ 'status' => 405 ] );
	}

	/**
	 * `rest_post_dispatch`, once after a 405 above: `Allow` lists the methods registered for the matched route.
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   REST server.
	 * @return mixed
	 */
	public static function allow_header( mixed $response, mixed $server = null ): mixed {
		remove_filter( 'rest_post_dispatch', [ self::class, 'allow_header' ], 11 );

		if ( ! $response instanceof \WP_REST_Response || ! $server instanceof \WP_REST_Server ) {
			return $response;
		}

		$methods = [];

		$handlers = $server->get_routes()[ $response->get_matched_route() ] ?? [];

		foreach ( is_array( $handlers ) ? $handlers : [] as $handler ) {
			$methods += is_array( $handler ) && is_array( $handler['methods'] ?? null ) ? $handler['methods'] : [];
		}

		if ( [] !== $methods ) {
			$response->header( 'Allow', implode( ', ', array_map( 'strtoupper', array_keys( $methods ) ) ) );
		}

		return $response;
	}

	/**
	 * `rest_dispatch_request` (via RestBoot): after the permission callback, a cookie-authenticated write needs the
	 * intent nonce of its operation and target; null lets the write callback run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param array<mixed>     $handler Matched handler.
	 * @return \WP_Error|null
	 */
	public static function verify( \WP_REST_Request $request, array $handler ): ?\WP_Error {
		self::$judged = '';

		if ( self::other_login() ) {
			return null;
		}

		$spec = self::spec( $request, $handler );

		if ( false === $spec ) {
			return null;
		}

		$header  = $request->get_header( 'x_perflocale_intent' );
		$nonces  = is_string( $header ) ? explode( ',', $header ) : [];
		$actions = null === $spec ? null : self::actions( $request, $spec, count( $nonces ) );

		if ( null !== $actions && count( $nonces ) === count( $actions ) ) {
			$ok = true;

			foreach ( $actions as $i => $action ) {
				$ok = $ok && false !== wp_verify_nonce( trim( $nonces[ $i ] ), $action );
			}

			if ( $ok ) {
				self::$judged = 1 === count( $actions ) ? get_current_user_id() . '|' . $actions[0] : '';

				return null;
			}
		}

		return self::refusal();
	}

	/**
	 * The same check inside a write ability's execute callback: other REST routes run abilities too (the MCP Adapter's).
	 * A run verify() has just judged is not judged again; a nested request can carry its header where only it reads it.
	 *
	 * @param string $name  Ability.
	 * @param mixed  $input Its input as the callback got it.
	 * @return \WP_Error|null
	 */
	public static function verify_ability( string $name, mixed $input ): ?\WP_Error {
		$input        = is_array( $input ) ? $input : [];
		$actions      = self::build( static fn( string $param ): mixed => $input[ $param ] ?? null, self::ABILITIES[ $name ], 1 );
		$judged       = self::$judged;
		self::$judged = '';

		if ( self::other_login() || ( null !== $actions && get_current_user_id() . '|' . $actions[0] === $judged ) ) {
			return null;
		}

		$nonce = $_SERVER['HTTP_X_PERFLOCALE_INTENT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared, by wp_verify_nonce().

		return null !== $actions && is_string( $nonce ) && false !== wp_verify_nonce( trim( $nonce ), $actions[0] ) ? null : self::refusal();
	}

	/**
	 * Whether the user is certainly not logged in by the login cookie: an application password, or no valid login cookie in
	 * the request. Core's cookie status alone is no proof: a later check of any cookie overwrites it.
	 *
	 * @return bool
	 */
	private static function other_login(): bool {
		if ( true === ( $GLOBALS['wp_rest_auth_cookie'] ?? null ) || ! is_user_logged_in() ) {
			return false;
		}

		if ( null !== rest_get_authenticated_app_password() ) {
			return true;
		}

		foreach ( [ 'LOGGED_IN_COOKIE' => 'logged_in', 'SECURE_AUTH_COOKIE' => 'secure_auth', 'AUTH_COOKIE' => 'auth' ] as $name => $scheme ) {
			$cookie = defined( $name ) ? constant( $name ) : null;

			if ( ! is_string( $cookie ) || self::cookie_valid( $_COOKIE[ $cookie ] ?? '', $scheme ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Core's own check reads it.
				return false;
			}
		}

		return true;
	}

	/**
	 * Core's check of a login cookie. A failed one fires core's auth_cookie_* actions again (login limiters count them),
	 * so it is asked once; core's own status, which they overwrite, is put back.
	 *
	 * @param mixed  $cookie Cookie value.
	 * @param string $scheme Its scheme.
	 * @phpstan-param 'auth'|'logged_in'|'secure_auth' $scheme
	 * @return bool
	 */
	private static function cookie_valid( mixed $cookie, string $scheme ): bool {
		if ( ! is_string( $cookie ) || '' === $cookie || ( self::$dead[ $scheme ] ?? '' ) === $cookie ) {
			return false;
		}

		$status = $GLOBALS['wp_rest_auth_cookie'] ?? null;
		$valid  = false !== wp_validate_auth_cookie( $cookie, $scheme );

		$GLOBALS['wp_rest_auth_cookie'] = $status; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's value, put back.

		if ( ! $valid ) {
			self::$dead[ $scheme ] = $cookie;
		}

		return $valid;
	}

	/**
	 * @return \WP_Error
	 */
	private static function refusal(): \WP_Error {
		return new \WP_Error( 'rest_intent_invalid', __( 'This page is out of date or the request did not come from it. Reload the page and try again.', 'perflocale' ), [ 'status' => 403 ] );
	}

	/**
	 * The handler's operation: [ op, params... ], false for a POST that writes nothing, null when unknown.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param array<mixed>     $handler Handler.
	 * @return array<int, string>|false|null
	 */
	private static function spec( \WP_REST_Request $request, array $handler ): array|false|null {
		$callback = $handler['callback'] ?? null;
		$owner    = is_array( $callback ) ? ( $callback[0] ?? null ) : null;

		if ( $owner instanceof RestController && is_string( $callback[1] ?? null ) ) {
			return self::OPS[ get_class( $owner ) . '::' . $callback[1] ] ?? null;
		}

		$name = $request->get_param( 'name' );

		return is_string( $name ) ? ( self::ABILITIES[ $name ] ?? null ) : null;
	}

	/**
	 * The nonce actions a request needs: target then work values as the handler reads them (path params from the path),
	 * one action per list value; null when a value is not a plain value, the list is empty or the action count differs
	 * from the nonce count (checked before any is built: a type x language product can be huge).
	 *
	 * @param \WP_REST_Request   $request Request.
	 * @param array<int, string> $spec    Operation and params.
	 * @param int                $nonces  Nonces in the header.
	 * @return list<string>|null
	 */
	private static function actions( \WP_REST_Request $request, array $spec, int $nonces ): ?array {
		$url   = $request->get_url_params();
		$input = null;

		if ( str_starts_with( $spec[0], 'ability_' ) ) {
			// As core's run controller reads its input (get_input_from_request()).
			$input = in_array( $request->get_method(), [ 'GET', 'DELETE' ], true ) ? ( $request->get_query_params()['input'] ?? null ) : ( $request->get_json_params()['input'] ?? null );
			$input = is_array( $input ) ? $input : [];
		}

		return self::build( static fn( string $param ): mixed => null !== $input ? ( $input[ $param ] ?? null ) : ( array_key_exists( $param, $url ) ? $url[ $param ] : $request->get_param( $param ) ), $spec, $nonces );
	}

	/**
	 * As actions(), from any reader of the values.
	 *
	 * @param \Closure(string): mixed $read   Value of a param.
	 * @param array<int, string>      $spec   Operation and params.
	 * @param int                     $nonces Nonces in the header.
	 * @return list<string>|null
	 */
	private static function build( \Closure $read, array $spec, int $nonces ): ?array {
		$out = [];

		foreach ( array_slice( $spec, 1 ) as $param ) {
			$value = $read( $param );

			if ( null !== $value && ! is_int( $value ) && ! is_string( $value ) ) {
				return null;
			}

			$out[] = (string) $value;
		}

		$list  = null;
		$types = [ null ];

		foreach ( self::WORK[ $spec[0] ] ?? [] as $param => $kind ) {
			$value = $read( $param );

			if ( 'list' === $kind ) {
				$list = self::id_list( $value );

				if ( null === $list || [] === $list ) {
					return null;
				}
			} elseif ( 'types' === $kind ) {
				// The handler reads post types only for a site-wide run ((bool) site_wide, as bound above).
				if ( (bool) $read( 'site_wide' ) ) {
					$types = self::type_list( $value );

					if ( null === $types || [] === $types ) {
						return null;
					}
				}
			} elseif ( null !== $value && ! is_scalar( $value ) ) {
				return null;
			} elseif ( 'rest' === $kind ) {
				$flag = self::flag( $value );

				if ( null === $flag ) {
					return null;
				}

				$out[] = $flag ? '1' : '0';
			} else {
				$out[] = match ( $kind ) {
					'key'    => sanitize_key( (string) $value ),
					'cast'   => (bool) $value ? '1' : '0',
					'true'   => true === $value ? '1' : '0',
					'one'    => '1' === $value || true === $value ? '1' : '0',
					default  => \PerfLocale\Helper::to_bool( $value ) ? '1' : '0',
				};
			}
		}

		if ( null === $list ) {
			return [ self::action( $spec[0], ...$out ) ];
		}

		if ( count( $types ) * count( $list ) !== $nonces ) {
			return null;
		}

		$actions = [];

		foreach ( $types as $type ) {
			foreach ( $list as $id ) {
				$actions[] = self::action( $spec[0], ...$out, ...( null === $type ? [ $id ] : [ $type, $id ] ) );
			}
		}

		return $actions;
	}

	/**
	 * Post types as the site-wide handler reads them (none: post and page; sanitize_key), unique and sorted; null when
	 * an element is not a plain value.
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>|null
	 */
	private static function type_list( mixed $value ): ?array {
		$types = [];

		foreach ( (array) ( $value ? $value : [ 'post', 'page' ] ) as $element ) {
			if ( ! is_scalar( $element ) ) {
				return null;
			}

			$type = sanitize_key( (string) $element );

			if ( '' !== $type ) {
				$types[ $type ] = $type;
			}
		}

		ksort( $types, SORT_STRING );

		return array_values( $types );
	}

	/**
	 * A list input as the handlers read it ((array), intval): every non-zero id, unique and sorted; null when an element
	 * is not a plain value. Negatives are kept so they need a nonce too.
	 *
	 * @param mixed $value Raw value.
	 * @return list<int>|null
	 */
	private static function id_list( mixed $value ): ?array {
		$ids = [];

		foreach ( null === $value ? [] : (array) $value as $element ) {
			if ( ! is_scalar( $element ) ) {
				return null;
			}

			$id = intval( $element );

			if ( 0 !== $id ) {
				$ids[ $id ] = $id;
			}
		}

		ksort( $ids );

		return array_values( $ids );
	}
}
