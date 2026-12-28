<?php
/**
 * Who scheduled a post's text, and whether that user can still gate its publish; loaded on first use.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who scheduled a translatable post, bound to the text that user submitted (ContentSync gates the publish by it,
 * AutoTranslateJob spends only on that text) and the refusal check.
 */
final class ScheduledPublish {

	/** Post meta: "{user}:{mac}", the mac over blog, post, user (id and registration time) and the scheduled text one request of that user submitted. */
	public const META = '_perflocale_scheduled_by';

	/** Most posts kept per request (a bulk schedule); the oldest goes first. */
	private const CAP = 200;

	/**
	 * Texts this request submitted as scheduled: blog id => post id (0: the next post inserted) => text hash => user.
	 *
	 * @var array<int, array<int, array<string, int>>>
	 */
	private static array $submitted = [];

	/**
	 * `wp_insert_post_data` of a scheduled save: remember the text for that post before core writes it, in memory only.
	 *
	 * @param array<mixed> $data    Slashed post data.
	 * @param int          $post_id The post saved ($postarr's ID), 0 for a post core is about to insert.
	 * @return void
	 */
	public static function capture( array $data, int $post_id ): void {
		$text = [];

		foreach ( [ 'post_date_gmt', 'post_title', 'post_content', 'post_excerpt' ] as $field ) {
			$value  = wp_unslash( $data[ $field ] ?? '' );
			$text[] = is_scalar( $value ) ? (string) $value : '';
		}

		$blog = get_current_blog_id();
		$hash = \PerfLocale\Util\StateHash::plain( ...$text );
		$user = get_current_user_id();

		// A new post has no ID before the insert: one pending capture, which its own transition takes next.
		if ( 0 === $post_id ) {
			self::$submitted[ $blog ][0] = [ $hash => $user ];
			return;
		}

		$own = self::$submitted[ $blog ][ $post_id ] ?? [];
		unset( self::$submitted[ $blog ][ $post_id ], $own[ $hash ] );
		self::$submitted[ $blog ][ $post_id ] = $own + [ $hash => $user ];

		if ( count( self::$submitted[ $blog ] ) > self::CAP ) {
			unset( self::$submitted[ $blog ][ array_key_first( self::$submitted[ $blog ] ) ] );
		}
	}

	/**
	 * Record who scheduled a saved post, only for text this request submitted for that post (a reload showing another
	 * save's text records nothing).
	 *
	 * @param \WP_Post $post     The saved post, as transition_post_status passes it.
	 * @param bool     $inserted Whether core inserted it in this save (old status `new`): it takes the pending capture.
	 * @return void
	 */
	public static function note( \WP_Post $post, bool $inserted ): void {
		$blog = get_current_blog_id();
		$key  = $inserted ? 0 : (int) $post->ID;
		$hash = self::text( $post );
		$user = self::$submitted[ $blog ][ $key ][ $hash ] ?? null;

		if ( $inserted ) {
			unset( self::$submitted[ $blog ][0] );
		}

		$mac = null === $user ? null : self::mac( (int) $post->ID, $user, $hash );

		if ( null !== $mac ) {
			\PerfLocale\Database\MetaRows::put( (int) $post->ID, self::META, $user . ':' . $mac );
		}
	}

	/**
	 * Whether a move to publish from $old_status is WordPress publishing a scheduled post in a cron run, whoever is logged
	 * in (ALTERNATE_WP_CRON runs inside a person's request). DOING_CRON too: wp_doing_cron() is filterable.
	 *
	 * @param string $old_status Status before publish.
	 * @return bool
	 */
	public static function by_cron( string $old_status ): bool {
		return 'future' === $old_status && ( ( defined( 'DOING_CRON' ) && DOING_CRON ) || wp_doing_cron() ); // @phpstan-ignore phpstanWP.wpConstant.fetch (wp_doing_cron() is filterable)
	}

	/**
	 * The post's one record, null for none, false when unreadable, when the rows differ, or when none is of exactly this key.
	 *
	 * @param int $post_id Post.
	 * @return string|false|null
	 */
	public static function row( int $post_id ): string|false|null {
		// This statement's own rows: a failed or cancelled read is unreadable, never "no record".
		$read = \PerfLocale\Database\MetaRows::read( $post_id, self::META );

		if ( null === $read ) {
			return false;
		}

		$rows = array_values( array_unique( array_column( $read['rows'], 'value' ) ) );

		// Rows, but none of exactly this key: unreadable, not "scheduled before 1.0.8.1".
		return [] === $rows ? ( $read['other'] ? false : null ) : ( 1 === count( $rows ) && '' !== $rows[0] ? $rows[0] : false );
	}

