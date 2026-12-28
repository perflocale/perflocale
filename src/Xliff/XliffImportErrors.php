<?php
/**
 * XLIFF import error report.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Xliff;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects the units an XLIFF import could not apply, as one message per post and cause.
 *
 * The importer supplies a title only for a post the current user can edit.
 */
final class XliffImportErrors {

	/** The post the unit names does not exist. */
	public const NOT_FOUND = 'not_found';

	/** The post is another one than the file was exported from (detail: its title in the file). */
	public const OTHER_POST = 'other_post';

	/** Imported, but the post's text is not the file's. */
	public const CHANGED_SINCE = 'changed_since';

	/** The user cannot edit the post the unit names. */
	public const CANNOT_EDIT = 'cannot_edit';

	/** The user cannot edit the existing translation the text would go to. */
	public const CANNOT_EDIT_TRANSLATION = 'cannot_edit_translation';

	/** The user cannot edit the post a new translation would be copied from. */
	public const CANNOT_EDIT_COPY_SOURCE = 'cannot_edit_copy_source';

	/** The translation is one the user may not view: named nowhere. */
	public const TRANSLATION_UNAVAILABLE = 'translation_unavailable';

	/** The post a new translation would be copied from is one the user may not view: named nowhere. */
	public const COPY_SOURCE_UNAVAILABLE = 'copy_source_unavailable';

	/** The user may not create posts of the type a new translation would have. */
	public const CANNOT_CREATE = 'cannot_create';

	/** Creating the translation failed. */
	public const CREATE_FAILED = 'create_failed';

	/** Saving the translated fields failed. */
	public const SAVE_FAILED = 'save_failed';

	/** The unit holds content a page builder renders from its own layout (detail: the builder name). */
	public const BUILDER_LAYOUT = 'builder_layout';
	/** The unit adds markup that is not allowed in translations. */
	public const UNSAFE_MARKUP = 'unsafe_markup';

	/** The unit changes the original's blocks or block settings, or adds a shortcode. */
	public const CHANGED_STRUCTURE = 'changed_structure';
	/** The unit is the content or excerpt of a form definition (HostDocuments). */
	public const HOST_DOCUMENT = 'host_document';

	/** The file's target language is the post's own language (detail: its slug). */
	public const SOURCE_LANGUAGE = 'source_language';

	/** An unstamped file would write the group's original through one of its translations (detail: the language slug). */
	public const ORIGINAL_POST = 'original_post';

	/** An unstamped file would write a post that existed before the import, and the site has no default language. */
	public const NO_DEFAULT_LANGUAGE = 'no_default_language';

	/** The translation was not created because another unit of the post was refused. */
	public const NOT_CREATED = 'not_created';

	/** A stopped import's translation was edited since: left as it is. */
	public const RECOVERY_EDITED_TRANSLATION = 'recovery_edited_translation';

	/** A stopped import's unlinked draft may have been edited since: kept. */
	public const RECOVERY_EDITED_DRAFT = 'recovery_edited_draft';

	/** A stopped import's unlinked draft was moved to the trash. */
	public const RECOVERY_TRASHED = 'recovery_trashed';

	/** A stopped import's unlinked draft could not be moved to the trash: kept. */
	public const RECOVERY_NOT_TRASHED = 'recovery_not_trashed';

	/** The user may not finish a stopped import's translation. */
	public const RECOVERY_CANNOT_FINISH = 'recovery_cannot_finish';

	/** The user may not delete a stopped import's unlinked draft. */
	public const RECOVERY_CANNOT_DELETE = 'recovery_cannot_delete';

	/** A stopped import's unlinked draft could not be proven unchanged: kept. */
	public const RECOVERY_KEPT_DRAFT = 'recovery_kept_draft';

	/** A stopped import's unlinked draft, unchanged since the stop: kept (recovery never trashes). */
	public const RECOVERY_STOPPED_DRAFT = 'recovery_stopped_draft';

	/** A stopped import's creation could not be checked (a read failed): kept, checked again by the next import. */
	public const RECOVERY_UNCHECKED = 'recovery_unchecked';

	/** This import's translation was created, but its temporary guid could not be replaced yet (retried later). */
	public const RECOVERY_GUID_PENDING = 'recovery_guid_pending';

