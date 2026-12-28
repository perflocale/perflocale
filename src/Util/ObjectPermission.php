<?php
/**
 * Object-level permissions with the host's say, loaded on the first check.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core's capability for one post, then the perflocale/object/user_can filter. See docs-ai/11-code-rationale.md.
 */
final class ObjectPermission {

	/**
	 * Resolve one object-level permission. Trash goes through here (it is a deletion), publish does not.
	 *
	 * @param string   $action     Semantic action: 'edit', 'delete', 'read' or 'create'.
	 * @param string   $capability Core capability checked by default.
	 * @param int      $post_id    Post ID.
	 * @param int|null $user_id    Named saver, or null for the current user.
	 * @return bool
	 */
	public static function check( string $action, string $capability, int $post_id, ?int $user_id = null ): bool {
		if ( null !== $user_id ) {
			if ( $user_id <= 0 ) {
				return false;
			}

			$current = get_current_user_id();

			if ( $current !== $user_id ) {
				try {
					wp_set_current_user( $user_id );

					return get_current_user_id() === $user_id && self::check( $action, $capability, $post_id );
				} finally {
					wp_set_current_user( $current );
				}
			}
		}

		$can = current_user_can( $capability, $post_id );

		return self::host_answer( $can, $action, $post_id );
	}

	/**
	 * The least trusted pre-save saver() answer this request, "blog:post:user" => user or -user (0 is never kept).
	 * Append-only for the process: a seen save whose answer went missing would read as the site's own write.
	 *
	 * @var array<string, int>
	 */
	private static array $before_save = [];

	/**
	 * The user whose rights gate a write made now: the current user, under cron only that of a background job; 0 is the
	 * site's own write.
	 *
	 * @return int
	 */
	private static function actor(): int {
		return wp_doing_cron() && ! self::in_user_job() ? 0 : get_current_user_id();
	}

	/**
	 * Whether a background job runs for a user in this process, on any runner.
	 *
	 * @return bool
	 */
	private static function in_user_job(): bool {
		return class_exists( \PerfLocale\Background\WorkerRunner::class, false ) && \PerfLocale\Background\WorkerRunner::job_user() > 0;
	}

	/**
	 * Whose rights gate the translations a save of the post by the current user writes: the user when core or the host
	 * lets them edit it; the negated user (no translation) when core does and the host refuses, the post cannot be read, or
	 * a job's user may not edit it; 0 for the site's own write.
	 *
	 * A host refusal must not make a person's save the site's own (other cron work, WP-CLI, a checkout), which no copy check gates.
	 * Any answer taken before a save of the post this request counts too: the least trusted (refused, user, 0); writes
	 * after the save (XML-RPC thumbnail, WooCommerce meta and terms) keep it.
	 *
	 * @since 1.0.8.3
	 *
	 * @param int $post_id Saved post.
	 * @return int
	 */
	public static function saver( int $post_id ): int {
		$user = self::actor();

		if ( $user <= 0 ) {
			return 0;
		}

		$now    = self::saver_answer( $user, $post_id );
		$before = self::$before_save[ get_current_blog_id() . ':' . $post_id . ':' . $user ] ?? 0;

		if ( $now < 0 || $before < 0 ) {
			return -$user;
		}

		if ( $now > 0 || $before > 0 ) {
			return $user;
		}

		// A job's user who may not edit the post is no checkout: refused.
		return self::in_user_job() ? -$user : 0;
	}

	/**
	 * `pre_post_update`: take saver()'s answer before the row changes; the save itself can drop edit_post (status, parent).
	 *
	 * Kept for the rest of the request, as core checks the actor once at entry and writes after the save too.
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $post_id Post about to be updated.
	 * @return void
	 */
	public static function note_saver_before( mixed $post_id = 0 ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		$user    = self::actor();

		if ( $post_id <= 0 || $user <= 0 ) {
			return;
		}

		$answer = self::saver_answer( $user, $post_id );
		$key    = get_current_blog_id() . ':' . $post_id . ':' . $user;
		$kept   = self::$before_save[ $key ] ?? 0;

		// Only a narrowing answer changes saver(): a refusal stays, a 0 adds nothing.
		if ( 0 === $answer || $kept < 0 || $kept === $answer ) {
			return;
		}

		self::$before_save[ $key ] = $answer;
	}

	/**
	 * saver()'s answer from the post as it is now, for the actor.
	 *
	 * @param int $user    Current user.
	 * @param int $post_id Post ID.
	 * @return int
	 */
	private static function saver_answer( int $user, int $post_id ): int {
		// A failed read of the post never grants: refused, not the site's own write.
		if ( ! get_post( $post_id ) instanceof \WP_Post ) {
			return -$user;
		}

		$core = current_user_can( 'edit_post', $post_id );

		if ( self::host_answer( $core, 'edit', $post_id ) ) {
			return $user;
		}

		return $core ? -$user : 0;
	}