	/**
	 * The user who scheduled the post's text: null for no record (scheduled before 1.0.8.1), false when the record is
	 * unreadable or does not cover this post's text.
	 *
	 * @param \WP_Post $post Post being published.
	 * @return int|false|null
	 */
	public static function who( \WP_Post $post ): int|false|null {
		$row = self::row( (int) $post->ID );

		return is_string( $row ) ? ( self::covers( $row, $post ) ? self::user( $row ) : false ) : $row;
	}

	/**
	 * Whether a record was written on this site for this post's text, date and the user it names.
	 *
	 * @param string   $row  Record.
	 * @param \WP_Post $post The post whose text is published or sent.
	 * @return bool
	 */
	public static function covers( string $row, \WP_Post $post ): bool {
		if ( 1 !== preg_match( '/^(0|[1-9][0-9]{0,18}):([0-9a-f]{64})\z/', $row, $m ) ) {
			return false;
		}

		$mac = self::mac( (int) $post->ID, (int) $m[1], self::text( $post ) );

		return null !== $mac && hash_equals( $mac, $m[2] );
	}

	/**
	 * The user a well-formed record names.
	 *
	 * @param string $row Record.
	 * @return int
	 */
	public static function user( string $row ): int {
		return (int) strstr( $row, ':', true );
	}

	/**
	 * The hash of a post's scheduled text: date, title, content, excerpt.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function text( \WP_Post $post ): string {
		return \PerfLocale\Util\StateHash::plain( (string) $post->post_date_gmt, (string) $post->post_title, (string) $post->post_content, (string) $post->post_excerpt );
	}

	/**
	 * The record's mac, keyed by the site's salt (a copied row never verifies elsewhere); null when the user is missing
	 * or unreadable. The registration time binds the user, not an id a new user can be given again (MySQL 5.7 reuses it).
	 *
	 * @param int    $post_id Post.
	 * @param int    $user    User (0: none).
	 * @param string $hash    Text hash.
	 * @return string|null
	 */
	private static function mac( int $post_id, int $user, string $hash ): ?string {
		$data = 0 === $user ? null : get_userdata( $user );

		if ( 0 !== $user && ! $data instanceof \WP_User ) {
			return null;
		}

		$registered = null === $data ? '' : (string) $data->user_registered;

		return \PerfLocale\Util\StateHash::keyed( wp_salt( 'auth' ), 'perflocale-scheduled-by', (string) get_current_blog_id(), (string) $post_id, (string) $user, $registered, $hash );
	}

	/**
	 * The user gating a publish, or ContentSync::SCHEDULE_REFUSED when that user is missing, has no role here, was
	 * not readable or the caller refused it. A super admin needs no role on the site.
	 *
	 * @param int    $post_id Post being published.
	 * @param int    $user_id User the filter chose.
	 * @param bool   $lost    Whether the record could not be read or does not cover the post.
	 * @param string $why     A refusal decided by the caller ('filtered'), or ''.
	 * @return int
	 */
	public static function gate( int $post_id, int $user_id, bool $lost, string $why = '' ): int {
		$reason = '' !== $why ? $why : ( $lost ? 'unreadable' : self::refusal( $user_id ) );

		if ( '' === $reason ) {
			return $user_id;
		}

		if ( has_action( 'perflocale/sync/scheduled_publish_refused' ) ) {
			/**
			 * Fires when Sync Fields meta written while WordPress publishes a scheduled post without a person is not synced.
			 * A publish during which nothing is written copies nothing and does not fire it (since 1.0.8.3).
			 *
			 * The siblings a sync would change are marked stale, as for a save that may not write them.
			 *
			 * @hook  perflocale/sync/scheduled_publish_refused
			 * @since 1.0.8.1
			 *
			 * @param int    $post_id Post being published.
			 * @param int    $user_id User whose rights would gate it (the filter's return for 'filtered'), 0 when the record was unreadable.
			 * @param string $reason  'missing', 'no_role', 'unreadable' (also a record that does not cover the published text or whose user is gone), or
			 *                        'filtered' (perflocale/sync/scheduled_publish_user changed the user).
			 */
			do_action( 'perflocale/sync/scheduled_publish_refused', $post_id, $lost ? 0 : $user_id, $reason );
		}

		return ContentSync::SCHEDULE_REFUSED;
	}

	/**
	 * Why a user cannot gate a publish ('' when they can).
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private static function refusal( int $user_id ): string {
		$user = get_userdata( $user_id );

		if ( ! $user instanceof \WP_User ) {
			return '' !== \PerfLocale\Admin\Typed::wpdb()->last_error ? 'unreadable' : 'missing';
		}

		return [] === $user->roles && ! is_super_admin( $user_id ) ? 'no_role' : '';
	}
}