	/** This import's own creation could not be finished: its unlinked draft was kept. */
	public const RECOVERY_LEFT_DRAFT = 'recovery_left_draft';

	/** A stopped import's translation: copying the original's custom fields, image or terms failed again. */
	public const RECOVERY_COPY_FAILED = 'recovery_copy_failed';

	/** A stopped import's translation already had its featured image or terms: kept, not copied again. */
	public const RECOVERY_KEPT_SET = 'recovery_kept_set';

	/** The unit was imported, but its links could not be looked up, so they were not updated. */
	public const LINKS_NOT_UPDATED = 'links_not_updated';

	/** The unit is only partly translated: the stored translation stays. */
	public const UNFINISHED = 'unfinished';

	/** Unit ids listed in full up to this many; a longer list is shortened. */
	public const UNIT_LIST_MAX = 5;

	/** Unit ids named before "and N more" in a shortened list. */
	public const UNIT_LIST_SHOWN = 2;

	/** Longest unit id shown, in characters, before it is cut (a valid id is at most 32). */
	public const UNIT_ID_MAX = 40;

	/** Longest title shown, in characters, before it is cut. */
	public const TITLE_MAX = 60;

	/** Causes whose message never carries a title, whatever the caller supplies. */
	private const NO_TITLE = [ self::NOT_FOUND, self::CANNOT_EDIT, self::CHANGED_SINCE ];

	/**
	 * One entry per post, cause and other post, in the order first reported.
	 *
	 * @var array<string, array{cause: string, post_id: int, units: array<int, string>, other_id: int, detail: string}>
	 */
	private array $groups = [];

	/**
	 * Record one unit that could not be applied.
	 *
	 * @param string $cause    One of the class constants.
	 * @param int    $post_id  Post ID the unit names.
	 * @param string $unit_id  Unit id as written in the file.
	 * @param int    $other_id The translation or copy source the cause is about, else 0.
	 * @param string $detail   What the cause names, for a message that lists it (the first one reported is kept).
	 * @return void
	 */
	public function add( string $cause, int $post_id, string $unit_id, int $other_id = 0, string $detail = '' ): void {
		$key = $cause . ':' . $post_id . ':' . $other_id;

		if ( ! isset( $this->groups[ $key ] ) ) {
			$this->groups[ $key ] = [
				'cause'    => $cause,
				'post_id'  => $post_id,
				'units'    => [],
				'other_id' => $other_id,
				'detail'   => $detail,
			];
		}

		if ( ! in_array( $unit_id, $this->groups[ $key ]['units'], true ) ) {
			$this->groups[ $key ]['units'][] = $unit_id;
		}
	}

	/**
	 * The messages, one per post, cause and other post.
	 *
	 * @param callable $title_for Returns the title to show for a post ID and a cause, or ''.
	 * @phpstan-param callable(int, string): string $title_for
	 * @return array<int, string>
	 */
	public function messages( callable $title_for ): array {
		$out = [];

		foreach ( $this->groups as $group ) {
			$title = in_array( $group['cause'], self::NO_TITLE, true ) ? '' : $title_for( $group['post_id'], $group['cause'] );
			$out[] = self::message( $group['cause'], $group['post_id'], $title, $group['units'], $group['other_id'], $group['detail'] );
		}

		return $out;
	}