	/**
	 * Core's edit_post and the host's answer, both: for routes that never act on a host-only type, so the host can
	 * refuse but not grant.
	 *
	 * @since 1.0.8
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function edit_narrowed( int $post_id ): bool {
		return current_user_can( 'edit_post', $post_id ) && self::host_answer( true, 'edit', $post_id );
	}

	/**
	 * Core's read_post and the host's answer, both: the host can refuse but not grant, as edit_narrowed().
	 *
	 * @since 1.0.8.1
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function read_narrowed( int $post_id ): bool {
		return current_user_can( 'read_post', $post_id ) && self::host_answer( true, 'read', $post_id );
	}

	/**
	 * The perflocale/object/user_can answer for the current user, given core's.
	 *
	 * @param bool   $can     Core's answer.
	 * @param string $action  Semantic action.
	 * @param int    $post_id Post ID.
	 * @return bool
	 */
	private static function host_answer( bool $can, string $action, int $post_id ): bool {
		// For the filter to switch on (a listener answers for its own type only); read and filtered on every check, as
		// a host may count the filter's runs (did_filter()).
		$post_type = (string) get_post_type( $post_id );

		if ( $post_type === '' ) {
			return $can;
		}

		/**
		 * Filter whether the current user may act on one translatable object. A named saver is temporarily current.
		 *
		 * Answer with the host's own authorization function for your own post type; return `$can` for others.
		 * Returning true grants access; 'create' means a new post of this type. See docs-ai/11-code-rationale.md.
		 *
		 * @hook  perflocale/object/user_can
		 * @since 1.0.5
		 *
		 * @param bool   $can       Whether core's capability check passed.
		 * @param string $action    Semantic action: 'edit', 'delete', 'read' or 'create'.
		 * @param int    $post_id   Object being acted on.
		 * @param string $post_type Its post type.
		 * @return bool
		 */
		return (bool) apply_filters( 'perflocale/object/user_can', $can, $action, $post_id, $post_type );
	}

	/**
	 * Whether the current user may read a post's text: `read_post`, and for a password-protected post the edit right
	 * (core's REST gives protected content only to an editor or a password holder, and no automated read has one).
	 *
	 * @since 1.0.8
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	public static function read_text( \WP_Post $post ): bool {
		if ( ! self::check( 'read', 'read_post', $post->ID ) ) {
			return false;
		}

		return '' === (string) $post->post_password || self::check( 'edit', 'edit_post', $post->ID );
	}

	/**
	 * Whether the current user may create a new post of this post's type (its `create_posts`), host-aware.
	 *
	 * A non-string `create_posts` (Pods sets false) refuses everyone, super admins included.
	 *
	 * @param int $post_id Post the new translation would be copied from.
	 * @return bool False when the type is not registered or has no create capability name.
	 */
	public static function create_like( int $post_id ): bool {
		$type_object = get_post_type_object( (string) get_post_type( $post_id ) );
		$capability  = $type_object instanceof \WP_Post_Type ? ( $type_object->cap->create_posts ?? null ) : null;

		if ( ! is_string( $capability ) ) {
			return false;
		}

		return self::check( 'create', $capability, $post_id );
	}

	/**
	 * Whether the current user may create a term in `$term_id`'s taxonomy, as core rules a new term.
	 *
	 * That is edit_terms, or for a flat taxonomy also assign_terms, never per-term edit_term; wp_insert_term() checks none.
	 *
	 * @param int $term_id Term the new translation would be copied from.
	 * @return bool False when the term or its taxonomy does not exist.
	 */
	public static function create_term_like( int $term_id ): bool {
		$term     = get_term( $term_id );
		$taxonomy = $term instanceof \WP_Term ? get_taxonomy( $term->taxonomy ) : false;

		if ( ! $taxonomy instanceof \WP_Taxonomy ) {
			return false;
		}

		$caps = $taxonomy->hierarchical ? [ $taxonomy->cap->edit_terms ] : [ $taxonomy->cap->edit_terms, $taxonomy->cap->assign_terms ];

		foreach ( $caps as $capability ) {
			if ( is_string( $capability ) && current_user_can( $capability ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a term sync may write sibling term `$term_id`: edit_term on it, as core's term screen, for a person's request.
	 *
	 * Decided from the request (no user, or cron outside a user's job: the site's own write), never from a right the edit itself may have changed.
	 *
	 * @since 1.0.8.3
	 * @param int $term_id Sibling term to write.
	 * @return bool
	 * @phpstan-impure
	 */
	public static function term_sync_write( int $term_id ): bool {
		return self::actor() <= 0 || current_user_can( 'edit_term', $term_id );
	}
}
