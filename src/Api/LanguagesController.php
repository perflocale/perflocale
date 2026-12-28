<?php
/**
 * Languages REST API controller.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Api;

use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for languages: list, get, create, update, delete, reorder.
 */
final class LanguagesController extends RestController {

	/**
	 * @var string
	 */
	protected $rest_base = 'languages';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => [ $this, 'public_read_permission_check' ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_item' ],
					'permission_callback' => [ $this, 'languages_permissions_check' ],
					'args'                => [
						// LanguageSlugInput, as the Languages screen (loaded only when a create request runs these).
						'slug'           => [
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => static fn( $value ): string => \PerfLocale\Database\Repository\LanguageSlugInput::normalize( is_string( $value ) ? $value : '' )['slug'],
							'validate_callback' => static fn( $value ): bool => is_string( $value ) && '' === \PerfLocale\Database\Repository\LanguageSlugInput::normalize( $value )['error'],
						],
						'locale'         => [
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
							// The form's rule on the value create_item() stores.
							'validate_callback' => static fn( $value ): bool => is_string( $value ) && \PerfLocale\Database\Repository\LanguageWrites::locale_ok( sanitize_text_field( $value ) ),
						],
						// maxLength as LanguageWrites::FIELD_MAX (a literal: that class loads on writes only).
						'name'           => [
							'required'          => true,
							'type'              => 'string',
							'maxLength'         => 100,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => static function ( $value, \WP_REST_Request $request, string $param ): bool|\WP_Error {
								return is_string( $value ) && strlen( trim( $value ) ) > 0 ? rest_validate_request_arg( $value, $request, $param ) : false;
							},
						],
						'native_name'    => [
							'required'          => false,
							'type'              => 'string',
							'maxLength'         => 100,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
						],
						'flag'           => [
							'required'          => false,
							'type'              => 'string',
							'maxLength'         => 10,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
						],
						'is_default'     => [
							'required' => false,
							'type'     => 'boolean',
							'default'  => false,
						],
						'is_active'      => [
							'required' => false,
							'type'     => 'boolean',
							'default'  => true,
						],
						'text_direction' => [
							'required' => false,
							'type'     => 'string',
							'enum'     => [ 'ltr', 'rtl' ],
							'default'  => 'ltr',
						],
					],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<slug>[a-z]{2,3}(?:-[a-z]{2,3})?)',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_item' ],
					'permission_callback' => [ $this, 'public_read_permission_check' ],
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => [ $this, 'update_item' ],
					'permission_callback' => [ $this, 'languages_permissions_check' ],
					// update_item() sanitizes each field; core checks the declared types, sort_order has none (its accepted shape stays).
					'args'                => [
						'name'           => [
							'type'              => 'string',
							'maxLength'         => 100,
							'validate_callback' => 'rest_validate_request_arg',
							'description'       => __( 'Display name.', 'perflocale' ),
						],
						'native_name'    => [
							'type'              => 'string',
							'maxLength'         => 100,
							'validate_callback' => 'rest_validate_request_arg',
							'description'       => __( 'Native display name.', 'perflocale' ),
						],
						'flag'           => [
							'type'              => 'string',
							'maxLength'         => 10,
							'validate_callback' => 'rest_validate_request_arg',
							'description'       => __( 'Flag code.', 'perflocale' ),
						],
						'is_active'      => [
							'type'        => 'boolean',
							'description' => __( 'Whether the language is active.', 'perflocale' ),
						],
						'sort_order'     => [
							'description' => __( 'Display sort order.', 'perflocale' ),
						],
						'text_direction' => [
							'type'        => 'string',
							'description' => __( 'Text direction (ltr or rtl).', 'perflocale' ),
						],
					],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete_item' ],
					'permission_callback' => [ $this, 'languages_permissions_check' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/reorder',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'reorder_items' ],
				'permission_callback' => [ $this, 'languages_permissions_check' ],
				'args'                => [
					'order'  => [
						'required'          => true,
						'type'              => 'array',
						'items'             => [ 'type' => 'integer' ],
						'validate_callback' => static function ( $value ): bool {
							if ( ! is_array( $value ) || empty( $value ) ) {
								return false;
							}
							foreach ( $value as $id ) {
								if ( ! is_numeric( $id ) || (int) $id < 1 ) {
									return false;
								}
							}
							return true;
						},
					],
					'offset' => [
						'required' => false,
						'type'     => 'integer',
						'default'  => 0,
						'minimum'  => 0,
					],
				],
			]
		);
	}

	/**
	 * Permission check for the public read routes: every field is already shown to visitors (switcher, hreflang).
	 *
	 * @hook perflocale/api/languages_public
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function public_read_permission_check( \WP_REST_Request $request ): bool|\WP_Error {
		/**
		 * Whether the `/perflocale/v1/languages` read routes and the `perflocale/list-languages` ability are public.
		 *
		 * False requires the `read` capability; the ability stays listed and answers only logged-in users.
		 *
		 * @param bool $public Default true.
		 * @param \WP_REST_Request $request Current request.
		 */
		$public = (bool) apply_filters( 'perflocale/api/languages_public', true, $request );

		if ( $public ) {
			return true;
		}

		if ( ! current_user_can( 'read' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to access this endpoint.', 'perflocale' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return true;
	}

	/**
	 * Get all languages.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ): \WP_REST_Response {
		$repo      = $this->get_repo();
		$languages = $repo->get_active();

		return $this->success( $languages );
	}

	/**
	 * Get a single language by slug.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ): \WP_REST_Response|\WP_Error {
		// The URL segment only: get_param() prefers a body or query `slug`, which could name another language.
		$slug     = sanitize_key( $request->get_url_params()['slug'] ?? '' );
		$repo     = $this->get_repo();
		$language = $repo->get_slug_map()[ $slug ] ?? null;
		$language = is_object( $language ) ? $language : null;

		// An inactive language is shown only to language managers, as the list route returns active ones only. Only they
		// reach find_by_slug(), which caches a miss for a day: a visitor's made-up slug stores nothing.
		if ( null === $language && current_user_can( 'perflocale_manage_languages' ) ) {
			$language = $repo->find_by_slug( $slug );
		}

		if ( ! $language ) {
			return $this->error( 'not_found', __( 'Language not found.', 'perflocale' ), 404 );
		}

		return $this->success( $language );
	}

	/**
	 * Create a new language.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ): \WP_REST_Response|\WP_Error {
		$repo = $this->get_repo();

		$locale = sanitize_text_field( $request->get_param( 'locale' ) ?? '' );

		$wants_default = Helper::to_bool( $request->get_param( 'is_default' ) );
		$is_active     = absint( $request->get_param( 'is_active' ) ?? 1 );

		// Refused before the insert: set_default() rejects an inactive language, which would leave a half-applied create.
		if ( $wants_default && $is_active === 0 ) {
			return $this->error(
				'invalid_default_inactive',
				__( 'is_default requires is_active - an inactive language cannot be the default.', 'perflocale' ),
				400
			);
		}

		$labels = [
			'name'        => sanitize_text_field( $request->get_param( 'name' ) ?? '' ),
			'native_name' => sanitize_text_field( $request->get_param( 'native_name' ) ?? '' ),
			// Not sanitize_key(): it strips emoji flags. The arg and the repository already sanitize.
			'flag'        => (string) ( $request->get_param( 'flag' ) ?? '' ),
		];
		$long   = \PerfLocale\Database\Repository\LanguageWrites::too_long( $labels );

		if ( '' !== $long ) {
			return $this->error( 'rest_invalid_param', \PerfLocale\Database\Repository\LanguageWrites::too_long_notice( $long ) );
		}

		// The slug through LanguageSlugInput (the args did too: a direct call gets the same rules); clashes are a 409.
		$typed = $request->get_param( 'slug' );
		$norm  = \PerfLocale\Database\Repository\LanguageSlugInput::normalize( is_string( $typed ) ? $typed : '' );

		if ( '' !== $norm['error'] ) {
			return $this->error( 'rest_invalid_param', \PerfLocale\Database\Repository\LanguageSlugInput::refusal( $locale ) );
		}

		$slug           = $norm['slug'];
		[ $code, $why ] = \PerfLocale\Database\Repository\LanguageSlugInput::clash( $slug, 0, $repo );

		// A failed page, post or term read is a retry (503), never a pass.
		if ( 'lookup' === $code ) {
			return $this->error( 'slug_unchecked', $why, 503 );
		}

		if ( '' !== $why ) {
			return $this->error( 'duplicate' === $code ? 'slug_exists' : 'slug_reserved', $why, 409 );
		}

		// The other unique key: a duplicate is a 409, not a failed INSERT's 500.
		if ( $repo->find_by_locale( $locale ) ) {
			return $this->error(
				'locale_exists',
				sprintf(
					/* translators: %s: locale that already exists */
					__( 'A language with the locale %s already exists. Each language must have a unique WordPress locale.', 'perflocale' ),
					$locale
				),
				409
			);
		}

		// An active language takes the root paths of its code and URL prefix: refused while a published root post holds one.
		if ( $is_active ) {
			require_once dirname( __DIR__ ) . '/Translation/LanguageCodeSlugs.php';
			$settings = \PerfLocale\Plugin::get_instance()->settings();
			$clash    = \PerfLocale\Translation\LanguageCodeSlugs::clash( \PerfLocale\Translation\LanguageCodeSlugs::paths( $slug, $locale, $settings ), $settings )[1];

			if ( '' !== $clash ) {
				return $this->error( 'slug_used_by_content', $clash, 409 );
			}
		}

		$id = $repo->insert(
			$labels + [
				'slug'           => $slug,
				'locale'         => $locale,
				'is_active'      => $is_active,
				// Explicit ltr/rtl wins; otherwise the locale decides, so an RTL language is not created left-to-right.
				'text_direction' => in_array( $request->get_param( 'text_direction' ), [ 'ltr', 'rtl' ], true )
					? $request->get_param( 'text_direction' )
					: \PerfLocale\Helper::default_text_direction( $locale ),
			]
		);

		if ( $id === false && 'add_unknown' === \PerfLocale\Database\Repository\LanguageWrites::refused() ) {
			return $this->error( 'create_unconfirmed', \PerfLocale\Database\Repository\LanguageWrites::refusal( 'add_unknown', $slug ), 500 );
		}

		if ( $id === false ) {
			return $this->error( 'create_failed', __( 'Failed to create language.', 'perflocale' ), 500 );
		}

		// set_default() swaps the default in one transaction. A false here is a race or DB error: the language exists,
		// the default did not move, and the caller must know.
		if ( $wants_default && ! $repo->set_default( (int) $id ) ) {
			return $this->error(
				'default_not_set',
				__( 'The language was created but could not be made the default. Set it as default in a separate request.', 'perflocale' ),
				500
			);
		}

		$language = $repo->find( $id );

		return $this->success( $language, 201 );
	}

	/**
	 * Update a language.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ): \WP_REST_Response|\WP_Error {
		// The URL segment only: get_param() prefers a body or query `slug`, which could name another language.
		$slug     = sanitize_key( $request->get_url_params()['slug'] ?? '' );
		$repo     = $this->get_repo();
		$language = $repo->find_by_slug( $slug );

		if ( ! $language ) {
			return $this->error( 'not_found', __( 'Language not found.', 'perflocale' ), 404 );
		}

		// Each value is sanitized here too: the route declares types, no sanitize_callback.
		$candidates = [
			'name'           => $request->get_param( 'name' ),
			'native_name'    => $request->get_param( 'native_name' ),
			'flag'           => $request->get_param( 'flag' ),
			'is_active'      => $request->get_param( 'is_active' ),
			'sort_order'     => $request->get_param( 'sort_order' ),
			'text_direction' => $request->get_param( 'text_direction' ),
		];

		$data = [];

		foreach ( $candidates as $key => $value ) {
			if ( $value === null ) {
				continue;
			}

			switch ( $key ) {
				case 'name':
				case 'native_name':
					$data[ $key ] = sanitize_text_field( (string) $value );
					break;
				case 'flag':
					// Not sanitize_key(): it strips emoji flags.
					$data[ $key ] = sanitize_text_field( (string) $value );
					break;
				case 'is_active':
					// Core's schema took a boolean only.
					if ( is_scalar( $value ) ) {
						$data[ $key ] = (int) rest_sanitize_boolean( is_string( $value ) ? $value : (bool) $value );
					}
					break;
				case 'sort_order':
					$data[ $key ] = (int) $value;
					break;
				case 'text_direction':
					if ( ! in_array( $value, [ 'ltr', 'rtl' ], true ) ) {
						return $this->error(
							'invalid_text_direction',
							__( 'text_direction must be "ltr" or "rtl".', 'perflocale' ),
							400
						);
					}
					$data[ $key ] = $value;
					break;
			}
		}

		if ( ! empty( $data['is_active'] ) && empty( $language->is_active ) ) {
			require_once dirname( __DIR__ ) . '/Translation/LanguageCodeSlugs.php';
			$settings = \PerfLocale\Plugin::get_instance()->settings();
			$paths    = is_string( $language->slug ?? null ) && is_string( $language->locale ?? null ) ? \PerfLocale\Translation\LanguageCodeSlugs::paths( $language->slug, $language->locale, $settings ) : [];
			$clash    = \PerfLocale\Translation\LanguageCodeSlugs::clash( $paths, $settings )[1];

			if ( '' !== $clash ) {
				return $this->error( 'slug_used_by_content', $clash, 409 );
			}
		}

		if ( isset( $data['is_active'] ) && 0 === $data['is_active'] && ! empty( $language->is_default ) ) {
			return $this->error( 'cannot_deactivate_default', __( 'Cannot deactivate the default language.', 'perflocale' ) );
		}

		$long = \PerfLocale\Database\Repository\LanguageWrites::too_long( $data );

		if ( '' !== $long ) {
			return $this->error( 'rest_invalid_param', \PerfLocale\Database\Repository\LanguageWrites::too_long_notice( $long ) );
		}

		$written = $repo->update( (int) $language->id, $data );

		// Made the default between the read above and the write.
		if ( ! $written && 'default_inactive' === \PerfLocale\Database\Repository\LanguageWrites::refused() ) {
			return $this->error( 'cannot_deactivate_default', \PerfLocale\Database\Repository\LanguageWrites::refusal( 'default_inactive' ), 409 );
		}

		// update() is false on a failed write and on a PATCH with no recognised field (no SET clause): that no-op keeps its 200.
		if ( $data !== [] && ! $written ) {
			return $this->error(
				'update_failed',
				__( 'The language could not be updated; nothing was changed.', 'perflocale' ),
				500
			);
		}

		$updated = $repo->find( (int) $language->id );

		return $this->success( $updated );
	}

	/**
	 * Delete a language.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ): \WP_REST_Response|\WP_Error {
		// The URL segment only: get_param() prefers a body or query `slug`, which could name another language.
		$slug     = sanitize_key( $request->get_url_params()['slug'] ?? '' );
		$repo     = $this->get_repo();
		$language = $repo->find_by_slug( $slug );

		if ( ! $language ) {
			return $this->error( 'not_found', __( 'Language not found.', 'perflocale' ), 404 );
		}

		if ( (int) $language->is_default === 1 ) {
			return $this->error( 'cannot_delete_default', __( 'Cannot delete the default language.', 'perflocale' ) );
		}

		// A language that still has posts is refused with 409 and the counts (see LanguageRepository::delete_blockers()).
		// A failed count is a failed delete with no change.
		$blockers = $repo->delete_blockers( (int) $language->id );

		if ( null === $blockers ) {
			return $this->error(
				'delete_failed',
				__( 'The language could not be deleted; nothing was changed.', 'perflocale' ),
				500
			);
		}

		if ( $blockers['posts'] !== [] ) {
			return new \WP_Error(
				'language_has_content',
				__( 'The language still has content. Move its posts to the Trash first, or deactivate the language instead (is_active false): an inactive language keeps its translations linked.', 'perflocale' ),
				[
					'status'      => 409,
					'posts'       => $blockers['posts'],
					'attachments' => $blockers['attachments'],
					'terms'       => $blockers['terms'],
					'templates'   => $blockers['templates'],
				]
			);
		}

		// False means the cascade rolled back (the language and its links are all still there), or it was not confirmed.
		if ( ! $repo->delete( (int) $language->id ) ) {
			if ( 'delete_data' === \PerfLocale\Database\Repository\LanguageWrites::refused() ) {
				return $this->error( 'delete_refused', \PerfLocale\Database\Repository\LanguageWrites::refusal( 'delete_data' ), 409 );
			}

			// Not confirmed: it may have been deleted.
			if ( 'delete_unknown' === \PerfLocale\Database\Repository\LanguageWrites::refused() ) {
				return $this->error( 'delete_unconfirmed', \PerfLocale\Database\Repository\LanguageWrites::refusal( 'delete_unknown' ), 500 );
			}

			return $this->error(
				'delete_failed',
				__( 'The language could not be deleted; nothing was changed.', 'perflocale' ),
				500
			);
		}

		return $this->success( [ 'deleted' => true ] );
	}

	/**
	 * Set sort_order from a positional ID array (the drag-and-drop order on the Languages screen).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reorder_items( $request ): \WP_REST_Response|\WP_Error {
		$order  = (array) $request->get_param( 'order' );
		$offset = (int) $request->get_param( 'offset' );
		$repo   = $this->get_repo();
		$count  = $repo->reorder( array_map( 'intval', $order ), $offset );

		if ( $count === 0 ) {
			return $this->error( 'reorder_failed', __( 'Reorder failed. The submitted IDs may not all exist.', 'perflocale' ) );
		}

		return $this->success( [ 'reordered' => $count ] );
	}

	/**
	 * Get the language repository.
	 *
	 * @return LanguageRepository
	 */
	private function get_repo(): LanguageRepository {
		$plugin = \PerfLocale\Plugin::get_instance();
		$cache  = $plugin->get( 'cache' );

		return \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
	}
}