	/**
	 * Build one message.
	 *
	 * @param string             $cause    One of the class constants.
	 * @param int                $post_id  Post ID the units name.
	 * @param string             $title    Title to show, or '' for none.
	 * @param array<int, string> $units    Unit ids.
	 * @param int                $other_id The translation or copy source, else 0.
	 * @param string             $detail   What the cause names (RECOVERY_COPY_FAILED, RECOVERY_KEPT_SET: the items; BUILDER_LAYOUT: the
	 *                                     builder; SOURCE_LANGUAGE, ORIGINAL_POST: the language slug; OTHER_POST: the title in the file), else ''.
	 * @return string
	 */
	public static function message( string $cause, int $post_id, string $title, array $units, int $other_id = 0, string $detail = '' ): string {
		$subject = self::subject( $post_id, in_array( $cause, self::NO_TITLE, true ) ? '' : $title, $units );

		switch ( $cause ) {
			case self::NOT_FOUND:
				/* translators: %s: the post and its unit ids, for example: Post 99 (units post-99-title, post-99-content). */
				return sprintf( __( '%s: this post does not exist on this site. The file may come from another site, or the post was deleted.', 'perflocale' ), $subject );

			case self::OTHER_POST:
				// A title that may not be shown hides the file's too: it can be an older title of the same post.
				$titles = '' === $title ? [ '...', '...' ] : array_map( static fn( string $text ): string => '' === $text ? __( '(no title)', 'perflocale' ) : $text, [ self::short_title( $title ), self::short_title( $detail ) ] );

				if ( $titles[0] === $titles[1] ) {
					/* translators: 1: post ID. 2: the post's title, or "..." when it may not be shown. */
					return sprintf( __( 'Not imported: the text of post %1$d ("%2$s") is different here. The file seems to come from another site or an older version. Export it again from this site.', 'perflocale' ), $post_id, $titles[0] );
				}

				/* translators: 1: post ID. 2: the post's title on this site. 3: the post's title in the XLIFF file. */
				return sprintf( __( 'Not imported: post %1$d does not match the file ("%2$s" here, "%3$s" in the file). The file seems to come from another site. Export it again from this site.', 'perflocale' ), $post_id, $titles[0], $titles[1] );

			case self::CHANGED_SINCE:
				/* translators: %d: post ID. */
				return sprintf( __( 'The text of post %d has changed since the export; the translation may not fit.', 'perflocale' ), $post_id );

			case self::CANNOT_EDIT:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-title). */
				return sprintf( __( '%s: you do not have permission to edit this post.', 'perflocale' ), $subject );

			case self::CANNOT_EDIT_TRANSLATION:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the post's translation. */
				return sprintf( __( '%1$s: you do not have permission to edit its translation (post %2$d).', 'perflocale' ), $subject, $other_id );

			case self::CANNOT_EDIT_COPY_SOURCE:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the post the translation would be copied from. */
				return sprintf( __( '%1$s: you need read and edit rights on the original this translation is copied from (post %2$d).', 'perflocale' ), $subject, $other_id );

			case self::TRANSLATION_UNAVAILABLE:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-title). */
				return sprintf( __( '%s: its translation cannot be created or updated: this content has a translation you cannot open. Ask an editor who can open it.', 'perflocale' ), $subject );

			case self::COPY_SOURCE_UNAVAILABLE:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-title). */
				return sprintf( __( '%s: its translation cannot be created or updated: you cannot open its original. Ask an editor who can open it.', 'perflocale' ), $subject );

			case self::CANNOT_CREATE:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-title). */
				return sprintf( __( '%s: you do not have permission to create translations of this content.', 'perflocale' ), $subject );

			case self::RECOVERY_EDITED_TRANSLATION:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the post's translation. */
				return sprintf( __( '%1$s: its translation (post %2$d) may have been edited since an earlier import stopped while creating it, so it was left as it is and may lack the original\'s custom fields, image and terms. To apply this file\'s text to it, import the file again.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_EDITED_DRAFT:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the draft. */
				return sprintf( __( '%1$s: an earlier import that stopped left an unlinked draft (post %2$d) that may have been edited since, so it was kept. Delete it if you do not need it.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_TRASHED:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the draft. */
				return sprintf( __( '%1$s: an earlier import that stopped left an unlinked draft (post %2$d), which was moved to the trash. Restore it from the trash if you need it.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_NOT_TRASHED:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the draft. */
				return sprintf( __( '%1$s: an earlier import that stopped left an unlinked draft (post %2$d), which could not be moved to the trash (the site\'s trash may be turned off), so it was kept. Delete it if you do not need it.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_CANNOT_FINISH:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the post's translation. */
				return sprintf( __( '%1$s: an earlier import stopped while creating its translation (post %2$d), and you do not have permission to copy the original\'s custom fields, image and terms to it. Ask an editor of both posts to copy them.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_CANNOT_DELETE:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the draft. */
				return sprintf( __( '%1$s: an earlier import that stopped left an unlinked draft (post %2$d) that you do not have permission to delete. Ask an editor to delete it.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_KEPT_DRAFT:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the draft. */
				return sprintf( __( '%1$s: an earlier import stopped while creating its translation and left a draft (post %2$d), which was kept. If you do not need it, delete it, or ask an editor to, before you publish the new translation; otherwise the new translation\'s address may end in -2.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_STOPPED_DRAFT:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the draft. */
				return sprintf( __( '%1$s: an earlier import that stopped left an unlinked draft (post %2$d), unchanged since, so it was kept. Move it to the trash if you do not need it.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_UNCHECKED:
				if ( 0 === $other_id ) {
					/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-title). */
					return sprintf( __( '%s: an earlier import that stopped could not be checked (a database read failed). Import the file again later; it is checked again then.', 'perflocale' ), $subject );
				}

				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the draft. */
				return sprintf( __( '%1$s: an earlier import that stopped left an unlinked draft (post %2$d) that could not be checked (a database read failed), so it was kept. Import the file again later; it is checked again then.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_GUID_PENDING:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the translation. */
				return sprintf( __( '%1$s: the translation (post %2$d) was created and works, but its temporary guid could not be replaced yet (a database write failed). It is retried when a stopped import of this post is next recovered.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_LEFT_DRAFT:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the draft. */
				return sprintf( __( '%1$s: the translation could not be finished, and its unlinked draft (post %2$d) was kept. Delete it if you do not need it.', 'perflocale' ), $subject, $other_id );

			case self::RECOVERY_COPY_FAILED:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the post's translation. 3: comma-separated items, for example: custom fields (_price, gallery), featured image. */
				return sprintf( __( '%1$s: an earlier import stopped while creating its translation (post %2$d), and these items still did not copy from the original: %3$s. Fill them in on the translation.', 'perflocale' ), $subject, $other_id, '' !== $detail ? $detail : __( 'custom fields, image or terms', 'perflocale' ) );

			case self::RECOVERY_KEPT_SET:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: ID of the post's translation. 3: comma-separated items, for example: featured image, categories and tags. */
				return sprintf( __( '%1$s: an earlier import stopped while creating its translation (post %2$d). These were already set on the translation, so they were kept instead of copied from the original: %3$s.', 'perflocale' ), $subject, $other_id, $detail );

			case self::LINKS_NOT_UPDATED:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-content). */
				return sprintf( __( '%s: the text was imported, but its links were not updated: the site\'s database did not answer. The next translation update tries again.', 'perflocale' ), $subject );

			case self::UNFINISHED:
				$count = count( $units );

				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-content). 2: number of texts (title, content, excerpt). */
				return sprintf( _n( '%1$s: %2$d text was not imported because parts of it have no translation in the file. The existing translation stays as it is. Translate every part and import the file again. Where a part stays the same, copy the original text into it and mark it as translated.', '%1$s: %2$d texts were not imported because parts of them have no translation in the file. The existing translations stay as they are. Translate every part and import the file again. Where a part stays the same, copy the original text into it and mark it as translated.', $count, 'perflocale' ), $subject, $count );

			case self::UNSAFE_MARKUP:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-content). */
				return sprintf( __( '%s: the translation adds HTML that is not allowed in translations (such as a script, an event attribute or a script link), so this unit was not imported. Remove that markup from the file, or keep the original\'s markup unchanged, and import it again.', 'perflocale' ), $subject );

			case self::BUILDER_LAYOUT:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-content). 2: page builder name. 3: page builder name. */
				return sprintf( __( '%1$s: %2$s shows this page from its own layout, so its text was not imported. Translate the layout in %3$s.', 'perflocale' ), $subject, $detail, $detail );

			case self::CHANGED_STRUCTURE:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-content). */
				return sprintf( __( '%s: the translation changes the original\'s blocks or block settings, or adds a shortcode, so this unit was not imported. Keep the original\'s blocks, block settings and shortcodes, translate only their text, and import it again.', 'perflocale' ), $subject );
			case self::HOST_DOCUMENT:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-content). */
				return sprintf( __( '%s: this is a form definition, not text, so this unit was not imported. Translate the form\'s texts in its own editor.', 'perflocale' ), $subject );

			case self::SOURCE_LANGUAGE:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: language slug. */
				return sprintf( __( '%1$s: "%2$s" is this post\'s own language, so this unit was not imported: it would overwrite this post\'s own text. Import a file exported from this post for another language.', 'perflocale' ), $subject, $detail );

			case self::ORIGINAL_POST:
				/* translators: 1: the post and its unit ids, for example: Post 42 (unit post-42-title). 2: language slug. */
				return sprintf( __( '%1$s: this unit would overwrite the original post in %2$s, and the file does not say it was exported for %2$s, so it was not imported. To update the original, export the file for %2$s from this site again and import that file.', 'perflocale' ), $subject, $detail );

			case self::NO_DEFAULT_LANGUAGE:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-title). */
				return sprintf( __( '%s: this site has no default language, so the import could not check that this unit leaves the original post unchanged, and it was not imported. Set a default language, or export the file again from this site, and import it again.', 'perflocale' ), $subject );

			case self::NOT_CREATED:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-title). */
				return sprintf( __( '%s: another unit of this post was refused, so its translation was not created and this unit was not imported. Fix the refused unit and import the file again.', 'perflocale' ), $subject );

			case self::CREATE_FAILED:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-title). */
				return sprintf( __( '%s: the translation could not be created. Import the file again; if it keeps failing, check the PHP error log.', 'perflocale' ), $subject );

			default:
				/* translators: %s: the post and its unit ids, for example: Post 42 (unit post-42-title). */
				return sprintf( __( '%s: the translation could not be saved. Import the file again; if it keeps failing, check the PHP error log.', 'perflocale' ), $subject );
		}
	}

	/**
	 * "Post 42 "About us" (units post-42-title, post-42-content)".
	 *
	 * @param int                $post_id Post ID.
	 * @param string             $title   Title, or '' for none.
	 * @param array<int, string> $units   Unit ids.
	 * @return string
	 */
	public static function subject( int $post_id, string $title, array $units ): string {
		/* translators: %s: comma-separated unit ids from the XLIFF file, for example: post-42-title, post-42-content. */
		$unit_part = sprintf( _n( 'unit %s', 'units %s', count( $units ), 'perflocale' ), self::unit_list( $units ) );
		$title     = self::short_title( $title );

		if ( $title === '' ) {
			/* translators: 1: post ID. 2: the unit ids, for example: units post-42-title, post-42-content. */
			return sprintf( __( 'Post %1$d (%2$s)', 'perflocale' ), $post_id, $unit_part );
		}

		/* translators: 1: post ID. 2: post title. 3: the unit ids, for example: units post-42-title, post-42-content. */
		return sprintf( __( 'Post %1$d "%2$s" (%3$s)', 'perflocale' ), $post_id, $title, $unit_part );
	}

	/**
	 * Unit ids, each cut to UNIT_ID_MAX, joined with commas; a list longer than UNIT_LIST_MAX names the first
	 * UNIT_LIST_SHOWN.
	 *
	 * @param array<int, string> $units Unit ids.
	 * @return string
	 */
	public static function unit_list( array $units ): string {
		$units = array_map( static fn( string $id ): string => strlen( $id ) > self::UNIT_ID_MAX ? substr( $id, 0, self::UNIT_ID_MAX - 3 ) . '...' : $id, array_values( $units ) );
		$count = count( $units );

		if ( $count <= self::UNIT_LIST_MAX ) {
			return implode( ', ', $units );
		}

		return sprintf(
			/* translators: 1: comma-separated unit ids. 2: how many more unit ids there are. */
			__( '%1$s and %2$d more', 'perflocale' ),
			implode( ', ', array_slice( $units, 0, self::UNIT_LIST_SHOWN ) ),
			$count - self::UNIT_LIST_SHOWN
		);
	}

	/**
	 * A title on one line, without markup, cut to TITLE_MAX characters.
	 *
	 * @param string $title Raw title.
	 * @return string
	 */
	public static function short_title( string $title ): string {
		$title = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $title ) ) );

		if ( mb_strlen( $title ) > self::TITLE_MAX ) {
			$title = rtrim( mb_substr( $title, 0, self::TITLE_MAX - 3 ) ) . '...';
		}

		return $title;
	}
}
