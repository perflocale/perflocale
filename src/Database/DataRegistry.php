<?php
/**
 * The data registry: every piece of data PerfLocale stores, and what each
 * stored-data path does with it.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One declaration per stored item, id `<kind>:<name>`: owner, export section or why not, import, uninstall, copy and sync rules.
 * Pure data (no class references, no WordPress calls but guarded apply_filters()): uninstall.php and the gate load it without the
 * autoloader. Never loaded on a visitor request (gate rule E8). Entry shape: docs-ai/11-code-rationale.md, "DataRegistry: entry shape".
 */
final class DataRegistry {

	/**
	 * Version of the entry shape, raised when a key is added, removed or changes meaning, so a tool can refuse an unknown shape.
	 */
	public const REGISTRY_VERSION = 2;

	/**
	 * The filter through which add-ons and extensions declare their stored data (extension_entries()).
	 */
	public const EXTENSION_FILTER = 'perflocale/data_registry/entries';

	public const KINDS = [ 'table', 'option', 'network_option', 'transient', 'site_transient', 'post_meta', 'term_meta', 'user_meta', 'order_meta', 'file', 'cron' ];

	public const META_KINDS = [ 'post_meta', 'term_meta', 'user_meta', 'order_meta' ];

	public const CLASSES = [ 'USER', 'CONFIG', 'SECRET', 'DERIVED', 'STATE', 'DIAG', 'LEGACY', 'FOREIGN', 'NAMESPACE' ];

	public const NOT_EXPORTED = [ 'derived', 'secret', 'site_specific', 'transient_state', 'per_user', 'foreign', 'legacy', 'namespace' ];

	public const IMPORT_MERGE = [ 'insert_if_absent', 'union_keys', 'natural_key', 'never' ];

	public const IMPORT_REPLACE = [ 'overwrite', 'wipe_and_insert', 'apply_config' ];

	public const IMPORT_IDS = [ 'none', 'same_site', 'fk_map' ];

	public const IMPORT_OBJECTS = [ 'attachment', 'nav_menu', 'shop_order', 'translatable_post', 'product', 'gf_form' ];

	public const UNINSTALL = [ 'data', 'always', 'last', 'own_step', 'keep' ];

	public const SCOPES = [ 'blog', 'network', 'network_final' ];

	public const COPY = [ 'yes', 'no', 'if_synced' ];

	public const SYNC = [ 'never', 'if_listed' ];

	public const DEACTIVATE = [ 'clear', 'keep' ];

	/**
	 * What CacheManager::flush_all() does with a transient of each class: STATE kept, DERIVED and LEGACY deleted.
	 *
	 * NAMESPACE is the uninstall sweep, not a stored item; a transient of another class has no rule (gate rule E13).
	 */
	public const FLUSH_TRANSIENT_CLASSES = [
		'STATE'     => 'keep',
		'DERIVED'   => 'delete',
		'LEGACY'    => 'delete',
		'NAMESPACE' => 'none',
	];

	/**
	 * The name prefix of the transients CacheManager::flush_all() sweeps.
	 */
	public const FLUSH_SWEEP_PREFIX = 'perflocale_';

	public const REQUIRED_KEYS = [ 'kind', 'name', 'owner', 'class', 'export', 'not_exported', 'import', 'uninstall', 'scope', 'copy', 'sync', 'deactivate', 'fixture', 'since' ];

	public const OPTIONAL_KEYS = [ 'note', 'gap', 'sanitize_import', 'group' ];

	/**
	 * The export section that carries add-on data, and in which an extension
	 * entry may declare a group.
	 */
	public const ADDON_SECTION = 'addon_data';

	/**
	 * A group id: lowercase letters, digits, `-` and `_`, 1 to 40 characters.
	 */
	public const GROUP_ID_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,39}$/';

	/**
	 * Longest group label, in bytes.
	 */
	public const GROUP_LABEL_MAX_BYTES = 200;

	/**
	 * The `data` member prefix of add-on data: each part (`<owner>`, or `<owner>/<group id>` with its own checkbox)
	 * travels as its own row lists, `addon_data/<part>/<row list>`.
	 */
	public const ADDON_MEMBER_PREFIX = 'addon_data/';

	/**
	 * Envelope member next to `sections` naming the group parts a file carries (part => label); written only for a group.
	 */
	public const ADDON_GROUPS_KEY = 'addon_groups';

	/**
	 * Column classes of TABLES; `fk:<table>` and `object_ref:<type column>` carry their target after the colon.
	 */
	public const COLUMN_CLASSES = [ 'pk', 'user', 'natural_key', 'timestamp', 'derived', 'state' ];

	/**
	 * How a Merge import treats a table's rows: natural_key (look up, insert when absent, map the id),
	 * fk_map (a new row per source row, ids mapped), skip_on_unique (skip a row that hits a unique key), skip (Merge leaves
	 * the table out; only Replace imports it, with this site's ids).
	 */
	public const TABLE_MERGE = [ 'natural_key', 'fk_map', 'skip_on_unique', 'skip' ];

	/**
	 * Classes of the `perflocale_settings` keys: portable (exported, applied by Replace), secret (never in the file),
	 * site_specific (exported; a Replace keeps the target's value), state (exported, ignored on import), server_specific
	 * (a server path: exported and applied only by a user who may set it, applied only when it passes this server's checks).
	 */
	public const SETTING_CLASSES = [ 'portable', 'secret', 'site_specific', 'state', 'server_specific' ];

	/**
	 * Name placeholders and the regular expression each one stands for.
	 */
	public const PLACEHOLDERS = [
		'{id}'     => '[0-9]+',
		'{user}'   => '[0-9]+',
		'{lang}'   => '[a-z]{2,3}(?:-[a-z]{2,3})?',
		'{md5}'    => '[0-9a-f]{32}',
		'{group}'  => 'perflocale(?:_[a-z]+)*',
		'{type}'   => '[a-z0-9_]+',
		'{updir}'  => '(?:translations|temp|exports)',
		'{ym}'     => '[0-9]{4}_[0-9]{2}',
		'{token}'  => '[A-Za-z0-9_-]+',
		'{key}'    => '[A-Za-z0-9_:-]+',
		'{addon}'  => '[a-z0-9-]+',
		'{locale}' => '[a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-z]+)?',
		'{prefix}' => '[A-Za-z0-9_]+',
	];

	/**
	 * Two sample values per placeholder: the overlap check expands every pattern with them.
	 */
	public const PLACEHOLDER_SAMPLES = [
		'{id}'     => [ '7', '1234' ],
		'{user}'   => [ '3', '42' ],
		'{lang}'   => [ 'de', 'pt-br' ],
		'{md5}'    => [ '0123456789abcdef0123456789abcdef', 'fedcba9876543210fedcba9876543210' ],
		'{group}'  => [ 'perflocale', 'perflocale_trans' ],
		'{type}'   => [ 'post', 'data_import' ],
		'{updir}'  => [ 'translations', 'exports' ],
		'{ym}'     => [ '2026_10', '1999_01' ],
		'{token}'  => [ 'abc', 'Z9-x_1' ],
		'{key}'    => [ 'translations_post_12', 'fr:5:0123456789abcdef0123456789abcdef' ],
		'{addon}'  => [ 'gravity-forms', 'woocommerce' ],
		'{locale}' => [ 'de_DE', 'pt_BR_formal' ],
		'{prefix}' => [ 'wp_', 'wp_2_' ],
	];

	/**
	 * Kinds an extension entry may declare; an add-on's own table goes through HasSchema and HasUninstallTargets.
	 */
	public const EXTENSION_KINDS = [ 'option', 'network_option', 'transient', 'site_transient', 'post_meta', 'term_meta', 'user_meta', 'order_meta', 'cron' ];

	/**
	 * Names that look like a credential: DataExporter::CREDENTIAL_KEY_PATTERN, kept equal by gate rule E7.
	 *
	 * An exported extension entry may not have one unless perflocale/data_registry/is_secret declares it not secret.
	 */
	public const CREDENTIAL_NAME_PATTERN = '/_api_?key|_secret|_password|_credentials?|_encrypted|_token(?:_|$)|_auth(?:_|$)|_key$/i';

	/**
	 * WordPress core option names an exported extension entry may not take (installed options, roles, cron, salts, tokens,
	 * per-site theme, widget, menu and update state). `{token}` is a theme slug, taxonomy or auto_update_ suffix.
	 * Compared case-insensitively, as the option_name collation compares.
	 */
	public const WP_CORE_OPTIONS = [
		'siteurl',
		'home',
		'blogname',
		'blogdescription',
		'users_can_register',
		'admin_email',
		'start_of_week',
		'use_balanceTags',
		'use_smilies',
		'require_name_email',
		'comments_notify',
		'posts_per_rss',
		'rss_use_excerpt',
		'mailserver_url',
		'mailserver_login',
		'mailserver_pass',
		'mailserver_port',
		'default_category',
		'default_comment_status',
		'default_ping_status',
		'default_pingback_flag',
		'posts_per_page',
		'date_format',
		'time_format',
		'links_updated_date_format',
		'comment_moderation',
		'moderation_notify',
		'permalink_structure',
		'rewrite_rules',
		'hack_file',
		'blog_charset',
		'moderation_keys',
		'active_plugins',
		'category_base',
		'ping_sites',
		'comment_max_links',
		'gmt_offset',
		'default_email_category',
		'recently_edited',
		'template',
		'stylesheet',
		'comment_registration',
		'html_type',
		'use_trackback',
		'default_role',
		'db_version',
		'uploads_use_yearmonth_folders',
		'upload_path',
		'blog_public',
		'default_link_category',
		'show_on_front',
		'tag_base',
		'show_avatars',
		'avatar_rating',
		'upload_url_path',
		'thumbnail_size_w',
		'thumbnail_size_h',
		'thumbnail_crop',
		'medium_size_w',
		'medium_size_h',
		'avatar_default',
		'large_size_w',
		'large_size_h',
		'image_default_link_type',
		'image_default_size',
		'image_default_align',
		'close_comments_for_old_posts',
		'close_comments_days_old',
		'thread_comments',
		'thread_comments_depth',
		'page_comments',
		'comments_per_page',
		'default_comments_page',
		'comment_order',
		'sticky_posts',
		'widget_categories',
		'widget_text',
		'widget_rss',
		'widget_archives',
		'widget_block',
		'widget_calendar',
		'widget_custom_html',
		'widget_links',
		'widget_meta',
		'widget_nav_menu',
		'widget_pages',
		'widget_recent-comments',
		'widget_recent-posts',
		'widget_search',
		'widget_tag_cloud',
		'widget_media_audio',
		'widget_media_gallery',
		'widget_media_image',
		'widget_media_video',
		'widget_recent_entries',
		'widget_recent_comments',
		'uninstall_plugins',
		'timezone_string',
		'page_for_posts',
		'page_on_front',
		'default_post_format',
		'link_manager_enabled',
		'finished_splitting_shared_terms',
		'site_icon',
		'medium_large_size_w',
		'medium_large_size_h',
		'wp_page_for_privacy_policy',
		'show_comments_cookies_opt_in',
		'admin_email_lifespan',
		'disallowed_keys',
		'comment_previously_approved',
		'auto_plugin_theme_update_emails',
		'auto_update_core_dev',
		'auto_update_core_minor',
		'auto_update_core_major',
		'wp_force_deactivated_plugins',
		'wp_attachment_pages_enabled',
		'wp_notes_notify',
		'initial_db_version',
		'{wpdb}user_roles',
		'cron',
		'fresh_site',
		'auth_key',
		'auth_salt',
		'secure_auth_key',
		'secure_auth_salt',
		'logged_in_key',
		'logged_in_salt',
		'nonce_key',
		'nonce_salt',
		'secret_key',
		'recovery_keys',
		'recovery_mode_auth_key',
		'recovery_mode_auth_salt',
		'adminhash',
		'delete_blog_hash',
		'WPLANG',
		'new_admin_email',
		'sidebars_widgets',
		'theme_mods_{token}',
		'current_theme',
		'theme_switched',
		'stylesheet_root',
		'template_root',
		'nav_menu_options',
		'theme_switch_menu_locations',
		'customize_stashed_theme_mods',
		'site_logo',
		'recently_activated',
		'auto_update_{token}',
		'db_upgraded',
		'can_compress_scripts',
		'default_term_{token}',
	];

	/**
	 * Meta keys WordPress core owns, which an exported extension entry may not take; `{wpdb}` is the table prefix.
	 */
	public const WP_CORE_META = [
		'_wp_{type}',
		'_edit_lock',
		'_edit_last',
		'_thumbnail_id',
		'_menu_item_{type}',
		'_encloseme',
		'_pingme',
		'enclosure',
		'_oembed_{md5}',
		'_oembed_time_{md5}',
		'{wpdb}capabilities',
		'{wpdb}{id}_capabilities',
		'{wpdb}user_level',
		'{wpdb}{id}_user_level',
		'{wpdb}user-settings',
		'{wpdb}user-settings-time',
		'{wpdb}persisted_preferences',
		'{wpdb}dashboard_quick_press_last_post_id',
		'user_level',
		'session_tokens',
		'_application_passwords',
		'nickname',
		'first_name',
		'last_name',
		'description',
		'rich_editing',
		'syntax_highlighting',
		'comment_shortcuts',
		'admin_color',
		'use_ssl',
		'show_admin_bar_front',
		'locale',
		'dismissed_wp_pointers',
		'default_password_nag',
		'primary_blog',
		'source_domain',
		'show_welcome_panel',
	];

	/**
	 * Export sections in screen order: label, live (false: declared ahead of its writer), id_keyed (rows hold post, term,
	 * attachment, order or form ids, so the import's site-address gate applies), extensible (extension entries may use it).
	 */
	public const EXPORT_SECTIONS = [
		'settings'     => [
			'label'      => 'Settings',
			'live'       => true,
			'id_keyed'   => false,
			'extensible' => false,
		],
		'roles'        => [
			'label'      => 'Roles & Capabilities',
			'live'       => true,
			'id_keyed'   => false,
			'extensible' => false,
		],
		'languages'    => [
			'label'      => 'Languages',
			'live'       => true,
			'id_keyed'   => false,
			'extensible' => false,
		],
		'translations' => [
			'label'      => 'Translation Links',
			'live'       => true,
			'id_keyed'   => true,
			'extensible' => false,
		],
		'strings'      => [
			'label'      => 'String Translations',
			'live'       => true,
			'id_keyed'   => false,
			'extensible' => false,
		],
		'slugs'        => [
			'label'      => 'Slug Translations',
			'live'       => true,
			'id_keyed'   => true,
			'extensible' => false,
		],
		'hashes'       => [
			'label'      => 'Content Hashes',
			'live'       => true,
			'id_keyed'   => true,
			'extensible' => false,
		],
		'media'        => [
			'label'      => 'Media',
			'live'       => true,
			'id_keyed'   => true,
			'extensible' => false,
		],
		'menus'        => [
			'label'      => 'Menus',
			'live'       => true,
			'id_keyed'   => true,
			'extensible' => false,
		],
		'item_flags'   => [
			'label'      => 'Item flags',
			'live'       => true,
			'id_keyed'   => true,
			'extensible' => false,
		],
		'addon_data'   => [
			'label'      => 'Add-on data',
			'live'       => true,
			'id_keyed'   => true,
			'extensible' => true,
		],
		'automation'   => [
			'label'      => 'Automation Changes',
			'live'       => true,
			'id_keyed'   => true,
			'extensible' => false,
		],
	];

	/**
	 * Row lists of options and meta in the envelope's `data`, next to `data.<table>`, whatever the section: kind => list.
	 * Option rows `{ name, value }`; meta rows `{ object_id, meta_key, meta_value, _fp }` (`_fp`: the object's fingerprint).
	 * An importer skips a row list it does not know.
	 */
	public const ROW_LISTS = [
		'option'     => 'options',
		'post_meta'  => 'post_meta',
		'term_meta'  => 'term_meta',
		'order_meta' => 'order_meta',
	];

	/**
	 * Exported entries under their own top-level envelope key (DataExporter::RESERVED_SECTION_KEYS): entry id => key.
	 * `roles` is the role snapshot: caps_version, the Translator role's caps, the cap roles' perflocale_* grants.
	 */
	public const ENVELOPE_KEYS = [
		'option:perflocale_settings'        => 'settings',
		'option:perflocale_addon_settings'  => 'addon_settings',
		'option:perflocale_disabled_addons' => 'disabled_addons',
		'option:perflocale_caps_version'    => 'roles',
		'option:{prefix}user_roles'         => 'roles',
	];

	/**
	 * The plugin's tables by short name (no `{prefix}perflocale_`): import order, sections, columns, keys and import rules.
	 *
	 * Row fields: docs-ai/11-code-rationale.md, "DataRegistry: table rows".
	 */
	public const TABLES = [
		'languages'            => [
			'import_order' => 1,
			'sections'     => [
				'languages' => null,
			],
			'columns'      => [
				'id'             => 'pk',
				'slug'           => 'natural_key',
				'locale'         => 'natural_key',
				'name'           => 'user',
				'native_name'    => 'user',
				'flag'           => 'user',
				'is_default'     => 'user',
				'is_active'      => 'user',
				'sort_order'     => 'user',
				'date_format'    => 'user',
				'time_format'    => 'user',
				'text_direction' => 'user',
			],
			'unique'       => [ [ 'id' ], [ 'slug' ], [ 'locale' ] ],
			'natural_key'  => [ 'slug' ],
			'merge'        => 'natural_key',
			'replace'      => 'wipe_and_insert',
			'compare'      => [],
		],
		'translation_groups'   => [
			'import_order' => 2,
			'sections'     => [
				'translations' => null,
				'strings'      => 'string',
			],
			'columns'      => [
				'id'         => 'pk',
				'type'       => 'user',
				'created_at' => 'timestamp',
			],
			'unique'       => [ [ 'id' ] ],
			'natural_key'  => [ '@members' ],
			'merge'        => 'fk_map',
			'replace'      => 'wipe_and_insert',
			'compare'      => [
				'created_at' => 'ignore',
			],
		],
		'translation_links'    => [
			'import_order' => 5,
			'sections'     => [
				'translations' => null,
				'strings'      => 'string',
			],
			'columns'      => [
				'id'          => 'pk',
				'group_id'    => 'fk:translation_groups',
				'object_id'   => 'object_ref:type',
				'language_id' => 'fk:languages',
				'type'        => 'user',
				'status'      => 'user',
				'source'      => 'user',
				'created_at'  => 'timestamp',
				'updated_at'  => 'timestamp',
			],
			'unique'       => [ [ 'id' ], [ 'group_id', 'language_id' ], [ 'type', 'object_id', 'language_id' ] ],
			'natural_key'  => [ 'type', 'object_id', 'language_id' ],
			'merge'        => 'skip_on_unique',
			'replace'      => 'wipe_and_insert',
			'compare'      => [],
		],
		'strings'              => [
			'import_order' => 3,
			'sections'     => [
				'strings' => null,
			],
			'columns'      => [
				'id'            => 'pk',
				'domain'        => 'user',
				'context'       => 'user',
				'original'      => 'user',
				'original_hash' => 'natural_key',
				'group_id'      => 'fk:translation_groups',
				'file_path'     => 'derived',
				'line_number'   => 'derived',
				'created_at'    => 'timestamp',
				'last_seen_at'  => 'timestamp',
			],
			'unique'       => [ [ 'id' ], [ 'original_hash' ] ],
			'natural_key'  => [ 'original_hash' ],
			'merge'        => 'natural_key',
			'replace'      => 'wipe_and_insert',
			'compare'      => [],
		],
		'string_translations'  => [
			'import_order' => 4,
			'sections'     => [
				'strings' => null,
			],
			'columns'      => [
				'string_id'   => 'fk:strings',
				'language_id' => 'fk:languages',
				'translation' => 'user',
				'extra_forms' => 'user',
				'updated_at'  => 'timestamp',
			],
			'unique'       => [ [ 'string_id', 'language_id' ] ],
			'natural_key'  => [ 'string_id', 'language_id' ],
			'merge'        => 'skip_on_unique',
			'replace'      => 'wipe_and_insert',
			'compare'      => [],
		],
		'slug_translations'    => [
			'import_order' => 6,
			'sections'     => [
				'slugs' => null,
			],
			'columns'      => [
				'id'             => 'pk',
				'object_type'    => 'user',
				'object_subtype' => 'user',
				'object_id'      => 'object_ref:object_type',
				'language_id'    => 'fk:languages',
				'slug'           => 'user',
			],
			'unique'       => [ [ 'id' ], [ 'object_type', 'object_id', 'language_id' ], [ 'language_id', 'object_type', 'object_subtype', 'slug' ] ],
			'natural_key'  => [ 'object_type', 'object_subtype', 'object_id', 'language_id' ],
			'merge'        => 'skip_on_unique',
			'replace'      => 'wipe_and_insert',
			'compare'      => [],
		],
		'content_hashes'       => [
			'import_order' => 7,
			'sections'     => [
				'hashes' => null,
			],
			'columns'      => [
				'id'           => 'pk',
				'object_id'    => 'object_ref:object_type',
				'object_type'  => 'user',
				'content_hash' => 'derived',
				'updated_at'   => 'timestamp',
			],
			'unique'       => [ [ 'id' ], [ 'object_type', 'object_id' ] ],
			'natural_key'  => [ 'object_type', 'object_id' ],
			'merge'        => 'skip_on_unique',
			'replace'      => 'wipe_and_insert',
			'compare'      => [],
		],
		'jobs'                 => [
			'import_order' => null,
			'sections'     => [],
			'columns'      => [
				'id'           => 'pk',
				'uuid'         => 'state',
				'type'         => 'state',
				'hook'         => 'state',
				'engine'       => 'state',
				'status'       => 'state',
				'progress'     => 'state',
				'total'        => 'state',
				'processed'    => 'state',
				'attempts'     => 'state',
				'created_by'   => 'state',
				'blog_id'      => 'state',
				'version'      => 'state',
				'created_at'   => 'timestamp',
				'started_at'   => 'timestamp',
				'completed_at' => 'timestamp',
				'updated_at'   => 'timestamp',
				'args'         => 'state',
				'result'       => 'state',
				'error'        => 'state',
				'log'          => 'state',
			],
			'unique'       => [ [ 'id' ], [ 'uuid' ] ],
			'natural_key'  => [ 'uuid' ],
			'merge'        => null,
			'replace'      => null,
			'compare'      => [],
		],
		'migration_source_map' => [
			'import_order' => null,
			'sections'     => [],
			'columns'      => [
				'id'             => 'pk',
				'migration_type' => 'state',
				'source_key'     => 'state',
				'group_id'       => 'fk:translation_groups',
				'created_at'     => 'timestamp',
			],
			'unique'       => [ [ 'id' ], [ 'migration_type', 'source_key' ] ],
			'natural_key'  => [ 'migration_type', 'source_key' ],
			'merge'        => null,
			'replace'      => null,
			'compare'      => [],
		],
		'pending_changes'      => [
			'import_order' => 8,
			'sections'     => [
				'automation' => null,
			],
			'columns'      => [
				'id'              => 'pk',
				'area'            => 'user',
				'object_type'     => 'user',
				'object_id'       => 'object_ref:object_type',
				'source_id'       => 'state',
				'language_id'     => 'fk:languages',
				'origin'          => 'user',
				'trigger_name'    => 'user',
				'job_id'          => 'state',
				'user_id'         => 'user',
				'actor'           => 'user',
				'decision'        => 'user',
				'reason'          => 'user',
				'status'          => 'user',
				'payload'         => 'user',
				'summary'         => 'user',
				'base_hash'       => 'derived',
				'result_hash'     => 'derived',
				'result_status'   => 'user',
				'result_modified' => 'timestamp',
				'previous'        => 'user',
				'created_at'      => 'timestamp',
				'decided_at'      => 'timestamp',
				'decided_by'      => 'user',
			],
			'unique'       => [ [ 'id' ] ],
			'natural_key'  => [ 'id' ],
			'merge'        => 'skip',
			'replace'      => 'wipe_and_insert',
			'compare'      => [
				'payload'     => 'ignore',
				'previous'    => 'ignore',
				'result_hash' => 'ignore',
			],
		],
		'resync_base'          => [
			'import_order' => null,
			'sections'     => [],
			'columns'      => [
				'id'           => 'pk',
				'source_id'    => 'state',
				'source_hash'  => 'state',
				'fields_hash'  => 'state',
				'origin'       => 'state',
				'revision_id'  => 'state',
				'title'        => 'state',
				'content'      => 'state',
				'excerpt'      => 'state',
				'fields'       => 'state',
				'created_at'   => 'timestamp',
				'last_used_at' => 'timestamp',
				'object_type'  => 'state',
			],
			'unique'       => [ [ 'id' ], [ 'source_id', 'source_hash', 'fields_hash', 'object_type' ] ],
			'natural_key'  => [ 'source_id', 'source_hash', 'fields_hash', 'object_type' ],
			'merge'        => null,
			'replace'      => null,
			'compare'      => [],
		],
		'resync_state'         => [
			'import_order' => null,
			'sections'     => [],
			'columns'      => [
				'id'                      => 'pk',
				'translation_id'          => 'state',
				'source_id'               => 'state',
				'language_id'             => 'state',
				'base_id'                 => 'state',
				'prev_base_id'            => 'state',
				'source_hash'             => 'state',
				'fields_hash'             => 'state',
				'translation_hash'        => 'state',
				'translation_fields_hash' => 'state',
				'how'                     => 'state',
				'base_quality'            => 'state',
				'complete'                => 'state',
				'fields_owned'            => 'state',
				'fields_unknown'          => 'state',
				'block_map'               => 'state',
				'intent'                  => 'state',
				'intent_at'               => 'timestamp',
				'synced_at'               => 'timestamp',
				'object_type'             => 'state',
			],
			'unique'       => [ [ 'id' ], [ 'translation_id', 'object_type' ] ],
			'natural_key'  => [ 'translation_id', 'object_type' ],
			'merge'        => null,
			'replace'      => null,
			'compare'      => [],
		],
	];

	/**
	 * Every key of `perflocale_settings` (Settings::DEFAULTS) => its class.
	 */
	public const SETTINGS = [
		'url_mode'                       => 'portable',
		'url_prefix_type'                => 'portable',
		'hide_default_prefix'            => 'portable',
		'language_domains'               => 'site_specific',
		'language_detection_order'       => 'portable',
		'cookie_lifetime'                => 'portable',
		'disable_language_cookie'        => 'portable',
		'redirect_browser_lang'          => 'portable',
		'redirect_geo_enabled'           => 'portable',
		'redirect_edge_hint_enabled'     => 'portable',
		'redirect_priority_order'        => 'portable',
		'geo_provider'                   => 'portable',
		'geo_country_map'                => 'portable',
		'geo_cache_hours'                => 'portable',
		'geo_database_path'              => 'server_specific',
		'missing_translation_action'     => 'portable',
		'language_fallbacks'             => 'portable',
		'excluded_paths'                 => 'portable',
		'translatable_post_types'        => 'portable',
		'translatable_taxonomies'        => 'portable',
		'translatable_meta_keys'         => 'portable',
		'default_translation_status'     => 'portable',
		'auto_create_stubs'              => 'portable',
		'abilities_enabled'              => 'portable',
		'abilities_write_enabled'        => 'portable',
		'sync_fields'                    => 'portable',
		'sync_term_hierarchy'            => 'portable',
		'translate_slugs'                => 'portable',
		'content_link_mapping'           => 'portable',
		'resync_enabled'                 => 'portable',
		'resync_excluded'                => 'portable',
		'resync_changed_parts'           => 'portable',
		'resync_match_threshold'         => 'portable',
		'resync_keep_exceptions'         => 'portable',
		'resync_person_blocks'           => 'portable',
		'mt_enabled'                     => 'portable',
		'mt_provider'                    => 'portable',
		'mt_deepl_api_key'               => 'secret',
		'mt_deepl_formality'             => 'portable',
		'mt_google_api_key'              => 'secret',
		'mt_microsoft_api_key'           => 'secret',
		'mt_microsoft_region'            => 'site_specific',
		'mt_microsoft_endpoint'          => 'site_specific',
		'mt_libre_url'                   => 'site_specific',
		'mt_libre_api_key'               => 'secret',
		'mt_agency_url'                  => 'site_specific',
		'mt_agency_api_key'              => 'secret',
		'mt_agency_batch'                => 'site_specific',
		'mt_agency_max_chars'            => 'site_specific',
		'mt_address_auth'                => 'secret',
		'mt_auto_translate_on_publish'   => 'portable',
		'mt_auto_translate_languages'    => 'portable',
		'mt_auto_translate_on_create'    => 'portable',
		'mt_monthly_char_limit'          => 'portable',
		'mt_deepl_chars_per_minute'      => 'portable',
		'mt_google_chars_per_minute'     => 'portable',
		'mt_microsoft_chars_per_minute'  => 'portable',
		'mt_libre_chars_per_minute'      => 'portable',
		'mt_agency_chars_per_minute'     => 'portable',
		'mt_bulk_strings_enabled'        => 'portable',
		'mt_enforce_cap_on_bulk'         => 'portable',
		'mt_meta_seo'                    => 'portable',
		'mt_meta_seo_keywords'           => 'portable',
		'mt_meta_custom_fields'          => 'portable',
		'mt_context_mode'                => 'portable',
		'mt_context_neighbours'          => 'portable',
		'mt_context_previous'            => 'portable',
		'mt_context_max_chars'           => 'portable',
		'seo_hreflang_enabled'           => 'portable',
		'seo_hreflang_placement'         => 'portable',
		'seo_x_default'                  => 'portable',
		'seo_hreflang_include_fallbacks' => 'portable',
		'seo_sitemap_enabled'            => 'portable',
		'seo_og_locale'                  => 'portable',
		'switcher_template'              => 'portable',
		'switcher_menu_locations'        => 'portable',
		'switcher_display'               => 'portable',
		'switcher_layout'                => 'portable',
		'switcher_name_format'           => 'portable',
		'switcher_class'                 => 'portable',
		'switcher_flag_style'            => 'portable',
		'switcher_show_untranslated'     => 'portable',
		'switcher_hide_current'          => 'portable',
		'switcher_untranslated_link'     => 'portable',
		'switcher_arrow_style'           => 'portable',
		'switcher_trigger_format'        => 'portable',
		'admin_bar_switcher'             => 'portable',
		'switcher_auto_insert'           => 'portable',
		'wc_email_translation'           => 'portable',
		'wc_sync_stock'                  => 'portable',
		'wc_sync_prices'                 => 'portable',
		'wc_sync_catalog_terms'          => 'portable',
		'wc_currency_per_lang'           => 'portable',
		'wc_currencies'                  => 'portable',
		'wc_exchange_rate_auto'          => 'portable',
		'wc_exchange_rate_provider'      => 'portable',
		'wc_exchange_rate_interval'      => 'portable',
		'delete_data_on_uninstall'       => 'site_specific',
		'string_translation_mode'        => 'portable',
		'background_processing'          => 'portable',
		'background_engine'              => 'portable',
		'background_thresholds'          => 'portable',
		'background_paused'              => 'site_specific',
		'edge_integration_enabled'       => 'portable',
		'cdn_cache_tags_enabled'         => 'portable',
		'seo_schema_enrichment_enabled'  => 'portable',
		'content_language_header'        => 'portable',
		'fallback_nosnippet'             => 'portable',
		'prerender_on_hover'             => 'portable',
		'view_transitions_enabled'       => 'portable',
		'dashboard_widget_enabled'       => 'portable',
		'schema_version'                 => 'state',
	];

	/**
	 * Every stored item, entry id => entry (shape: docs-ai/11-code-rationale.md, "DataRegistry: entry shape").
	 */
	public const ENTRIES = [
		'table:languages'                                  => [
			'kind'         => 'table',
			'name'         => 'languages',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'languages',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'natural_key',
				'replace' => 'wipe_and_insert',
				'ids'     => 'fk_map',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F1',
			'since'        => '1.0.0',
			'note'         => 'Merge never sets a second default language (I-1).',
		],
		'table:translation_groups'                         => [
			'kind'         => 'table',
			'name'         => 'translation_groups',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'translations',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'natural_key',
				'replace' => 'wipe_and_insert',
				'ids'     => 'fk_map',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F4',
			'since'        => '1.0.0',
			'note'         => 'Also carried by the strings section, scoped to type string.',
		],
		'table:translation_links'                          => [
			'kind'         => 'table',
			'name'         => 'translation_links',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'translations',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'natural_key',
				'replace' => 'wipe_and_insert',
				'ids'     => 'same_site',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F4',
			'since'        => '1.0.0',
		],
		'table:strings'                                    => [
			'kind'         => 'table',
			'name'         => 'strings',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'strings',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'natural_key',
				'replace' => 'wipe_and_insert',
				'ids'     => 'fk_map',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F7',
			'since'        => '1.0.0',
		],
		'table:string_translations'                        => [
			'kind'         => 'table',
			'name'         => 'string_translations',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'strings',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'natural_key',
				'replace' => 'wipe_and_insert',
				'ids'     => 'fk_map',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F7',
			'since'        => '1.0.0',
		],
		'table:slug_translations'                          => [
			'kind'         => 'table',
			'name'         => 'slug_translations',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'slugs',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'natural_key',
				'replace' => 'wipe_and_insert',
				'ids'     => 'same_site',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F4',
			'since'        => '1.0.0',
		],
		'table:content_hashes'                             => [
			'kind'         => 'table',
			'name'         => 'content_hashes',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => 'hashes',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'natural_key',
				'replace' => 'wipe_and_insert',
				'ids'     => 'same_site',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F4',
			'since'        => '1.0.0',
		],
		'table:jobs'                                       => [
			'kind'         => 'table',
			'name'         => 'jobs',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F12',
			'since'        => '1.0.0',
		],
		'table:migration_source_map'                       => [
			'kind'         => 'table',
			'name'         => 'migration_source_map',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F12m',
			'since'        => '1.0.0',
			'note'         => 'A Replace of translations must cascade to it (I-9).',
		],
		'table:pending_changes'                            => [
			'kind'         => 'table',
			'name'         => 'pending_changes',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'automation',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'wipe_and_insert',
				'ids'     => 'same_site',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F41',
			'since'        => '1.0.8',
			'note'         => 'Merge skips it; a Replace restores decided rows without payload and previous, so they cannot be undone.',
		],
		'table:resync_base'                                => [
			'kind'         => 'table',
			'name'         => 'resync_base',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F41',
			'since'        => '1.0.8',
			'note'         => 'Source states translations were synced to (copies of post content keyed by post ids), never exported.',
		],
		'table:resync_state'                               => [
			'kind'         => 'table',
			'name'         => 'resync_state',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F41',
			'since'        => '1.0.8',
			'note'         => 'Per translation post: the base it was synced to; keyed by post ids, never exported.',
		],
		'option:perflocale_settings'                       => [
			'kind'         => 'option',
			'name'         => 'perflocale_settings',
			'owner'        => 'core',
			'class'        => 'CONFIG',
			'export'       => 'settings',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'apply_config',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'last',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F2',
			'since'        => '1.0.0',
			'note'         => 'Secrets removed on export, kept from the target on import; per-key classes in SETTINGS.',
		],
		'option:perflocale_addon_settings'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_addon_settings',
			'owner'        => 'core',
			'class'        => 'CONFIG',
			'export'       => 'settings',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'apply_config',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F3',
			'since'        => '1.0.0',
			'note'         => 'Password fields removed on export, kept from the target on import.',
		],
		'option:perflocale_disabled_addons'                => [
			'kind'         => 'option',
			'name'         => 'perflocale_disabled_addons',
			'owner'        => 'core',
			'class'        => 'CONFIG',
			'export'       => 'settings',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'apply_config',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F3',
			'since'        => '1.0.0',
		],
		'option:perflocale_caps_version'                   => [
			'kind'         => 'option',
			'name'         => 'perflocale_caps_version',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => 'roles',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'apply_config',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.0',
			'note'         => 'Kept on deactivation and on a keep-data uninstall with the Editor and Administrator capabilities, so a reinstall grants nothing again; a delete-data uninstall deletes both and a reinstall installs them afresh.',
		],
		'option:perflocale_translator_caps'                => [
			'kind'         => 'option',
			'name'         => 'perflocale_translator_caps',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => 'roles',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'overwrite',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.0',
		],
		'option:perflocale_shop_manager_caps'              => [
			'kind'         => 'option',
			'name'         => 'perflocale_shop_manager_caps',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => 'roles',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'overwrite',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F4',
			'since'        => '1.0.0',
		],
		'option:perflocale_translator_role_snapshot'       => [
			'kind'         => 'option',
			'name'         => 'perflocale_translator_role_snapshot',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written by a keep-data uninstall, removed by the next activation',
			'since'        => '1.0.8',
			'note'         => 'The Translator role (name, capabilities) a keep-data uninstall removed; the next activation recreates it from this once. Never exported, so an import cannot widen the role.',
		],
		'option:perflocale_slug_redirects'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_slug_redirects',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'languages',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'union_keys',
				'replace' => 'overwrite',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F1',
			'since'        => '1.0.0',
		],
		'option:perflocale_url_bases'                      => [
			'kind'         => 'option',
			'name'         => 'perflocale_url_bases',
			'owner'        => 'core',
			'class'        => 'CONFIG',
			'export'       => 'settings',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'overwrite',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F19',
			'since'        => '1.0.8',
			'note'         => 'URL bases values, switches, the old bases the compile keeps (reg, shop-derived hist) and pending "Forget old URLs" keys (forget); keyed by language slug, never moved by a slug change (refused while either slug has data); a deleted language\'s entries are released inside the delete\'s transaction (LanguageWrites::delete()), or the delete rolls back; a pre-release `ren` key is dropped by the next write. Configuration: a merge never applies it; Replace overwrites (ExportItems::urlbases_import_option(), only slugs that are languages here) and sets the pending forget list, so the compile carries none of this site\'s old bases forward.',
		],
		'option:perflocale_url_bases_map'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_url_bases_map',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F19',
			'since'        => '1.0.8',
			'note'         => 'Compiled from perflocale_url_bases; rebuilt by the compile that ends an import; a deleted language\'s entries are removed inside the delete\'s transaction (Publication::release_slugs()).',
		],
		'option:perflocale_url_bases_dirty'                => [
			'kind'         => 'option',
			'name'         => 'perflocale_url_bases_dirty',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F19',
			'since'        => '1.0.8',
			'note'         => 'Autoloaded, like perflocale_url_bases_checked, and only while URL bases are in use (a map, or the switch on): with the map it is the no-query test that registers the compile triggers. Deleted with the checked row only when URL bases are switched off (values row off or absent, no map; Publication::retire_unused()) and on uninstall (data deletion on); deactivation takes it out of autoload.',
		],
		'option:perflocale_url_bases_none'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_url_bases_none',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:written only on a blog with no URL bases; the lane configures them first (F19)',
			'since'        => '1.0.8',
			'note'         => 'Autoloaded marker a 1.0.8 RC wrote on a blog with neither perflocale_url_bases nor a map; no longer written (no trigger runs on such a blog). Still honoured and deleted by any write of either, by deactivation and by Publication::retire_unused().',
		],
		'option:perflocale_url_bases_checked'              => [
			'kind'         => 'option',
			'name'         => 'perflocale_url_bases_checked',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F20',
			'since'        => '1.0.8',
		],
		'option:perflocale_webhooks'                       => [
			'kind'         => 'option',
			'name'         => 'perflocale_webhooks',
			'owner'        => 'core',
			'class'        => 'CONFIG',
			'export'       => 'settings',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'apply_config',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F11',
			'since'        => '1.0.0',
			'note'         => 'Each secret removed on export; an empty list is not exported. Replace adds and updates by url, keeps the target\'s other webhooks and its secrets. Autoloaded only while empty.',
		],
		'option:perflocale_gf_translations_{id}'           => [
			'kind'         => 'option',
			'name'         => 'perflocale_gf_translations_{id}',
			'owner'        => 'addon:gravity-forms',
			'class'        => 'USER',
			'export'       => 'addon_data',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'gf_form',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F15',
			'since'        => '1.0.0',
		],
		'option:perflocale_webhook_queue'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_webhook_queue',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:WP-Cron engine only: deliveries are coalesced here only when the background engine is not Action Scheduler',
			'since'        => '1.0.0',
		],
		'option:perflocale_web_limit_refused'              => [
			'kind'         => 'option',
			'name'         => 'perflocale_web_limit_refused',
			'owner'        => 'core',
			'class'        => 'DIAG',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only when a migration, import, export or scan is refused on a host with a short request limit',
			'since'        => '1.0.7.4',
		],
		'option:perflocale_webhook_failures'               => [
			'kind'         => 'option',
			'name'         => 'perflocale_webhook_failures',
			'owner'        => 'core',
			'class'        => 'DIAG',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F11',
			'since'        => '1.0.0',
		],
		'option:perflocale_exchange_rates'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_exchange_rates',
			'owner'        => 'wc',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F17',
			'since'        => '1.0.0',
			'note'         => 'Re-synced from the provider; manual rates travel in the settings.',
		],
		'option:perflocale_exchange_rates_last_sync'       => [
			'kind'         => 'option',
			'name'         => 'perflocale_exchange_rates_last_sync',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F17',
			'since'        => '1.0.0',
		],
		'option:perflocale_exchange_rate_last_error'       => [
			'kind'         => 'option',
			'name'         => 'perflocale_exchange_rate_last_error',
			'owner'        => 'wc',
			'class'        => 'DIAG',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F17',
			'since'        => '1.0.0',
		],
		'option:perflocale_migration_state'                => [
			'kind'         => 'option',
			'name'         => 'perflocale_migration_state',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F12m',
			'since'        => '1.0.0',
		],
		'option:perflocale_trp_import_post_checkpoint'     => [
			'kind'         => 'option',
			'name'         => 'perflocale_trp_import_post_checkpoint',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs TranslatePress source data',
			'since'        => '1.0.0',
		],
		'option:perflocale_trp_import_post_checkpoint_fp'  => [
			'kind'         => 'option',
			'name'         => 'perflocale_trp_import_post_checkpoint_fp',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs TranslatePress source data',
			'since'        => '1.0.0',
		],
		'option:perflocale_bricks_conditions_cleanup'      => [
			'kind'         => 'option',
			'name'         => 'perflocale_bricks_conditions_cleanup',
			'owner'        => 'addon:bricks',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs Bricks',
			'since'        => '1.0.8.1',
			'note'         => 'State of the one-time background removal of copied display conditions from translated Bricks templates (next:/failed: cursor, done:). The update from before 1.0.8.1 stores next:0 on a site with Bricks templates (UpgradeRunner task bricks_owed), loaded add-on or not; its daily jobs GC queues it.',
		],
		'option:perflocale_bricks_conditions_cleared'      => [
			'kind'         => 'option',
			'name'         => 'perflocale_bricks_conditions_cleared',
			'owner'        => 'addon:bricks',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs Bricks',
			'since'        => '1.0.8.1',
			'note'         => 'Templates that removal cleared, with the removed conditions (up to 4 KB each), shown in Site Health; capped at 200 entries.',
		],
		'option:perflocale_aioseo_text_backfill'           => [
			'kind'         => 'option',
			'name'         => 'perflocale_aioseo_text_backfill',
			'owner'        => 'addon:aioseo',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs All in One SEO',
			'since'        => '1.0.8.3',
			'note'         => 'State of the one-time fill of AIOSEO rows. Not exported (an imported site runs its own), no copy or sync (a site option), deleted on uninstall with the data.',
		],
		'option:perflocale_template_refs_backfill'         => [
			'kind'         => 'option',
			'name'         => 'perflocale_template_refs_backfill',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F12b',
			'since'        => '1.0.7.3',
		],
		'option:perflocale_template_refs_outbox'           => [
			'kind'         => 'option',
			'name'         => 'perflocale_template_refs_outbox',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only when a template reference task cannot finish',
			'since'        => '1.0.8.1',
			'note'         => 'Not exported: per-site work state (tasks name this site\'s post ids), retried from admin_init.',
		],
		'option:perflocale_template_refs_outbox_next'      => [
			'kind'         => 'option',
			'name'         => 'perflocale_template_refs_outbox_next',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written by the first administrator admin view; no lane step reads it back',
			'since'        => '1.0.8.1',
			'note'         => 'Not exported: when the outbox may next hold a due task (autoloaded, a few bytes); written on the first admin view of an administrator.',
		],
		'option:perflocale_sqlite_string_groups_repaired'  => [
			'kind'         => 'option',
			'name'         => 'perflocale_sqlite_string_groups_repaired',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:SQLite only, produced in the SQLite lane',
			'since'        => '1.0.7.3',
			'note'         => 'Deleted on a full-data uninstall from 1.0.7.3 (F-1).',
		],
		'option:perflocale_sqlite_string_groups_repair'    => [
			'kind'         => 'option',
			'name'         => 'perflocale_sqlite_string_groups_repair',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:SQLite only, produced in the SQLite lane',
			'since'        => '1.0.7.3',
			'note'         => 'Phase, cursor and counts of an unfinished SQLite string-group repair; deleted when the repair finishes. Kept on deactivation so the repair resumes.',
		],
		'option:perflocale_sqlite_string_groups_repair_job' => [
			'kind'         => 'option',
			'name'         => 'perflocale_sqlite_string_groups_repair_job',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:SQLite only, produced in the SQLite lane',
			'since'        => '1.0.7.3',
			'note'         => 'Dispatch state of the SQLite string-group repair job (claim, queued job id, failed, canceled, done); done once the repair finishes. After reactivation a job that is gone is queued again from an admin view within 10 minutes.',
		],
		'option:perflocale_str_ident'                      => [
			'kind'         => 'option',
			'name'         => 'perflocale_str_ident',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F40',
			'since'        => '1.0.8',
			'note'         => 'STR-09 switch-over state (phase, max_id, checked_id, unverified_n, held_n), about 100 bytes; autoload off while bridging, on at done. Site-local derived state, not exported (E3 waiver, design v2 s4); a Replace import that clears the strings table sets the done state of a new site; the daily check sends a done site back to rows for an other-form row (Z5: a 1.0.7.5 bar context after a return, a 1.0.8 pre-release "\\x04" row). Kept on deactivation so the runner resumes.',
		],
		'option:perflocale_str_ident_ids'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_str_ident_ids',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F40',
			'since'        => '1.0.8',
			'note'         => 'STR-09 id lists (unverified, held; up to 50 each) for Site Health and the CLI, autoload off (C4); not exported; deleted by a Replace import that clears the strings table.',
		],
		'option:perflocale_strings_last_full_scan'         => [
			'kind'         => 'option',
			'name'         => 'perflocale_strings_last_full_scan',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F7',
			'since'        => '1.0.0',
			'note'         => 'Array {at, sources, excluded}: the time of the last complete Scan all, the stored paths of the targets it read in full and the folders it skipped; the strings GC deletes only from those sources, outside those folders. An int (older versions) sweeps nothing.',
		],
		'option:perflocale_gc_protected_domains'           => [
			'kind'         => 'option',
			'name'         => 'perflocale_gc_protected_domains',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F7',
			'since'        => '1.0.0',
		],
		'option:perflocale_scope_removals_{md5}'           => [
			'kind'         => 'option',
			'name'         => 'perflocale_scope_removals_{md5}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:no caller writes it in this tree yet (the string-scope sync is not wired)',
			'since'        => '1.0.8',
			'note'         => 'String-scope removals deferred to the global_fields_sync job, one option per scope (StringRepository::pending_removals_option()).',
		],
		'option:perflocale_string_tables_engine'           => [
			'kind'         => 'option',
			'name'         => 'perflocale_string_tables_engine',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy, only deleted',
			'since'        => '1.0.8',
			'note'         => 'Written by earlier builds (the string tables\' engine check, StringRepository::ENGINE_OPTION); only deleted.',
		],
		'option:perflocale_resync_run_{token}'             => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_run_{token}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F44',
			'since'        => '1.0.8',
			'note'         => 'A running Content ReSync job: its cursor and per-pair start counts, one option per job id.',
		],
		'option:perflocale_resync_run_{token}.mt'          => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_run_{token}.mt',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written when a background run with an approved character total is enqueued; housekeeping deletes it once its job is complete or gone',
			'since'        => '1.0.8.3',
			'note'         => 'Characters a Content ReSync job charged against its approved total ("<spent>.<op>", compare-and-set), one option per job id; kept while the job can be retried.',
		],
		'option:perflocale_pd_export_{user}'               => [
			'kind'         => 'option',
			'name'         => 'perflocale_pd_export_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only while Tools > Export Personal Data runs for a user with more than 200 automation changes; its last page deletes it',
			'since'        => '1.0.8',
			'note'         => 'The personal-data export\'s cursor for one user: the page, the last change id it listed and when (PersonalData::CURSOR_PREFIX); older than an hour or missing, a page reads by offset. Deleted with the user (PersonalData::forget_user()).',
		],
		'option:perflocale_resync_kept_{md5}'              => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_kept_{md5}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F45',
			'since'        => '1.0.8',
			'note'         => 'Index row of one MT checkpoint (<expiry>|<chunks>|<key>); a full-data uninstall deletes the listed transients by name first (SiteCleanup::forget_resync_checkpoints()).',
		],
		'option:perflocale_resync_pending_pass'            => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_pending_pass',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F49',
			'since'        => '1.0.8',
			'note'         => 'The pending-changes pass of Content ReSync housekeeping in progress (SyncRecorder::PENDING_PASS_OPTION).',
		],
		'option:perflocale_import_generation'              => [
			'kind'         => 'option',
			'name'         => 'perflocale_import_generation',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F0',
			'since'        => '1.0.8',
			'note'         => 'Imports that took the lock (ImportLock::GENERATION_OPTION): odd while one runs (at least the time of its start or last heartbeat), even after; created at 0 where missing (activation, upgrade, first use), never reset; a Content ReSync or string scope write prepared before one refuses.',
		],
		'option:perflocale_resync_stale_after'             => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_stale_after',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only while stale ReSync intents are reconciled in steps',
			'since'        => '1.0.8',
			'note'         => 'Where the reconcile of stale ReSync intents goes on (SyncRecorder::STALE_AFTER_OPTION).',
		],
		'option:perflocale_resync_off_at'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_off_at',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F48',
			'since'        => '1.0.8',
			'note'         => 'When Content ReSync was last seen off and whether a run re-read the sources since (ResyncSwitch::OFF_OPTION).',
		],
		'option:perflocale_resync_unused'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_unused',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F48',
			'since'        => '1.0.8.3',
			'note'         => 'Proof that this blog holds no ReSync row a permanent post delete cleans up (Util\\ResyncUnused::OPTION); proven per site, so never imported.',
		],
		'option:perflocale_resync_start_failed'            => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_start_failed',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only when the switch-on run cannot be queued, fails or leaves pairs',
			'since'        => '1.0.8.1',
			'note'         => 'When Content ReSync starting points could not be queued, their run failed, or it ended with pairs left or unproven (int time, or {at, left, unproven}; Resync\\StartPoints::FAILED_OPTION); Site Health names it until a run is queued or takes every pair.',
		],
		'option:perflocale_resync_start_due'               => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_start_due',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only by the update of a site with Content ReSync on',
			'since'        => '1.0.8.3',
			'note'         => 'Set by the update when Content ReSync was on before its starting points were recorded (Resync\\StartPoints::DUE_OPTION, autoloaded): 1 not queued, wait:<time> left by the network pass to the site\'s hourly watchdog, run:<job id> on its way (that run\'s permission, as it has no user), open or unproven after its end; a run that takes every pair deletes it.',
		],
		'option:perflocale_resync_start_running'           => [
			'kind'         => 'option',
			'name'         => 'perflocale_resync_start_running',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written while a switch-on starting-points run is queued or running',
			'since'        => '1.0.8.3',
			'note'         => 'The job id of the starting-points run in flight (Resync\\StartNet::RUNNING_OPTION, autoloaded); while set, a source save records its own pairs first. The run\'s end deletes it (a continued run passes it on); a failed run keeps it for Retry and Site Health.',
		],
		'option:perflocale_automation_housekeeping'        => [
			'kind'         => 'option',
			'name'         => 'perflocale_automation_housekeeping',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F49',
			'since'        => '1.0.8',
			'note'         => 'Where the automation housekeeping\'s checks of old changes and ReSync records continue, and its same-day re-runs (Housekeeping::STATE_OPTION).',
		],
		'option:perflocale_l10n_manifest'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_l10n_manifest',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F7',
			'since'        => '1.0.0',
			'note'         => 'Autoloaded in files mode only; a string mode change sets the flag (CacheInvalidator).',
		],
		'option:perflocale_l10n_too_large'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_l10n_too_large',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F47',
			'since'        => '1.0.8',
			'note'         => 'Files mode: the language a regeneration is building, and the languages a run stopped inside (most likely out of memory) with their row count and memory_limit; skipped until either changes. Autoload off. This site\'s memory and data, not exported (an import onto another host would skip languages that may fit there).',
		],
		'option:perflocale_l10n_too_large_reset'           => [
			'kind'         => 'option',
			'name'         => 'perflocale_l10n_too_large_reset',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F47',
			'since'        => '1.0.8.2',
			'note'         => 'Files mode: time of the last import or migration; perflocale_l10n_too_large entries made at or before it are ignored, so each such language is built again once. Written in either string mode. Autoload off. This site\'s state, not exported.',
		],
		'option:perflocale_fallback_counts'                => [
			'kind'         => 'option',
			'name'         => 'perflocale_fallback_counts',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only by the Site Health untranslated content test, which no fixture step runs',
			'since'        => '1.0.8',
		],
		'option:perflocale_has_any_groups'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_has_any_groups',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F18',
			'since'        => '1.0.0',
		],
		'option:perflocale_has_any_slugs'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_has_any_slugs',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F18',
			'since'        => '1.0.0',
		],
		'option:perflocale_rewrites_verified'              => [
			'kind'         => 'option',
			'name'         => 'perflocale_rewrites_verified',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F18',
			'since'        => '1.0.0',
		],
		'option:perflocale_tables_exist'                   => [
			'kind'         => 'option',
			'name'         => 'perflocale_tables_exist',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F18',
			'since'        => '1.0.0',
		],
		'option:perflocale_db_version'                     => [
			'kind'         => 'option',
			'name'         => 'perflocale_db_version',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F0',
			'since'        => '1.0.0',
		],
		'option:perflocale_owned_names'                    => [
			'kind'         => 'option',
			'name'         => 'perflocale_owned_names',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'last',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F0',
			'since'        => '1.0.8',
			'note'         => 'Every name an installed version\'s uninstall deletes (SiteCleanup::record_owned_names(), activation and upgrade); a full uninstall deletes only these, then this row. Autoload off.',
		],
		'option:perflocale_version'                        => [
			'kind'         => 'option',
			'name'         => 'perflocale_version',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F0',
			'since'        => '1.0.0',
		],
		'option:perflocale_flush_rules'                    => [
			'kind'         => 'option',
			'name'         => 'perflocale_flush_rules',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F0',
			'since'        => '1.0.0',
			'note'         => 'Deleted on deactivation (Deactivator); set again when a rewrite flush is due.',
		],
		'option:perflocale_rules_repair'                   => [
			'kind'         => 'option',
			'name'         => 'perflocale_rules_repair',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F0',
			'since'        => '1.0.8.1',
			'note'         => 'Rules proof (md5 of the rule bytes, their base, why, attempt; Router\\RuleProof), not autoloaded; never cleared while active (proven is derived from the stored bytes); deleted on deactivation.',
		],
		'option:perflocale_active_engine'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_active_engine',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F0',
			'since'        => '1.0.0',
		],
		'option:perflocale_recurring_last_run'             => [
			'kind'         => 'option',
			'name'         => 'perflocale_recurring_last_run',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F0',
			'since'        => '1.0.0',
		],
		'option:perflocale_schedules_verified_at'          => [
			'kind'         => 'option',
			'name'         => 'perflocale_schedules_verified_at',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F0',
			'since'        => '1.0.0',
			'note'         => 'Deleted on deactivation (Deactivator), so the first admin load after reactivation re-checks the recurring events.',
		],
		'option:perflocale_addon_schema_versions'          => [
			'kind'         => 'option',
			'name'         => 'perflocale_addon_schema_versions',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F3',
			'since'        => '1.0.0',
		],
		'option:perflocale_addon_failures'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_addon_failures',
			'owner'        => 'core',
			'class'        => 'DIAG',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:only after an add-on fails to boot',
			'since'        => '1.0.0',
		],
		'option:perflocale_upgrade_state'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_upgrade_state',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:only after an upgrade step fails',
			'since'        => '1.0.7.5',
		],
		'option:perflocale_term_history_sweep'             => [
			'kind'         => 'option',
			'name'         => 'perflocale_term_history_sweep',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F22',
			'since'        => '1.0.8',
			'note'         => 'Cursor of the orphan term slug history sweep (slot, last term id); a lost or stale cursor only restarts the pass.',
		],
		'option:perflocale_addon_seeded'                   => [
			'kind'         => 'option',
			'name'         => 'perflocale_addon_seeded',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F0',
			'since'        => '1.0.7.5',
			'note'         => 'Add-ons whose default seeding check passed; rebuilt on the next boot, deleted by any add-on settings or disabled-list write.',
		],
		'option:perflocale_addon_migration_errors'         => [
			'kind'         => 'option',
			'name'         => 'perflocale_addon_migration_errors',
			'owner'        => 'core',
			'class'        => 'DIAG',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:only after an add-on migration fails',
			'since'        => '1.0.0',
		],
		'option:perflocale_breakers_index'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_breakers_index',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F11',
			'since'        => '1.0.0',
		],
		'option:perflocale_cgen__changes'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_cgen__changes',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F18',
			'since'        => '1.0.7.3',
			'note'         => 'Change counter of the cache generations.',
		],
		'option:perflocale_cgen__links'                    => [
			'kind'         => 'option',
			'name'         => 'perflocale_cgen__links',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:raised by any link write and read only by a cold eager-map build; no data of its own',
			'since'        => '1.0.8',
			'note'         => 'Link generation: a cold eager-map build publishes only if unchanged. Raw SQL, not autoloaded.',
		],
		'option:perflocale_cgen_{group}'                   => [
			'kind'         => 'option',
			'name'         => 'perflocale_cgen_{group}',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F18',
			'since'        => '1.0.0',
			'note'         => 'Written by raw SQL as well as the option API (F-6).',
		],
		'option:perflocale_eager_links_{type}'             => [
			'kind'         => 'option',
			'name'         => 'perflocale_eager_links_{type}',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F18',
			'since'        => '1.0.0',
			'note'         => 'Deleted on deactivation by the cache flush (CacheManager::flush_all()); rebuilt when next read.',
		],
		'option:perflocale_addon_manifest_{addon}'         => [
			'kind'         => 'option',
			'name'         => 'perflocale_addon_manifest_{addon}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:no bundled add-on implements HasUninstallTargets',
			'since'        => '1.0.0',
			'note'         => 'Read by the uninstall before the option sweep (purge_addons).',
		],
		'option:perflocale_mt_usage_{ym}'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_mt_usage_{ym}',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F10',
			'since'        => '1.0.0',
			'note'         => 'Monthly counter, "<spent>.<18-digit op>" (OpCounter; 1.0.8.1 reads the number). A value that is no counter is never rewritten: capped sends refuse and no-cap sends log that they were not counted, until the row is deleted, which starts the month at 0; a restore that starts the month at 0 is harmless.',
		],
		'option:perflocale_mt_net_usage_{ym}'              => [
			'kind'         => 'option',
			'name'         => 'perflocale_mt_net_usage_{ym}',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:multisite with a network-supplied MT key only (MtBudget)',
			'since'        => '1.0.8.1',
			'note'         => 'Network-wide monthly counter of a network-supplied MT key, in the main site\'s options table (MtBudget), "<spent>.<18-digit op>" as the site counter.',
		],
		'option:perflocale_job_lock_{token}'               => [
			'kind'         => 'option',
			'name'         => 'perflocale_job_lock_{token}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F10',
			'since'        => '1.0.0',
		],
		'option:perflocale_type_lock_{type}'               => [
			'kind'         => 'option',
			'name'         => 'perflocale_type_lock_{type}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F10',
			'since'        => '1.0.0',
		],
		'option:perflocale_link_lock_{id}'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_link_lock_{id}',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy, only deleted',
			'since'        => '1.0.0',
			'note'         => 'Written by earlier builds; link locks are perflocale_lock_{token} rows now. Only deleted.',
		],
		'option:perflocale_lock_{token}'                   => [
			'kind'         => 'option',
			'name'         => 'perflocale_lock_{token}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F4',
			'since'        => '1.0.0',
		],
		'option:perflocale_creating_{id}_{token}'          => [
			'kind'         => 'option',
			'name'         => 'perflocale_creating_{id}_{token}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F46',
			'since'        => '1.0.8',
		],
		'option:perflocale_stockset_{id}'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_stockset_{id}',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only while a stock alignment holds a copy group\'s locks and a stock SET\'s mirror is skipped',
			'since'        => '1.0.7.4',
			'note'         => 'StockSetMarker: a stock SET whose mirror a stock alignment\'s locks skipped; the alignment replays and clears it (the next alignment of the group clears one written after its last check).',
		],
		'option:_perflocale_stkx_{id}_{token}'             => [
			'kind'         => 'option',
			'name'         => '_perflocale_stkx_{id}_{token}',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F23',
			'since'        => '1.0.8',
			'note'         => 'StockChangeLock fence (D72): one row per stock change in flight without a slot, deleted after its mirror; a stock alignment deletes one whose liveness lock is gone, or without one after an hour.',
		],
		'option:_perflocale_stkgen'                        => [
			'kind'         => 'option',
			'name'         => '_perflocale_stkgen',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F23',
			'since'        => '1.0.8',
			'note'         => 'StockChangeLock fence generation (D72): a counter per blog, +1 per fence row; a stock alignment writes nothing once it moved since its first read.',
		],
		'option:_perflocale_stkalign'                      => [
			'kind'         => 'option',
			'name'         => '_perflocale_stkalign',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only by a stock alignment (Align), which the lifecycle lane does not run',
			'since'        => '1.0.8',
			'note'         => 'StockChangeLock alignment epoch: one row per blog, bumped by each group alignment while it holds the slots, then its reference and outcome; a stock change that a reconnect hid from the slots compares it with the epoch it read with its slot.',
		],
		'option:perflocale_stock_drift_flag'               => [
			'kind'         => 'option',
			'name'         => 'perflocale_stock_drift_flag',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F24',
			'since'        => '1.0.8',
			'note'         => 'Site Health flag (StockDriftFlag): count, last time and up to 20 copy ids of stock changes not mirrored or tax fields not copied, and up to 20 products whose own change missed a copy (a hash per field); not autoloaded; cleared by a Check stock without drift, an alignment of the copies or the save that copies the fields. Product ids of this site: an import would point at other products.',
		],
		'option:perflocale_import_uploads'                 => [
			'kind'         => 'option',
			'name'         => 'perflocale_import_uploads',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:held only while the import screen sends a file in pieces',
			'since'        => '1.0.7.3',
			'note'         => 'Uploads of import files in progress (ImportUpload quota): token => user, announced bytes, expiry. Dropped when the upload is imported, cancelled, fails, is cleaned up or expires.',
		],
		'option:perflocale_breaker_n_{token}'              => [
			'kind'         => 'option',
			'name'         => 'perflocale_breaker_n_{token}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F11',
			'since'        => '1.0.0',
		],
		'option:perflocale_active_jobs'                    => [
			'kind'         => 'option',
			'name'         => 'perflocale_active_jobs',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy, only deleted',
			'since'        => '1.0.0',
			'note'         => 'Written by earlier builds; only deleted.',
		],
		'option:perflocale_currencies'                     => [
			'kind'         => 'option',
			'name'         => 'perflocale_currencies',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy, only deleted',
			'since'        => '1.0.0',
			'note'         => 'Written by earlier builds; only deleted.',
		],
		'option:perflocale_bulk_string_translate_threshold' => [
			'kind'         => 'option',
			'name'         => 'perflocale_bulk_string_translate_threshold',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy, only deleted',
			'since'        => '1.0.0',
			'note'         => 'Written by earlier builds; only deleted.',
		],
		'option:perflocale_settings_autoload_migrated'     => [
			'kind'         => 'option',
			'name'         => 'perflocale_settings_autoload_migrated',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy, only deleted',
			'since'        => '1.0.0',
			'note'         => 'Written by earlier builds; only deleted.',
		],
		'option:perflocale_str_{id}_{id}'                  => [
			'kind'         => 'option',
			'name'         => 'perflocale_str_{id}_{id}',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy, only deleted',
			'since'        => '1.0.0',
			'note'         => 'Written by earlier builds (one row per string and language, perflocale_str_<string id>_<language id>); only deleted.',
		],
		'option:widget_perflocale_switcher'                => [
			'kind'         => 'option',
			'name'         => 'widget_perflocale_switcher',
			'owner'        => 'wp-core',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written by WordPress when a site places the widget',
			'since'        => '1.0.0',
			'note'         => 'The Language Switcher widget instances (WordPress stores them under widget_<id_base>).',
		],
		'option:page_on_front'                             => [
			'kind'         => 'option',
			'name'         => 'page_on_front',
			'owner'        => 'wp-core',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:WordPress owns it',
			'since'        => '1.0.0',
			'note'         => 'Written when the translated front page is set.',
		],
		'option:page_for_posts'                            => [
			'kind'         => 'option',
			'name'         => 'page_for_posts',
			'owner'        => 'wp-core',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:WordPress owns it',
			'since'        => '1.0.0',
			'note'         => 'Written when the translated posts page is set.',
		],
		'option:rewrite_rules'                             => [
			'kind'         => 'option',
			'name'         => 'rewrite_rules',
			'owner'        => 'wp-core',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'own_step',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:WordPress regenerates it',
			'since'        => '1.0.0',
			'note'         => 'Deleted by its own step of a full-data uninstall, not on a single-subsite teardown. Deleted on deactivation (Deactivator); WordPress writes it again on the next request that needs it.',
		],
		'option:oxygen_vsb_css_files_state'                => [
			'kind'         => 'option',
			'name'         => 'oxygen_vsb_css_files_state',
			'owner'        => 'addon:oxygen',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs Oxygen',
			'since'        => '1.0.0',
			'note'         => 'Oxygen\'s own CSS cache flag, reset by the add-on.',
		],
		'option:oxygen_vsb_access_role_perflocale_translator' => [
			'kind'         => 'option',
			'name'         => 'oxygen_vsb_access_role_perflocale_translator',
			'owner'        => 'core',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'own_step',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs Oxygen',
			'since'        => '1.0.0',
			'note'         => 'Oxygen\'s access level for the Translator role; Oxygen adds one such option for every editable role and never deletes it. Deleted with the role by a full-data uninstall (SiteCleanup::strip_role_and_caps()); deactivation and a preserve-mode uninstall keep it.',
		],
		'option:{prefix}user_roles'                        => [
			'kind'         => 'option',
			'name'         => '{prefix}user_roles',
			'owner'        => 'wp-core',
			'class'        => 'FOREIGN',
			'export'       => 'roles',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'never',
				'replace' => 'apply_config',
				'ids'     => 'none',
				'object'  => null,
			],
			'uninstall'    => 'own_step',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.0',
			'note'         => 'Roles and capabilities through WP_Roles. The roles section carries only the perflocale_* caps: the Translator role\'s and those of administrator, editor, every role of perflocale/roles/cap_roles and the Shop Manager (G-8); strip_role_and_caps() removes them from every role on a delete-data uninstall; a keep-data one removes the Translator role (snapshot kept), the recorded Shop Manager grant and those of a role perflocale/roles/cap_roles names (none by default).',
		],
		'network_option:perflocale_bootable_gen'           => [
			'kind'         => 'network_option',
			'name'         => 'perflocale_bootable_gen',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'network',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F16',
			'since'        => '1.0.0',
			'note'         => 'The bootable add-on cache generation (bumped, never read); every complete network uninstall deletes it, data kept or not.',
		],
		'network_option:perflocale_uninstall_resume'       => [
			'kind'         => 'network_option',
			'name'         => 'perflocale_uninstall_resume',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:only during an interrupted network uninstall',
			'since'        => '1.0.0',
			'note'         => 'Deleted only by the pass that completes the network sweep.',
		],
		'network_option:perflocale_network_upgrade'        => [
			'kind'         => 'network_option',
			'name'         => 'perflocale_network_upgrade',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'network',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F25',
			'since'        => '1.0.8',
			'note'         => 'The network upgrade pass (Database\\NetworkUpgrade): its host site, cursor and walk count; deleted when no site is left pending and by every complete network uninstall; after the last walk kept as the end marker of its target, so the next admin page does not start that target over (Retry now, activation or a new version does).',
		],
		'network_option:perflocale_owned_names'            => [
			'kind'         => 'network_option',
			'name'         => 'perflocale_owned_names',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F25',
			'since'        => '1.0.8',
			'note'         => 'The main network\'s copy of option:perflocale_owned_names; the network uninstall deletes it last.',
		],
		'network_option:perflocale_mt_network_char_limit'  => [
			'kind'         => 'network_option',
			'name'         => 'perflocale_mt_network_char_limit',
			'owner'        => 'core',
			'class'        => 'CONFIG',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:multisite with a network-supplied MT key only (MtBudget)',
			'since'        => '1.0.8.1',
			'note'         => 'Monthly MT cap of a network-supplied key; set by a super admin or WP-CLI, never by a site export.',
		],
		'transient:perflocale_{group}_{key}'               => [
			'kind'         => 'transient',
			'name'         => 'perflocale_{group}_{key}',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F18',
			'since'        => '1.0.0',
			'note'         => 'Persistent cache rows (CacheManager::derive_transient_key: the group, then the cache key, which may hold colons: a found-rows key is <kind>:<generation>:<md5>); found-rows rows are written by raw SQL on visitor requests.',
		],
		'transient:perflocale_{md5}'                       => [
			'kind'         => 'transient',
			'name'         => 'perflocale_{md5}',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:no longer written (a long cache key is hashed under its group); no fixture step makes one',
			'since'        => '1.0.0',
			'note'         => 'Hashed form of a long cache key before 1.0.8.1; uninstall deletes it by its exact shape (32 hex digits).',
		],
		'transient:perflocale_site_health_counts'          => [
			'kind'         => 'transient',
			'name'         => 'perflocale_site_health_counts',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F13',
			'since'        => '1.0.0',
		],
		'transient:perflocale_site_health_hreflang'        => [
			'kind'         => 'transient',
			'name'         => 'perflocale_site_health_hreflang',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs the Site Health loopback request, which a lab without outbound HTTP blocks',
			'since'        => '1.0.0',
		],
		'transient:perflocale_site_health_stuck'           => [
			'kind'         => 'transient',
			'name'         => 'perflocale_site_health_stuck',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F13',
			'since'        => '1.0.0',
		],
		'transient:perflocale_site_health_orphans'         => [
			'kind'         => 'transient',
			'name'         => 'perflocale_site_health_orphans',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F13',
			'since'        => '1.0.0',
		],
		'transient:perflocale_site_health_mt_scoring'      => [
			'kind'         => 'transient',
			'name'         => 'perflocale_site_health_mt_scoring',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy: no release writes it; 1.0.7.3 only deletes it (SiteHealth)',
			'since'        => '1.0.0',
		],
		'transient:perflocale_site_health_files'           => [
			'kind'         => 'transient',
			'name'         => 'perflocale_site_health_files',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F13',
			'since'        => '1.0.0',
		],
		'transient:perflocale_exports_exposed'             => [
			'kind'         => 'transient',
			'name'         => 'perflocale_exports_exposed',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F13',
			'since'        => '1.0.0',
		],
		'transient:perflocale_mt_wp_ai_ready'              => [
			'kind'         => 'transient',
			'name'         => 'perflocale_mt_wp_ai_ready',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:WordPress AI client provider only: its readiness check result',
			'since'        => '1.0.0',
		],
		'transient:perflocale_mt_rl_{user}'                => [
			'kind'         => 'transient',
			'name'         => 'perflocale_mt_rl_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F10',
			'since'        => '1.0.0',
			'note'         => 'Persistent object cache: uninstall deletes the key by name for users who can reach a writer; a user who lost every role keeps it until it expires (61 minutes; accepted, Codex e10 #6).',
		],
		'transient:perflocale_mt_rl_site'                  => [
			'kind'         => 'transient',
			'name'         => 'perflocale_mt_rl_site',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F10',
			'since'        => '1.0.0',
		],
		'transient:perflocale_dns_{md5}'                   => [
			'kind'         => 'transient',
			'name'         => 'perflocale_dns_{md5}',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs an IPv4 DNS answer for the checked host; the IPv6 answer is perflocale_dns6_{md5}',
			'since'        => '1.0.0',
			'note'         => 'Under a persistent object cache the uninstall cannot delete it (no name to delete it by): accepted, it expires within 5 minutes.',
		],
		'transient:perflocale_dns6_{md5}'                  => [
			'kind'         => 'transient',
			'name'         => 'perflocale_dns6_{md5}',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F10',
			'since'        => '1.0.0',
			'note'         => 'Under a persistent object cache the uninstall cannot delete it (no name to delete it by): accepted, it expires within 5 minutes.',
		],
		'transient:perflocale_sh_mt_dns_{md5}'             => [
			'kind'         => 'transient',
			'name'         => 'perflocale_sh_mt_dns_{md5}',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F13',
			'since'        => '1.0.0',
		],
		'transient:perflocale_bootable_addons'             => [
			'kind'         => 'transient',
			'name'         => 'perflocale_bootable_addons',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy: 1.0.0 cached the bootable add-on list here; 1.0.7.3 only deletes it (AddonRegistry)',
			'since'        => '1.0.0',
		],
		'transient:perflocale_breaker_{token}'             => [
			'kind'         => 'transient',
			'name'         => 'perflocale_breaker_{token}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F11',
			'since'        => '1.0.0',
		],
		'transient:perflocale_mt_pace_{id}'                => [
			'kind'         => 'transient',
			'name'         => 'perflocale_mt_pace_{id}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only with Characters per minute on or after a 429 in a job; the fixture provider sets neither',
			'since'        => '1.0.8.1',
			'note'         => 'When a provider\'s next request is free and its 429s in a row (ProviderPace; it expires once neither matters). STATE: a lost value paces less, the provider\'s 429 still applies.',
		],
		'transient:perflocale_lang_form_{user}_{md5}'      => [
			'kind'         => 'transient',
			'name'         => 'perflocale_lang_form_{user}_{md5}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:failure path: written only when a Languages form slug is refused (LanguageFormKeep), read once by the form',
			'since'        => '1.0.8.1',
		],
		'transient:perflocale_user_notice_{user}_{md5}'    => [
			'kind'         => 'transient',
			'name'         => 'perflocale_user_notice_{user}_{md5}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:failure path: written only when a save is refused (UserNotice), read once by the next screen',
			'since'        => '1.0.8.1',
		],
		'transient:perflocale_bulk_mt_error_{user}'        => [
			'kind'         => 'transient',
			'name'         => 'perflocale_bulk_mt_error_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:failure path: written only when a bulk machine translation dispatch fails',
			'since'        => '1.0.0',
			'note'         => 'Persistent object cache: uninstall deletes the key by name for users who can reach a writer; a user who lost every role keeps it until it expires (5 minutes; accepted, Codex e10 #6).',
		],
		'transient:perflocale_bulk_mt_warning_{user}'      => [
			'kind'         => 'transient',
			'name'         => 'perflocale_bulk_mt_warning_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:failure path: written only when a bulk machine translation item reports a warning',
			'since'        => '1.0.0',
			'note'         => 'Persistent object cache: uninstall deletes the key by name for users who can reach a writer; a user who lost every role keeps it until it expires (5 minutes; accepted, Codex e10 #6).',
		],
		'transient:perflocale_domain_shared_{user}'        => [
			'kind'         => 'transient',
			'name'         => 'perflocale_domain_shared_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:admin notice only: a Settings save refused a domain another language already uses (10 minutes)',
			'since'        => '1.0.8.1',
		],
		'transient:perflocale_scan_queued_notice_{user}'   => [
			'kind'         => 'transient',
			'name'         => 'perflocale_scan_queued_notice_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:background job only: the notice of a string scan queued as a job',
			'since'        => '1.0.0',
			'note'         => 'Persistent object cache: uninstall deletes the key by name for users who can reach a writer; a user who lost every role keeps it until it expires (60 seconds; accepted, Codex e10 #6).',
		],
		'transient:perflocale_scan_result_{user}'          => [
			'kind'         => 'transient',
			'name'         => 'perflocale_scan_result_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F7',
			'since'        => '1.0.0',
			'note'         => 'Persistent object cache: uninstall deletes the key by name for users who can reach a writer; a user who lost every role keeps it until it expires (60 seconds; accepted, Codex e10 #6).',
		],
		'transient:perflocale_po_import_result_{user}'     => [
			'kind'         => 'transient',
			'name'         => 'perflocale_po_import_result_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F7',
			'since'        => '1.0.0',
			'note'         => 'Persistent object cache: uninstall deletes the key by name for users who can reach a writer; a user who lost every role keeps it until it expires (60 seconds; accepted, Codex e10 #6).',
		],
		'transient:perflocale_lang_save_error_{user}'      => [
			'kind'         => 'transient',
			'name'         => 'perflocale_lang_save_error_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:failure path or a moved published post: written when the language box cannot set the language, or (array: old and new URL) when its change moved a published post',
			'since'        => '1.0.0',
			'note'         => 'Persistent object cache: uninstall deletes the key by name for users who can reach a writer; a user who lost every role keeps it until it expires (60 seconds; accepted, Codex e10 #6).',
		],
		'transient:perflocale_strings_regenerating'        => [
			'kind'         => 'transient',
			'name'         => 'perflocale_strings_regenerating',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only while the string storage is switched to files and the files are regenerated',
			'since'        => '1.0.0',
		],
		'transient:perflocale_files_requeued'              => [
			'kind'         => 'transient',
			'name'         => 'perflocale_files_requeued',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only when a page finds translation files of an earlier version',
			'since'        => '1.0.8.3',
		],
		'transient:perflocale_string_blob_max'             => [
			'kind'         => 'transient',
			'name'         => 'perflocale_string_blob_max',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:database string mode only: the largest string blob seen while strings are stored in the database',
			'since'        => '1.0.0',
		],
		'transient:perflocale_mt_create_notice_{user}_{id}' => [
			'kind'         => 'transient',
			'name'         => 'perflocale_mt_create_notice_{user}_{id}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only when the machine translation guard refuses a Create',
			'since'        => '1.0.7.3',
			'note'         => 'Why a new translation was created without machine translation.',
		],
		'transient:perflocale_resync_request_{token}'      => [
			'kind'         => 'transient',
			'name'         => 'perflocale_resync_request_{token}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F42',
			'since'        => '1.0.8',
			'note'         => 'A Resync from source request between the press and its run (30 minutes; RunRequest::REQUEST_PREFIX).',
		],
		'transient:perflocale_resync_result_{user}'        => [
			'kind'         => 'transient',
			'name'         => 'perflocale_resync_result_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F41',
			'since'        => '1.0.8',
			'note'         => 'The result of a Resync from source for the user who pressed it (5 minutes; RunRequest::RESULT_PREFIX). Persistent object cache: uninstall deletes the key by name for users who can reach a writer; a user who lost every role keeps it until it expires (5 minutes; accepted, Codex e10 #6).',
		],
		'transient:perflocale_resync_units_{md5}'          => [
			'kind'         => 'transient',
			'name'         => 'perflocale_resync_units_{md5}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F45',
			'since'        => '1.0.8',
			'note'         => 'Chunk 0 of the MT checkpoint of an interrupted or held Content ReSync pair, kept until it expires (one day; PairRunner::units_key()); also a post fill\'s answers (Filler::units_key()) and those of a request whose hand-off no job took (PiecesHandOff::kept_key()). STATE: paid answers, kept by a cache flush; the next run of that pair reads them.',
		],
		'transient:perflocale_resync_units_{md5}_{id}'     => [
			'kind'         => 'transient',
			'name'         => 'perflocale_resync_units_{md5}_{id}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F45',
			'since'        => '1.0.8',
			'note'         => 'Further chunks of that MT checkpoint.',
		],
		'transient:perflocale_mt_publisher_{id}'           => [
			'kind'         => 'transient',
			'name'         => 'perflocale_mt_publisher_{id}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy: written by 1.0.7.3 on publish, taken when its queued event runs',
			'since'        => '1.0.7.3',
			'note'         => 'The user who published a post, for the event 1.0.7.3 queued (MtCreateNotice); the job of that event runs as this user.',
		],
		'transient:perflocale_import_notice_{user}_{token}' => [
			'kind'         => 'transient',
			'name'         => 'perflocale_import_notice_{user}_{token}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written by an Export & Import form redirect, taken by the tab it lands on within ten minutes',
			'since'        => '1.0.7.3',
			'note'         => 'The outcome notice of an Export & Import form, for the tab its redirect lands on (ImportNotice).',
		],
		'transient:perflocale_import_replace_{token}'      => [
			'kind'         => 'transient',
			'name'         => 'perflocale_import_replace_{token}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written by a Replace-mode import form, taken by its confirm page within an hour',
			'since'        => '1.0.8.3',
			'note'         => 'A staged Replace-mode import waiting for its confirm page (user, site, staged file path).',
		],
		'transient:perflocale_po_replace_{user}'           => [
			'kind'         => 'transient',
			'name'         => 'perflocale_po_replace_{user}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written by a Replace-mode PO import form, taken by its confirm page within an hour',
			'since'        => '1.0.8.3',
			'note'         => 'The one staged Replace-mode PO import of a user waiting for its confirm page (token, site, staged file path, language, count to delete, text domains).',
		],
		'transient:perflocale_vsig_{id}'                   => [
			'kind'         => 'transient',
			'name'         => 'perflocale_vsig_{id}',
			'owner'        => 'wc',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:WooCommerce variable product with local attributes created through /wc/v3/products (no lane driver yet)',
			'since'        => '1.0.0',
		],
		'transient:perflocale_vsig_epoch'                  => [
			'kind'         => 'transient',
			'name'         => 'perflocale_vsig_epoch',
			'owner'        => 'wc',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:WooCommerce variable product with local attributes created through /wc/v3/products (no lane driver yet)',
			'since'        => '1.0.0',
		],
		'transient:perflocale_vcopy_{id}'                  => [
			'kind'         => 'transient',
			'name'         => 'perflocale_vcopy_{id}',
			'owner'        => 'wc',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:WooCommerce variable product with local attributes created through /wc/v3/products (no lane driver yet)',
			'since'        => '1.0.0',
		],
		'transient:perflocale_vcopy_epoch'                 => [
			'kind'         => 'transient',
			'name'         => 'perflocale_vcopy_epoch',
			'owner'        => 'wc',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:WooCommerce variable product with local attributes created through /wc/v3/products (no lane driver yet)',
			'since'        => '1.0.0',
		],
		'transient:perflocale_{token}'                     => [
			'kind'         => 'transient',
			'name'         => 'perflocale_{token}',
			'owner'        => 'core',
			'class'        => 'NAMESPACE',
			'export'       => null,
			'not_exported' => 'namespace',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:namespace sweep',
			'since'        => '1.0.0',
			'note'         => 'Any other perflocale_ transient: no entry lists it, so uninstall keeps it.',
		],
		'site_transient:perflocale_{token}'                => [
			'kind'         => 'site_transient',
			'name'         => 'perflocale_{token}',
			'owner'        => 'core',
			'class'        => 'NAMESPACE',
			'export'       => null,
			'not_exported' => 'namespace',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:namespace sweep',
			'since'        => '1.0.0',
			'note'         => 'Any other perflocale_ site transient: no entry lists it, so uninstall keeps it.',
		],
		'post_meta:_perflocale_alt_{lang}'                 => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_alt_{lang}',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'media',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'attachment',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F5',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_caption_{lang}'             => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_caption_{lang}',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'media',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'attachment',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F5',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_description_{lang}'         => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_description_{lang}',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'media',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'attachment',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F5',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_thumbnail_{lang}'           => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_thumbnail_{lang}',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'media',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'translatable_post',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F5',
			'since'        => '1.0.0',
			'note'         => 'The value is an attachment id.',
		],
		'post_meta:_perflocale_sync_optout'                => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_sync_optout',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'item_flags',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'translatable_post',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F8',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_seo_exclude'                => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_seo_exclude',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'item_flags',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'translatable_post',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'if_synced',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'F8',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_ref_fallback'               => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_ref_fallback',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F6b',
			'since'        => '1.0.7.3',
		],
		'post_meta:_perflocale_ref_rewritten'              => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_ref_rewritten',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F6b',
			'since'        => '1.0.7.3',
		],
		'post_meta:_perflocale_seed_cleared'               => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_seed_cleared',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:a person empties a seeded field on a translation through a host form (Meta Box) (no lane driver yet)',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_aioseo_copied'              => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_aioseo_copied',
			'owner'        => 'addon:aioseo',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:needs All in One SEO',
			'since'        => '1.0.8.3',
			'note'         => 'Hashes of the texts PerfLocale stored in the post\'s AIOSEO row, or that a person replaced one, and how often a post whose write failed is still tried again; without a hash such a text counts as typed by a person. Not exported (describes this site\'s AIOSEO rows), not copied to a new translation, never synced, deleted on uninstall with the data.',
		],
		'post_meta:_perflocale_sync_stale'                 => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_sync_stale',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F8b',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_sync_held'                  => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_sync_held',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F8b',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_scheduled_by'               => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_scheduled_by',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F31',
			'since'        => '1.0.8.1',
		],
		'post_meta:_perflocale_local_attr_source'          => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_local_attr_source',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:WooCommerce variable product with local attributes created through /wc/v3/products (no lane driver yet)',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_wc_page_mt_attempt'         => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_wc_page_mt_attempt',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:the Create WooCommerce pages button with machine translation on (no lane driver yet)',
			'since'        => '1.0.0',
			'note'         => 'Not copied onto a new translation from 1.0.7.3 (D4).',
		],
		'post_meta:_perflocale_mt_pending'                 => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_mt_pending',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => 'item_flags',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'translatable_post',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:failure path: left only when a worker stops while a machine translation is written (LANE-BG-KILL L-PST-1)',
			'since'        => '1.0.7.4',
			'note'         => 'Exported only once older than a lease (a stopped worker\'s), so a restore keeps the translation marked for redo.',
		],
		'post_meta:_perflocale_mt_written'                 => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_mt_written',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written by a translation copy or a machine translation of a post (no lane driver yet)',
			'since'        => '1.0.8.3',
			'note'         => 'Hashes of the text PerfLocale last wrote (MachineTranslation\\WrittenRecord); travels with its post. Without it a machine translation keeps the translation.',
		],
		'post_meta:_perflocale_meta_written'               => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_meta_written',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written by a translation copy, a meta machine translation or a ReSync field write (no lane driver yet)',
			'since'        => '1.0.8.3',
			'note'         => 'One row per meta field PerfLocale last wrote (MachineTranslation\\MetaWritten); travels with its post. Without it a meta run keeps a field that differs from the source.',
		],
		'post_meta:_perflocale_meta_copy_errors'           => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_meta_copy_errors',
			'owner'        => 'core',
			'class'        => 'DIAG',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:failure path: written only when copying a meta value onto a new translation fails',
			'since'        => '1.0.0',
		],
		'post_meta:_perflocale_stub_title'                 => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_stub_title',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'F43',
			'since'        => '1.0.8',
			'note'         => 'The title an empty translation was created with (Translation\\StubTitle), so a machine fill tells it from a title a person typed; belongs to that post only.',
		],
		'post_meta:_perflocale_field_override'             => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_field_override',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:no caller writes it in this tree yet (FieldOverrides is not wired)',
			'since'        => '1.0.8',
			'note'         => 'Per translation: the fields a person took over from Sync Fields and ReSync (Fields\\FieldOverrides::META); belongs to that post.',
		],
		'post_meta:_perflocale_xliff_creating'             => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_xliff_creating',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:failure path: left only when a worker stops inside the creation of a translation during an XLIFF import or a machine translation',
			'since'        => '1.0.7.5',
		],
		'post_meta:_perflocale_meta_mt_errors'             => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_meta_mt_errors',
			'owner'        => 'core',
			'class'        => 'DIAG',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:failure path: written only when machine translation of a meta field fails',
			'since'        => '1.0.0',
			'note'         => 'Not copied onto a new translation from 1.0.7.3 (D4).',
		],
		'post_meta:_perflocale_{token}'                    => [
			'kind'         => 'post_meta',
			'name'         => '_perflocale_{token}',
			'owner'        => 'core',
			'class'        => 'NAMESPACE',
			'export'       => null,
			'not_exported' => 'namespace',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:namespace sweep',
			'since'        => '1.0.0',
			'note'         => 'Any other _perflocale_ post meta key: uninstall keeps it; Sync Fields never mirrors a key of this namespace that no entry lists as if_listed.',
		],
		'order_meta:_perflocale_language'                  => [
			'kind'         => 'order_meta',
			'name'         => '_perflocale_language',
			'owner'        => 'wc',
			'class'        => 'USER',
			'export'       => 'item_flags',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'shop_order',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F9',
			'since'        => '1.0.0',
			'note'         => 'wc_orders_meta under HPOS, postmeta of shop_order posts otherwise.',
		],
		'order_meta:_perflocale_order_rate'                => [
			'kind'         => 'order_meta',
			'name'         => '_perflocale_order_rate',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'site_specific',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only by a WooCommerce checkout',
			'since'        => '1.0.8.1',
			'note'         => 'Currency, rate and base that priced the order at checkout (JSON); coupons re-applied later use it. Never imported: an import must not set an order\'s rate.',
		],
		'order_meta:_perflocale_{token}'                   => [
			'kind'         => 'order_meta',
			'name'         => '_perflocale_{token}',
			'owner'        => 'core',
			'class'        => 'NAMESPACE',
			'export'       => null,
			'not_exported' => 'namespace',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:namespace sweep',
			'since'        => '1.0.0',
			'note'         => 'Any other _perflocale_ key in wc_orders_meta: no entry lists it, so uninstall keeps it.',
		],
		'term_meta:_perflocale_language'                   => [
			'kind'         => 'term_meta',
			'name'         => '_perflocale_language',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'menus',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'nav_menu',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F6',
			'since'        => '1.0.0',
			'note'         => 'A classic menu\'s language slug.',
		],
		'term_meta:_perflocale_menu_{lang}'                => [
			'kind'         => 'term_meta',
			'name'         => '_perflocale_menu_{lang}',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => 'menus',
			'not_exported' => null,
			'import'       => [
				'merge'   => 'insert_if_absent',
				'replace' => 'overwrite',
				'ids'     => 'same_site',
				'object'  => 'nav_menu',
			],
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F6',
			'since'        => '1.0.0',
			'note'         => 'The term id of the menu linked in that language.',
		],
		'term_meta:_perflocale_{token}'                    => [
			'kind'         => 'term_meta',
			'name'         => '_perflocale_{token}',
			'owner'        => 'core',
			'class'        => 'NAMESPACE',
			'export'       => null,
			'not_exported' => 'namespace',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:namespace sweep',
			'since'        => '1.0.0',
			'note'         => 'Any other _perflocale_ term meta key: no entry lists it, so uninstall keeps it.',
		],
		'user_meta:perflocale_strings_hidden_langs'        => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_strings_hidden_langs',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => null,
			'not_exported' => 'per_user',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.0',
		],
		'user_meta:perflocale_translations_hidden_langs'   => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_translations_hidden_langs',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => null,
			'not_exported' => 'per_user',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.0',
		],
		'user_meta:perflocale_strings_per_page'            => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_strings_per_page',
			'owner'        => 'wp-core',
			'class'        => 'USER',
			'export'       => null,
			'not_exported' => 'per_user',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.0',
			'note'         => 'Written by core\'s set-screen-option.',
		],
		'user_meta:perflocale_translations_per_page'       => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_translations_per_page',
			'owner'        => 'wp-core',
			'class'        => 'USER',
			'export'       => null,
			'not_exported' => 'per_user',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.0',
			'note'         => 'Written by core\'s set-screen-option.',
		],
		'user_meta:perflocale_languages_per_page'          => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_languages_per_page',
			'owner'        => 'wp-core',
			'class'        => 'USER',
			'export'       => null,
			'not_exported' => 'per_user',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.0',
			'note'         => 'Written by core\'s set-screen-option.',
		],
		'user_meta:perflocale_jobs_per_page'               => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_jobs_per_page',
			'owner'        => 'wp-core',
			'class'        => 'USER',
			'export'       => null,
			'not_exported' => 'per_user',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.8.3',
			'note'         => 'Written by core\'s set-screen-option.',
		],
		'transient:perflocale_rewrites_verified'           => [
			'kind'         => 'transient',
			'name'         => 'perflocale_rewrites_verified',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:legacy, only deleted',
			'since'        => '1.0.0',
			'note'         => 'The rewrite check flag in its transient form from earlier builds (the flag is the option perflocale_rewrites_verified now); deleted with it.',
		],
		'post_meta:_aioseo_title'                          => [
			'kind'         => 'post_meta',
			'name'         => '_aioseo_title',
			'owner'        => 'addon:aioseo',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.8.3',
			'note'         => 'The All in One SEO title; emptied when a person empties it on a screen of that plugin, only for a text PerfLocale has a record of. Not exported, copied to a new translation, synced when Sync Fields lists it; with any Sync Field set, also copied from the original to a translation that has none; kept on uninstall.',
		],
		'post_meta:_aioseo_description'                    => [
			'kind'         => 'post_meta',
			'name'         => '_aioseo_description',
			'owner'        => 'addon:aioseo',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.8.3',
			'note'         => 'The All in One SEO description; emptied when a person empties it on a screen of that plugin, only for a text PerfLocale has a record of. Not exported, copied to a new translation, synced when Sync Fields lists it; with any Sync Field set, also copied from the original to a translation that has none; kept on uninstall.',
		],
		'post_meta:_stock'                                 => [
			'kind'         => 'post_meta',
			'name'         => '_stock',
			'owner'        => 'wc',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.0',
			'note'         => 'The WooCommerce stock quantity; Inventory Sync writes it on every member of a product translation group.',
		],
		'post_meta:_stock_status'                          => [
			'kind'         => 'post_meta',
			'name'         => '_stock_status',
			'owner'        => 'wc',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.0',
			'note'         => 'The WooCommerce stock status; Inventory Sync writes it with the stock.',
		],
		'post_meta:_variation_description'                 => [
			'kind'         => 'post_meta',
			'name'         => '_variation_description',
			'owner'        => 'addon:woocommerce',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.7.4',
			'note'         => 'The WooCommerce variation description; the WooCommerce add-on writes it again with its backslashes after its own variation saves (a translation\'s clone, a machine-translated description), because WooCommerce\'s variation data store passes it to update_post_meta() unslashed.',
		],
		'post_meta:attribute_{key}'                        => [
			'kind'         => 'post_meta',
			'name'         => 'attribute_{key}',
			'owner'        => 'wc',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.8.3',
			'note'         => 'The WooCommerce value of a variation for one attribute; a translation\'s variation gets the translated term once where an earlier version left the original\'s (WooCommerce\\AttributeSlugRepair).',
		],
		'post_meta:_bricks_template_settings'              => [
			'kind'         => 'post_meta',
			'name'         => '_bricks_template_settings',
			'owner'        => 'addon:bricks',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.8.1',
			'note'         => 'Bricks template settings. Copied to a new translation without its templateConditions (the copy inherits its source\'s at render); the one-time background removal clears a byte-identical copy of the source\'s conditions from translations made before 1.0.8.1.',
		],
		'post_meta:_{key}_layout_meta'                     => [
			'kind'         => 'post_meta',
			'name'         => '_{key}_layout_meta',
			'owner'        => 'addon:acf',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.8.3',
			'note'         => 'The disabled sections of an ACF Flexible Content field; ACF\'s own row, copied with the field.',
		],
		'post_meta:_dp_has_been_republished'               => [
			'kind'         => 'post_meta',
			'name'         => '_dp_has_been_republished',
			'owner'        => 'core',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.8.3',
			'note'         => 'Yoast Duplicate Post: this copy was republished, and its cleanup deletes the post. Never copied (Translation\\ForeignStateKeys); goes with _dp_is_rewrite_republish_copy.',
		],
		'post_meta:_dp_is_rewrite_republish_copy'          => [
			'kind'         => 'post_meta',
			'name'         => '_dp_is_rewrite_republish_copy',
			'owner'        => 'core',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.8.3',
			'note'         => 'Yoast Duplicate Post: marks a pending rewrite. Never copied (Translation\\ForeignStateKeys); taken off a translation an earlier version copied it to.',
		],
		'post_meta:_dp_original'                           => [
			'kind'         => 'post_meta',
			'name'         => '_dp_original',
			'owner'        => 'core',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'never',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.8.3',
			'note'         => 'Yoast Duplicate Post: the post a copy was made from. Never copied (Translation\\ForeignStateKeys); goes with _dp_is_rewrite_republish_copy.',
		],
		'post_meta:_elementor_css'                         => [
			'kind'         => 'post_meta',
			'name'         => '_elementor_css',
			'owner'        => 'addon:elementor',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.0',
			'note'         => 'The Elementor generated-CSS record; never copied to a new translation (the Elementor add-on excludes it through perflocale/translation/excluded_meta_keys), so Elementor rebuilds it.',
		],
		'post_meta:_elementor_page_assets'                 => [
			'kind'         => 'post_meta',
			'name'         => '_elementor_page_assets',
			'owner'        => 'addon:elementor',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.0',
			'note'         => 'The Elementor page asset cache; deleted with the CSS record.',
		],
		'post_meta:_elementor_element_cache'               => [
			'kind'         => 'post_meta',
			'name'         => '_elementor_element_cache',
			'owner'        => 'addon:elementor',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'no',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.0',
			'note'         => 'The Elementor element cache; deleted with the CSS record.',
		],
		'post_meta:{prefix}css_file_paths_cache'           => [
			'kind'         => 'post_meta',
			'name'         => '{prefix}css_file_paths_cache',
			'owner'        => 'addon:oxygen6',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.0',
			'note'         => 'The Oxygen 6 / Breakdance CSS path cache (_oxygen_ or _breakdance_); the add-on deletes it so the builder rebuilds it.',
		],
		'post_meta:{prefix}dependency_cache'               => [
			'kind'         => 'post_meta',
			'name'         => '{prefix}dependency_cache',
			'owner'        => 'addon:oxygen6',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'yes',
			'sync'         => 'if_listed',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:meta of another plugin',
			'since'        => '1.0.0',
			'note'         => 'The Oxygen 6 / Breakdance dependency cache; deleted with the CSS path cache.',
		],
		'user_meta:perflocale_mt_notice_{id}_{id}'         => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_mt_notice_{id}_{id}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written only next to a machine translation notice record, deleted when the notice is shown',
			'since'        => '1.0.7.4',
			'note'         => 'Blog id and post id: a machine translation notice (transient perflocale_mt_create_notice_{user}_{id}) waits for this user until the stored expiry (MtCreateNotice). Lives only as long as that transient, so the export leaves it out like the record.',
		],
		'user_meta:perflocale_switcher_notice_{id}'        => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_switcher_notice_{id}',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'per_user',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:set only by the Dismiss button of the switcher notice',
			'since'        => '1.0.8.1',
			'note'         => 'Blog id: this user dismissed the "Show the language switcher" notice on that blog (SwitcherNotice). Deleted with the blog (SiteCleanup) and by the uninstall namespace sweep.',
		],
		'user_meta:perflocale_list_language_{id}'          => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_list_language_{id}',
			'owner'        => 'core',
			'class'        => 'USER',
			'export'       => null,
			'not_exported' => 'per_user',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:set only by a click on a language of a post list',
			'since'        => '1.0.8.3',
			'note'         => 'Blog id => language id: the language this user\'s post lists show (Admin\\ListLanguage). Deleted with the language, with the blog (SiteCleanup), after a Replace import that wrote the languages, and by the uninstall namespace sweep.',
		],
		'user_meta:{prefix}capabilities'                   => [
			'kind'         => 'user_meta',
			'name'         => '{prefix}capabilities',
			'owner'        => 'wp-core',
			'class'        => 'FOREIGN',
			'export'       => null,
			'not_exported' => 'foreign',
			'import'       => null,
			'uninstall'    => 'own_step',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F14',
			'since'        => '1.0.0',
			'note'         => 'Per-user role and caps; a delete-data uninstall removes the perflocale_* ones (strip_role_and_caps()), keep-data leaves them.',
		],
		'user_meta:perflocale_{token}'                     => [
			'kind'         => 'user_meta',
			'name'         => 'perflocale_{token}',
			'owner'        => 'core',
			'class'        => 'NAMESPACE',
			'export'       => null,
			'not_exported' => 'namespace',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'network_final',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:namespace sweep',
			'since'        => '1.0.0',
			'note'         => 'Any other perflocale_ user meta key: no entry lists it, so uninstall keeps it.',
		],
		'file:perflocale/translations/{token}.l10n.php'    => [
			'kind'         => 'file',
			'name'         => 'perflocale/translations/{token}.l10n.php',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F7',
			'since'        => '1.0.0',
			'note'         => 'Regenerated from string_translations (files mode); includes the _combined-<locale> files.',
		],
		'file:perflocale/temp/import-{token}.json'         => [
			'kind'         => 'file',
			'name'         => 'perflocale/temp/import-{token}.json',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F12',
			'since'        => '1.0.0',
		],
		'file:perflocale/temp/xliff-{token}.xlf'          => [
			'kind'         => 'file',
			'name'         => 'perflocale/temp/xliff-{token}.xlf',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:staged by POST /xliff/import and deleted when its job ends, so it is gone before discovery',
			'since'        => '1.0.7.5',
			'note'         => 'The token is random; the job row and the cleanup event hold only a one-way hash of it (args.file), so nothing else is stored for it.',
		],
		'file:perflocale/temp/po-replace-{token}.po'       => [
			'kind'         => 'file',
			'name'         => 'perflocale/temp/po-replace-{token}.po',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:staged by a Replace-mode PO import form and deleted by its confirm page or cleanup event',
			'since'        => '1.0.8.3',
			'note'         => 'The one staged Replace-mode PO upload of a user (transient perflocale_po_replace_{user}).',
		],
		'file:perflocale/exports/perflocale-export-{token}.json' => [
			'kind'         => 'file',
			'name'         => 'perflocale/exports/perflocale-export-{token}.json',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:written by the export job and deleted once downloaded, so it is gone before discovery',
			'since'        => '1.0.0',
		],
		'file:perflocale/exports/perflocale-export-{token}.json.{token}.tmp' => [
			'kind'         => 'file',
			'name'         => 'perflocale/exports/perflocale-export-{token}.json.{token}.tmp',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:an export being written: renamed to its name when whole, left only by a process that was killed',
			'since'        => '1.0.0',
		],
		'file:perflocale/index.php'                        => [
			'kind'         => 'file',
			'name'         => 'perflocale/index.php',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F0',
			'since'        => '1.0.0',
			'note'         => 'Guard file of the uploads folder, written on every activation and by the translation file generator when missing (Helper::harden_directory()); a full-data uninstall removes it with the folder, and keeps it while the site owner\'s files remain there.',
		],
		'file:perflocale/.htaccess'                        => [
			'kind'         => 'file',
			'name'         => 'perflocale/.htaccess',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F0',
			'since'        => '1.0.0',
			'note'         => 'Guard file of the uploads folder, written on every activation and by the translation file generator when missing (Helper::harden_directory()); a full-data uninstall removes it with the folder, and keeps it while the site owner\'s files remain there.',
		],
		'file:perflocale/{updir}/index.php'                => [
			'kind'         => 'file',
			'name'         => 'perflocale/{updir}/index.php',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F12',
			'since'        => '1.0.0',
			'note'         => 'Guard file, written again when missing.',
		],
		'file:perflocale/{updir}/.htaccess'                => [
			'kind'         => 'file',
			'name'         => 'perflocale/{updir}/.htaccess',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'F12',
			'since'        => '1.0.0',
			'note'         => 'Guard file, written again when missing.',
		],
		'file:perflocale/{updir}/web.config'               => [
			'kind'         => 'file',
			'name'         => 'perflocale/{updir}/web.config',
			'owner'        => 'core',
			'class'        => 'DERIVED',
			'export'       => null,
			'not_exported' => 'derived',
			'import'       => null,
			'uninstall'    => 'data',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'n/a',
			'fixture'      => 'none:never written: Helper::harden_directory() writes .htaccess and index.php, no web.config',
			'since'        => '1.0.0',
			'note'         => 'Guard file, written again when missing.',
		],
		'cron:perflocale_exchange_rate_sync'               => [
			'kind'         => 'cron',
			'name'         => 'perflocale_exchange_rate_sync',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F17',
			'since'        => '1.0.0',
		],
		'cron:perflocale_lock_cleanup'                     => [
			'kind'         => 'cron',
			'name'         => 'perflocale_lock_cleanup',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F17',
			'since'        => '1.0.0',
		],
		'cron:perflocale_auto_translate_post'              => [
			'kind'         => 'cron',
			'name'         => 'perflocale_auto_translate_post',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:legacy: scheduled by 1.0.7.3 and earlier on publish; each event left is refused, nothing schedules it',
			'since'        => '1.0.0',
		],
		'cron:perflocale_regenerate_translation_files'     => [
			'kind'         => 'cron',
			'name'         => 'perflocale_regenerate_translation_files',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:files string mode only, after a plugin update (Bootstrap::queue_files_regeneration_after_update())',
			'since'        => '1.0.0',
		],
		'cron:perflocale_deliver_webhook'                  => [
			'kind'         => 'cron',
			'name'         => 'perflocale_deliver_webhook',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F11',
			'since'        => '1.0.0',
		],
		'cron:perflocale_retry_webhook'                    => [
			'kind'         => 'cron',
			'name'         => 'perflocale_retry_webhook',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F11',
			'since'        => '1.0.0',
		],
		'cron:perflocale_drain_webhooks'                   => [
			'kind'         => 'cron',
			'name'         => 'perflocale_drain_webhooks',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:WP-Cron engine only: scheduled only when the background engine is not Action Scheduler',
			'since'        => '1.0.0',
		],
		'cron:perflocale_cleanup_temp_import'              => [
			'kind'         => 'cron',
			'name'         => 'perflocale_cleanup_temp_import',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F12',
			'since'        => '1.0.0',
				'note'         => 'Arg: the key import:<32 hex> of a data import or a staged Replace PO import (1.0.8.3; older events: the staged path, converted on run) or an XLIFF key; never written as a path.',
		],
		'cron:perflocale_jobs_gc'                          => [
			'kind'         => 'cron',
			'name'         => 'perflocale_jobs_gc',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F17',
			'since'        => '1.0.0',
		],
		'cron:perflocale_jobs_watchdog'                    => [
			'kind'         => 'cron',
			'name'         => 'perflocale_jobs_watchdog',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F17',
			'since'        => '1.0.0',
		],
		'cron:perflocale_mt_usage_gc'                      => [
			'kind'         => 'cron',
			'name'         => 'perflocale_mt_usage_gc',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F17',
			'since'        => '1.0.0',
		],
		'cron:perflocale_tm_gc'                            => [
			'kind'         => 'cron',
			'name'         => 'perflocale_tm_gc',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:legacy, only cleared',
			'since'        => '1.0.0',
			'note'         => 'Scheduled by earlier builds; cleared by name.',
		],
		'cron:perflocale_mt_quality_score'                 => [
			'kind'         => 'cron',
			'name'         => 'perflocale_mt_quality_score',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:legacy, only cleared',
			'since'        => '1.0.0',
			'note'         => 'Scheduled by earlier builds; cleared by name.',
		],
		'cron:perflocale_glossary_import'                  => [
			'kind'         => 'cron',
			'name'         => 'perflocale_glossary_import',
			'owner'        => 'core',
			'class'        => 'LEGACY',
			'export'       => null,
			'not_exported' => 'legacy',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:legacy, only cleared',
			'since'        => '1.0.0',
			'note'         => 'Scheduled by earlier builds; cleared by name.',
		],
		'cron:perflocale_job_run_data_import'              => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_data_import',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F12',
			'since'        => '1.0.0',
				'note'         => 'Args, as for every worker hook: the job id and JobRunnerFactory::queued_args(); the worker reads only its engine keys and takes the rest from the job row.',
		],
		'cron:perflocale_job_run_data_export'              => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_data_export',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F12',
			'since'        => '1.0.0',
		],
		'cron:perflocale_job_run_xliff_import'             => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_xliff_import',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:background job only: scheduled when POST /xliff/import queues an import',
			'since'        => '1.0.7.5',
		],
		'cron:perflocale_job_run_wpml_migration'           => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_wpml_migration',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:needs WPML source data',
			'since'        => '1.0.0',
		],
		'cron:perflocale_job_run_polylang_migration'       => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_polylang_migration',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F12m',
			'since'        => '1.0.0',
		],
		'cron:perflocale_job_run_translatepress_migration' => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_translatepress_migration',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:needs TranslatePress source data',
			'since'        => '1.0.0',
		],
		'cron:perflocale_job_run_string_scan'              => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_string_scan',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:background job only: scheduled when a string scan runs as a job (above the Auto threshold or Always)',
			'since'        => '1.0.0',
		],
		'cron:perflocale_job_run_bulk_translate'           => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_bulk_translate',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:background job only: scheduled when a bulk translation runs as a job (above the Auto threshold or Always)',
			'since'        => '1.0.0',
		],
		'cron:perflocale_job_run_auto_translate'           => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_auto_translate',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:background job only: scheduled when a published post is machine-translated automatically',
			'since'        => '1.0.7.4',
		],
		'cron:perflocale_job_run_bulk_string_translate'    => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_bulk_string_translate',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:background job only: scheduled when a bulk string translation runs as a job (above the Auto threshold or Always)',
			'since'        => '1.0.0',
		],
		'cron:perflocale_job_run_site_translate'           => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_site_translate',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:background job only: scheduled when a whole-site translation runs as a job',
			'since'        => '1.0.0',
		],
		'cron:perflocale_resume_jobs'                      => [
			'kind'         => 'cron',
			'name'         => 'perflocale_resume_jobs',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F0',
			'since'        => '1.0.0',
		],
		'cron:perflocale_job_run_template_refs_backfill'   => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_template_refs_backfill',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F12b',
			'since'        => '1.0.7.3',
			'note'         => 'Cleared on deactivation like every job hook (F-7); after reactivation the job is run again by the resume handler, or dispatched again on the next admin view when its job is gone.',
		],
		'cron:perflocale_job_run_template_refs_fanout'     => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_template_refs_fanout',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:background job only: scheduled when a template change reaches more posts than one request handles',
			'since'        => '1.0.7.3',
			'note'         => 'Cleared on deactivation like every job hook; after reactivation the job is run again by the resume handler. The containers it had not reached keep naming what they named (the Site Editor notice shows them).',
		],
		'cron:perflocale_job_run_wc_stock_check'           => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_wc_stock_check',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:background job only: scheduled when a WooCommerce stock check runs as a job (above the Auto threshold or Always)',
			'since'        => '1.0.7.4',
		],
		'cron:perflocale_job_run_wc_stock_align'           => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_wc_stock_align',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:background job only: scheduled when a WooCommerce stock alignment runs as a job (above the Auto threshold or Always)',
			'since'        => '1.0.7.4',
		],
		'cron:perflocale_str_ident_migrate'                => [
			'kind'         => 'cron',
			'name'         => 'perflocale_str_ident_migrate',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F40',
			'since'        => '1.0.8',
			'note'         => 'One-shot chain of the STR-09 switch-over runner (args: blog id), re-dispatched after each run until done; queued again at activation, at the upgrade task and by the daily jobs GC (C5).',
		],
		'cron:perflocale_job_run_sqlite_group_repair'      => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_sqlite_group_repair',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:SQLite only, produced in the SQLite lane',
			'since'        => '1.0.7.3',
			'note'         => 'Cleared on deactivation like every job hook; after reactivation the job is run again by the resume handler, or queued again on the next admin view when its job is gone.',
		],
		'cron:perflocale_exchange_rate_refresh'            => [
			'kind'         => 'cron',
			'name'         => 'perflocale_exchange_rate_refresh',
			'owner'        => 'wc',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:one-shot: queued only when an admin changes the WooCommerce base currency with auto-sync on',
			'since'        => '1.0.7.5',
		],
		'cron:perflocale_url_bases_sites'                  => [
			'kind'         => 'cron',
			'name'         => 'perflocale_url_bases_sites',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F26',
			'since'        => '1.0.8',
		],
		'cron:perflocale_term_slug_retry'                  => [
			'kind'         => 'cron',
			'name'         => 'perflocale_term_slug_retry',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F27',
			'since'        => '1.0.8',
		],
		'cron:perflocale_url_bases_compile'                => [
			'kind'         => 'cron',
			'name'         => 'perflocale_url_bases_compile',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F21',
			'since'        => '1.0.8',
		],
		'cron:perflocale_network_upgrade'                  => [
			'kind'         => 'cron',
			'name'         => 'perflocale_network_upgrade',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F25',
			'since'        => '1.0.8',
		],
		'cron:perflocale_job_run_content_resync'           => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_content_resync',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F44',
			'since'        => '1.0.8',
		],
		'cron:perflocale_job_run_global_fields_sync'       => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_global_fields_sync',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:nothing dispatches the job in this tree yet (the string-scope sync is not wired)',
			'since'        => '1.0.8',
		],
		'cron:perflocale_bricks_conditions_cleanup'        => [
			'kind'         => 'cron',
			'name'         => 'perflocale_bricks_conditions_cleanup',
			'owner'        => 'addon:bricks',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:needs Bricks',
			'since'        => '1.0.8.1',
			'note'         => 'One-shot chain of the removal of copied Bricks display conditions (args: blog id), one page per event until done; queued by the upgrade from before 1.0.8.1, again by the daily jobs GC while not done.',
		],
		'cron:perflocale_rules_repair'                     => [
			'kind'         => 'cron',
			'name'         => 'perflocale_rules_repair',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F17',
			'since'        => '1.0.8.1',
			'note'         => 'Verify event per blog (args: blog ID; minus the blog ID when a flush is owed over rules the proof still proves); scheduled again until the rules are proven, also by the daily jobs GC.',
		],
		'cron:perflocale_upgrade'                          => [
			'kind'         => 'cron',
			'name'         => 'perflocale_upgrade',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'F17',
			'since'        => '1.0.8.3',
			'note'         => 'Queued by a page view while the stored version is older than the code; gone once the upgrade is done.',
		],
		'cron:perflocale_job_run_aioseo_text_backfill'     => [
			'kind'         => 'cron',
			'name'         => 'perflocale_job_run_aioseo_text_backfill',
			'owner'        => 'core',
			'class'        => 'STATE',
			'export'       => null,
			'not_exported' => 'transient_state',
			'import'       => null,
			'uninstall'    => 'always',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'clear',
			'fixture'      => 'none:needs All in One SEO',
			'since'        => '1.0.8.3',
			'note'         => 'The worker event of that fill. Not exported, no copy or sync (an event), cleared on deactivation and on uninstall; dispatched again on a later admin view.',
		],
		'cron:perflocale_{token}'                          => [
			'kind'         => 'cron',
			'name'         => 'perflocale_{token}',
			'owner'        => 'core',
			'class'        => 'NAMESPACE',
			'export'       => null,
			'not_exported' => 'namespace',
			'import'       => null,
			'uninstall'    => 'keep',
			'scope'        => 'blog',
			'copy'         => 'n/a',
			'sync'         => 'n/a',
			'deactivate'   => 'keep',
			'fixture'      => 'none:namespace sweep',
			'since'        => '1.0.0',
			'note'         => 'Any other perflocale_ WP-Cron hook: uninstall clears only listed hooks (and the perflocale Action Scheduler group).',
		],
	];

	/**
	 * Per-request results of the query methods, one store per result type.
	 *
	 * @var array{entries?: array<string, array<string, mixed>>, kind?: array<string, array<string, array<string, mixed>>>, regex?: array<string, string>, sections?: array<string, array<string, array{label: string, tables: list<string>, type_scope?: array<string, string>}>>, tables?: list<string>, likes?: array<string, list<string>>, parts?: array<string, array{owner: string, group: string|null, label: string|null, entries: array<string, array<string, mixed>>}>}
	 */
	private static array $memo = [];

	/**
	 * Accepted extension entries, null until first read.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $extensions = null;

	/**
	 * Extension entries that were refused, entry id => reasons.
	 *
	 * @var array<string, list<string>>
	 */
	private static array $rejected = [];

	/* ------------------------------------------------------------ entries */

	/**
	 * Every entry: the core entries, then the accepted extension entries.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function entries(): array {
		if ( ! isset( self::$memo['entries'] ) ) {
			self::$memo['entries'] = self::ENTRIES + self::extension_entries();
		}

		return self::$memo['entries'];
	}

	/**
	 * One entry by id, or null.
	 *
	 * @param string $id Entry id (`<kind>:<name>`).
	 * @return array<string, mixed>|null
	 */
	public static function entry( string $id ): ?array {
		return self::entries()[ $id ] ?? null;
	}

	/**
	 * The entries of one kind, in declaration order.
	 *
	 * @param string $kind A KINDS value.
	 * @return array<string, array<string, mixed>>
	 */
	public static function entries_of_kind( string $kind ): array {
		if ( ! isset( self::$memo['kind'][ $kind ] ) ) {
			self::$memo['kind'][ $kind ] = array_filter(
				self::entries(),
				static function ( array $e ) use ( $kind ): bool {
					return $e['kind'] === $kind;
				}
			);
		}

		return self::$memo['kind'][ $kind ];
	}

	/**
	 * Entries an add-on or extension declares, after validation; read once per request, none without WordPress loaded.
	 *
	 * Add-only: a refused entry is left out and listed by rejected_extensions() (docs-ai/11-code-rationale.md, "DataRegistry: extension entries").
	 * Uninstall loads no add-on and never sees them: an add-on also declares its uninstall data through HasUninstallTargets.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function extension_entries(): array {
		if ( null !== self::$extensions ) {
			return self::$extensions;
		}

		self::$extensions = [];
		self::$rejected   = [];

		if ( ! function_exists( 'apply_filters' ) ) {
			return self::$extensions;
		}

		/**
		 * Filter the stored data an add-on or another extension declares, so export, import, copy and Sync Fields treat it as declared.
		 *
		 * Entries `<kind>:<name>` with every core entry key; exported ones need `sanitize_import` and may declare a `group`.
		 * They only add: a colliding, overlapping or invalid entry is ignored (docs-ai/11-code-rationale.md, "DataRegistry: extension entries").
		 *
		 * @hook perflocale/data_registry/entries
		 * @param array<string, array<string, mixed>> $entries Entry id => entry. Default: [].
		 */
		$raw        = apply_filters( 'perflocale/data_registry/entries', [] );
		$not_secret = [];

		foreach ( self::credential_named_exports( $raw ) as $id => $name ) {
			/**
			 * Filters whether an exported extension entry whose name looks like a credential holds a secret.
			 *
			 * True refuses the entry, so its value never travels in an export file; return false only for a name that
			 * holds no secret (a `_token_count` counter), and the entry is exported like any other.
			 *
			 * @hook  perflocale/data_registry/is_secret
			 * @since 1.0.7.3
			 *
			 * @param bool   $is_secret Default true.
			 * @param string $name      The entry's name (an option or meta key, or a name pattern).
			 * @param string $id        The entry id (`<kind>:<name>`).
			 * @return bool
			 */
			if ( false === apply_filters( 'perflocale/data_registry/is_secret', true, $name, $id ) ) {
				$not_secret[] = $id;
			}
		}

		$sorted = self::sort_extensions( $raw, $not_secret );

		self::$extensions = $sorted['accepted'];
		self::$rejected   = $sorted['rejected'];

		return self::$extensions;
	}

	/**
	 * The entries of a filter result that export and whose names look like a credential: entry id => name.
	 *
	 * @param mixed $raw What the filter returned.
	 * @return array<string, string>
	 */
	private static function credential_named_exports( $raw ): array {
		$out = [];

		foreach ( is_array( $raw ) ? $raw : [] as $id => $entry ) {
			if ( is_array( $entry ) && null !== ( $entry['export'] ?? null ) && is_string( $entry['name'] ?? null ) && 1 === preg_match( self::CREDENTIAL_NAME_PATTERN, $entry['name'] ) ) {
				$out[ (string) $id ] = $entry['name'];
			}
		}

		return $out;
	}

	/**
	 * Split a filter result into accepted and refused extension entries (stateless; extension_entries() stores it).
	 *
	 * @param mixed        $raw        What the filter returned.
	 * @param list<string> $not_secret Entry ids whose credential-shaped names is_secret declared not secret.
	 * @return array{accepted: array<string, array<string, mixed>>, rejected: array<string, list<string>>}
	 */
	public static function sort_extensions( $raw, array $not_secret = [] ): array {
		$out = [
			'accepted' => [],
			'rejected' => [],
		];

		if ( ! is_array( $raw ) ) {
			$out['rejected']['(filter)'] = [ 'the filter returned ' . gettype( $raw ) . ', not an array' ];

			return $out;
		}

		$labels = [];

		foreach ( $raw as $id => $entry ) {
			$id     = (string) $id;
			$fields = is_array( $entry ) ? self::string_keyed( $entry ) : null;

			if ( null === $fields ) {
				$reasons = [ 'the entry is not an array' ];
			} elseif ( count( $fields ) !== count( (array) $entry ) ) {
				$reasons = [ 'every field name must be a string' ];
			} else {
				$reasons = self::extension_problems( $id, $fields, in_array( $id, $not_secret, true ) );
			}

			// The entries of one group share one label: the first accepted
			// entry sets it.
			$part = null !== $fields && [] === $reasons ? self::part_key( $fields ) : null;

			if ( null !== $part && isset( $fields['group'] ) && is_array( $fields['group'] ) ) {
				$label = self::text( $fields['group']['label'] ?? null );

				if ( isset( $labels[ $part ] ) && $labels[ $part ] !== $label ) {
					$reasons[] = 'group ' . $part . ' already has the label "' . $labels[ $part ] . '"';
				} else {
					$labels[ $part ] = $label;
				}
			}

			if ( null !== $fields && [] === $reasons ) {
				$out['accepted'][ $id ] = $fields;
			} else {
				$out['rejected'][ $id ] = $reasons;
			}
		}

		return $out;
	}

	/**
	 * Extension entries that were refused, entry id => reasons.
	 *
	 * @return array<string, list<string>>
	 */
	public static function rejected_extensions(): array {
		self::extension_entries();

		return self::$rejected;
	}

	/**
	 * Forget every memoised result and the extension entries.
	 *
	 * @internal For tests and for a caller that registered extension entries
	 *     after the first read.
	 * @return void
	 */
	public static function reset(): void {
		self::$memo       = [];
		self::$extensions = null;
		self::$rejected   = [];
	}

	/**
	 * Why an extension entry is refused (empty when it is accepted).
	 *
	 * @param string               $id         Entry id.
	 * @param array<string, mixed> $entry      Entry.
	 * @param bool                 $not_secret Its credential-shaped name was declared not secret.
	 * @return list<string>
	 */
	private static function extension_problems( string $id, array $entry, bool $not_secret = false ): array {
		if ( isset( self::ENTRIES[ $id ] ) ) {
			return [ 'the id is a PerfLocale entry' ];
		}

		$problems = self::validate_entry( $id, $entry );

		foreach ( self::REQUIRED_KEYS as $key ) {
			if ( ! array_key_exists( $key, $entry ) ) {
				return $problems;
			}
		}

		if ( ! in_array( $entry['kind'], self::KINDS, true ) || ! is_string( $entry['name'] ) ) {
			return $problems;
		}

		if ( ! in_array( $entry['kind'], self::EXTENSION_KINDS, true ) ) {
			$problems[] = 'kind ' . $entry['kind'] . ' is not open to extensions';
		}

		if ( 1 !== preg_match( '/^(?:addon:[a-z0-9-]+|ext:[a-z0-9_-]+)$/', self::text( $entry['owner'] ) ) ) {
			$problems[] = 'owner must be addon:<id> or ext:<slug>';
		}

		if ( in_array( $entry['class'], [ 'NAMESPACE', 'FOREIGN', 'LEGACY' ], true ) ) {
			$problems[] = 'class ' . $entry['class'] . ' is not open to extensions';
		}

		$allowed_uninstall = 'cron' === $entry['kind'] ? [ 'always', 'keep' ] : [ 'data', 'keep' ];

		if ( ! in_array( $entry['uninstall'], $allowed_uninstall, true ) ) {
			$problems[] = 'uninstall ' . self::text( $entry['uninstall'] ) . ' is not open to extensions';
		}

		$core_post_meta = array_filter(
			self::ENTRIES,
			static function ( array $e ): bool {
				return 'post_meta' === $e['kind'];
			}
		);

		if ( 'post_meta' === $entry['kind'] && 'never' !== $entry['sync'] && self::never_synced_by( $core_post_meta, self::text( $entry['name'] ) ) ) {
			$problems[] = 'a key of the plugin\'s own meta namespace is never synced (sync must be never)';
		}

		if ( null !== $entry['export'] ) {
			$section = self::section_flags()[ self::text( $entry['export'] ) ] ?? null;

			if ( null === $section || ! $section['live'] || ! $section['extensible'] ) {
				$problems[] = 'section ' . self::text( $entry['export'] ) . ' does not take extension entries';
			}

			if ( ! array_key_exists( 'sanitize_import', $entry ) ) {
				$problems[] = 'an exported extension entry needs sanitize_import, the callable the importer passes each value through';
			}

			if ( ! $not_secret && 1 === preg_match( self::CREDENTIAL_NAME_PATTERN, self::text( $entry['name'] ) ) ) {
				$problems[] = 'the name looks like a credential, and a secret is never exported (not_exported secret; or perflocale/data_registry/is_secret declares the name not secret)';
			}

			if ( self::is_wp_core_name( self::text( $entry['kind'] ), self::text( $entry['name'] ) ) ) {
				$problems[] = 'the name is a WordPress core ' . ( str_ends_with( self::text( $entry['kind'] ), 'option' ) ? 'option' : 'meta key' ) . ', which an extension never exports';
			}
		}

		foreach ( self::ENTRIES as $core_id => $core ) {
			if ( $core['kind'] !== $entry['kind'] || 'NAMESPACE' === $core['class'] ) {
				continue;
			}

			if ( self::patterns_overlap( self::text( $core['name'] ), self::text( $entry['name'] ) ) ) {
				$problems[] = 'the name overlaps ' . $core_id;
			}
		}

		return $problems;
	}

	/**
	 * Whether a name can stand for a WordPress core option or meta key, case-insensitively, as the database compares them.
	 *
	 * @param string $kind Entry kind.
	 * @param string $name Entry name.
	 * @return bool
	 */
	private static function is_wp_core_name( string $kind, string $name ): bool {
		if ( str_ends_with( $kind, 'option' ) ) {
			$core = self::WP_CORE_OPTIONS;
		} elseif ( str_ends_with( $kind, '_meta' ) ) {
			$core = self::WP_CORE_META;
		} else {
			return false;
		}

		// The site's own table prefix when WordPress is loaded, and the default one.
		$db       = $GLOBALS['wpdb'] ?? null;
		$prefix   = is_object( $db ) ? ( get_object_vars( $db )['base_prefix'] ?? null ) : null;
		$prefixes = array_unique( [ 'wp_', is_string( $prefix ) && '' !== $prefix ? $prefix : 'wp_' ] );

		foreach ( $core as $core_name ) {
			foreach ( $prefixes as $p ) {
				if ( self::patterns_overlap( strtolower( str_replace( '{wpdb}', $p, $core_name ) ), strtolower( $name ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Problems of one entry's shape and values (empty when valid); shared by the extension filter and gate rule E3.
	 *
	 * @param string               $id    Entry id.
	 * @param array<string, mixed> $entry Entry.
	 * @return list<string>
	 */
	public static function validate_entry( string $id, array $entry ): array {
		$p = [];

		foreach ( self::REQUIRED_KEYS as $key ) {
			if ( ! array_key_exists( $key, $entry ) ) {
				$p[] = "missing key $key";
			}
		}

		foreach ( array_keys( $entry ) as $key ) {
			if ( ! in_array( $key, self::REQUIRED_KEYS, true ) && ! in_array( $key, self::OPTIONAL_KEYS, true ) ) {
				$p[] = "unknown key $key";
			}
		}

		if ( [] !== $p ) {
			return $p;
		}

		$kind = $entry['kind'];
		$name = $entry['name'];

		if ( ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true ) ) {
			return [ 'unknown kind ' . ( is_string( $kind ) ? $kind : gettype( $kind ) ) ];
		}

		if ( ! is_string( $name ) || '' === $name ) {
			return [ 'name must be a non-empty string' ];
		}

		if ( $id !== $kind . ':' . $name ) {
			$p[] = "id must be $kind:$name";
		}

		if ( preg_match_all( '/\{[a-z0-9]+\}/', $name, $m ) ) {
			foreach ( $m[0] as $ph ) {
				if ( ! isset( self::PLACEHOLDERS[ $ph ] ) ) {
					$p[] = "unknown placeholder $ph";
				}
			}
		}

		if ( ! is_string( $entry['owner'] ) || 1 !== preg_match( '/^(?:core|wc|wp-core|addon:[a-z0-9-]+|ext:[a-z0-9_-]+)$/', $entry['owner'] ) ) {
			$p[] = 'unknown owner';
		}

		$class = $entry['class'];

		if ( ! in_array( $class, self::CLASSES, true ) ) {
			$p[] = 'unknown class';
		}

		$export  = $entry['export'];
		$not_exported = $entry['not_exported'];

		if ( null !== $export && ! isset( self::EXPORT_SECTIONS[ self::text( $export ) ] ) ) {
			$p[] = 'export names no section';
		}

		if ( null !== $not_exported && ! in_array( $not_exported, self::NOT_EXPORTED, true ) ) {
			$p[] = 'unknown not_exported reason';
		}

		if ( ( null === $export ) === ( null === $not_exported ) ) {
			$p[] = 'exactly one of export and not_exported must be set';
		}

		if ( 'SECRET' === $class && null !== $export ) {
			$p[] = 'a SECRET entry is never exported';
		}

		if ( ( 'NAMESPACE' === $class ) !== ( 'namespace' === $not_exported ) ) {
			$p[] = 'class NAMESPACE and not_exported namespace go together';
		}

		$import = $entry['import'];

		if ( null === $export && null !== $import ) {
			$p[] = 'import must be null when the entry is not exported';
		}

		if ( null !== $export ) {
			$p = array_merge( $p, self::import_problems( $import, self::text( $export ) ) );
		}

		if ( ! in_array( $entry['uninstall'], self::UNINSTALL, true ) ) {
			$p[] = 'unknown uninstall value';
		} elseif ( 'last' === $entry['uninstall'] && 'option' !== $kind ) {
			$p[] = 'uninstall last is for options only';
		} elseif ( 'always' === $entry['uninstall'] && ! in_array( $kind, [ 'cron', 'network_option', 'file' ], true ) ) {
			$p[] = 'uninstall always is for cron hooks, network options and files only';
		}

		$want_scope = 'network_option' === $kind ? [ 'network' ] : ( 'user_meta' === $kind ? [ 'network_final' ] : [ 'blog' ] );

		if ( ! in_array( $entry['scope'], $want_scope, true ) ) {
			$p[] = 'scope must be ' . $want_scope[0] . " for kind $kind";
		}

		if ( 'post_meta' === $kind ) {
			if ( ! in_array( $entry['copy'], self::COPY, true ) ) {
				$p[] = 'post_meta needs copy yes, no or if_synced';
			}

			if ( ! in_array( $entry['sync'], self::SYNC, true ) ) {
				$p[] = 'post_meta needs sync never or if_listed';
			}
		} else {
			if ( 'n/a' !== $entry['copy'] ) {
				$p[] = 'copy is n/a for kind ' . $kind;
			}

			if ( 'n/a' !== $entry['sync'] ) {
				$p[] = 'sync is n/a for kind ' . $kind;
			}
		}

		if ( 'cron' === $kind ) {
			if ( ! in_array( $entry['deactivate'], self::DEACTIVATE, true ) ) {
				$p[] = 'cron needs deactivate clear or keep';
			}
		} elseif ( 'option' === $kind ) {
			if ( ! in_array( $entry['deactivate'], [ 'clear', 'n/a' ], true ) ) {
				$p[] = 'option needs deactivate clear or n/a';
			}
		} elseif ( 'n/a' !== $entry['deactivate'] ) {
			$p[] = 'deactivate is n/a for kind ' . $kind;
		}

		if ( ! is_string( $entry['fixture'] ) || 1 !== preg_match( '/^(?:F[0-9]+[a-z]?|none:\S.*)$/', $entry['fixture'] ) ) {
			$p[] = 'fixture must be a step id (F<n>) or none:<reason>';
		}

		if ( ! is_string( $entry['since'] ) || 1 !== preg_match( '/^[0-9]+\.[0-9]+(?:\.[0-9x]+)*$/', $entry['since'] ) ) {
			$p[] = 'since must be a version';
		}

		if ( array_key_exists( 'note', $entry ) && ! is_string( $entry['note'] ) ) {
			$p[] = 'note must be a string';
		}

		if ( array_key_exists( 'sanitize_import', $entry ) && ! is_callable( $entry['sanitize_import'] ) ) {
			$p[] = 'sanitize_import must be callable';
		}

		if ( array_key_exists( 'group', $entry ) ) {
			$p = array_merge( $p, self::group_problems( $entry['group'], $export, $entry['owner'] ) );
		}

		if ( array_key_exists( 'gap', $entry ) && ( ! is_string( $entry['gap'] ) || 1 !== preg_match( '/^G-[0-9]+$/', $entry['gap'] ) || null === $export ) ) {
			$p[] = 'gap must be G-<n> on an exported entry';
		}

		if ( 'table' === $kind && ! isset( self::TABLES[ $name ] ) ) {
			$p[] = 'a table entry needs a TABLES row';
		}

		return $p;
	}

	/**
	 * Problems of an entry's group.
	 *
	 * @param mixed $group  The entry's group value.
	 * @param mixed $export The entry's export section.
	 * @param mixed $owner  The entry's owner.
	 * @return list<string>
	 */
	private static function group_problems( $group, $export, $owner ): array {
		if ( ! is_array( $group ) || [ 'id', 'label' ] !== array_keys( $group ) ) {
			return [ 'group needs exactly id, label' ];
		}

		$p = [];

		if ( ! is_string( $group['id'] ) || 1 !== preg_match( self::GROUP_ID_PATTERN, $group['id'] ) ) {
			$p[] = 'group id must be 1 to 40 lowercase letters, digits, - or _, starting with a letter or digit';
		}

		if ( ! is_string( $group['label'] ) || '' === trim( $group['label'] ) || strlen( $group['label'] ) > self::GROUP_LABEL_MAX_BYTES ) {
			$p[] = 'group label must be a non-empty string of at most ' . self::GROUP_LABEL_MAX_BYTES . ' bytes';
		}

		if ( self::ADDON_SECTION !== $export ) {
			$p[] = 'a group is only for an entry exported into ' . self::ADDON_SECTION;
		}

		if ( ! is_string( $owner ) || 1 !== preg_match( '/^(?:addon:[a-z0-9-]+|ext:[a-z0-9_-]+)$/', $owner ) ) {
			$p[] = 'a group is only for an add-on or extension entry (owner addon:<id> or ext:<slug>)';
		}

		return $p;
	}

	/**
	 * Problems of an exported entry's import rules.
	 *
	 * @param mixed  $import  The entry's import value.
	 * @param string $section The entry's export section.
	 * @return list<string>
	 */
	private static function import_problems( $import, string $section ): array {
		if ( ! is_array( $import ) ) {
			return [ 'an exported entry needs import rules' ];
		}

		$p = [];

		if ( array_keys( $import ) !== [ 'merge', 'replace', 'ids', 'object' ] ) {
			return [ 'import needs exactly merge, replace, ids, object' ];
		}

		if ( ! in_array( $import['merge'], self::IMPORT_MERGE, true ) ) {
			$p[] = 'unknown import merge';
		}

		if ( ! in_array( $import['replace'], self::IMPORT_REPLACE, true ) ) {
			$p[] = 'unknown import replace';
		}

		if ( ! in_array( $import['ids'], self::IMPORT_IDS, true ) ) {
			$p[] = 'unknown import ids';
		}

		if ( null !== $import['object'] && ! in_array( $import['object'], self::IMPORT_OBJECTS, true ) ) {
			$p[] = 'unknown import object';
		}

		if ( ! empty( self::EXPORT_SECTIONS[ $section ]['id_keyed'] ) && 'none' === $import['ids'] ) {
			$p[] = "section $section holds ids: import ids cannot be none";
		}

		return $p;
	}

	/* ------------------------------------------------------------ patterns */

	/**
	 * Whether a name holds a placeholder.
	 *
	 * @param string $pattern Entry name.
	 * @return bool
	 */
	public static function has_placeholder( string $pattern ): bool {
		return 1 === preg_match( '/\{[a-z0-9]+\}/', $pattern );
	}

	/**
	 * EXPORT_SECTIONS typed as its declared shape: each flag may be either boolean, whatever the current list holds.
	 *
	 * @return array<string, array{label: string, live: bool, id_keyed: bool, extensible: bool}>
	 */
	private static function section_flags(): array {
		return self::EXPORT_SECTIONS;
	}

	/**
	 * A string field of an entry: the value when it is a string, '' otherwise (validated entries hold strings there).
	 *
	 * @param mixed $value Field value.
	 * @return string
	 */
	private static function text( $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * An array's members under string keys (an entry's fields).
	 *
	 * @param array<array-key, mixed> $value Array.
	 * @return array<string, mixed>
	 */
	private static function string_keyed( array $value ): array {
		$out = [];

		foreach ( $value as $key => $member ) {
			if ( is_string( $key ) ) {
				$out[ $key ] = $member;
			}
		}

		return $out;
	}

	/**
	 * Anchored regular expression for an entry name.
	 *
	 * @param string $pattern Entry name.
	 * @return string
	 */
	public static function to_regex( string $pattern ): string {
		if ( ! isset( self::$memo['regex'][ $pattern ] ) ) {
			$parts = preg_split( '/(\{[a-z0-9]+\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE );
			$re    = '';

			foreach ( (array) $parts as $part ) {
				$re .= self::PLACEHOLDERS[ $part ] ?? preg_quote( (string) $part, '/' );
			}

			// \z, not $: a name with a trailing newline is another name.
			self::$memo['regex'][ $pattern ] = '/^' . $re . '\z/';
		}

		return self::$memo['regex'][ $pattern ];
	}

	/**
	 * The literal text of a name up to its first placeholder (all of it without one); unescaped, a SQL caller applies esc_like().
	 *
	 * @param string $pattern Entry name.
	 * @return string
	 */
	public static function to_like_prefix( string $pattern ): string {
		$at = strpos( $pattern, '{' );

		return false === $at ? $pattern : substr( $pattern, 0, $at );
	}

	/**
	 * Names that stand for a pattern: two expansions with PLACEHOLDER_SAMPLES (the name itself without a placeholder).
	 *
	 * @param string $pattern Entry name.
	 * @return list<string>
	 */
	public static function sample_names( string $pattern ): array {
		$out = [];

		foreach ( [ 0, 1 ] as $i ) {
			$out[] = (string) preg_replace_callback(
				'/\{[a-z0-9]+\}/',
				static function ( array $m ) use ( $i ): string {
					return self::PLACEHOLDER_SAMPLES[ $m[0] ][ $i ] ?? $m[0];
				},
				$pattern
			);
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether two entry names can stand for the same stored name.
	 *
	 * @param string $a Entry name.
	 * @param string $b Entry name.
	 * @return bool
	 */
	public static function patterns_overlap( string $a, string $b ): bool {
		foreach ( self::sample_names( $b ) as $s ) {
			if ( 1 === preg_match( self::to_regex( $a ), $s ) ) {
				return true;
			}
		}

		foreach ( self::sample_names( $a ) as $s ) {
			if ( 1 === preg_match( self::to_regex( $b ), $s ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The entry a stored name belongs to, or null; NAMESPACE entries never match (a name only they cover is undeclared).
	 *
	 * @param string $kind A KINDS value, or `setting` for a key of
	 *     `perflocale_settings`.
	 * @param string $name Stored name (a transient without its `_transient_`
	 *     prefix, a file relative to the uploads base directory).
	 * @return string|null Entry id.
	 */
	public static function match( string $kind, string $name ): ?string {
		if ( 'setting' === $kind ) {
			return isset( self::SETTINGS[ $name ] ) ? 'setting:' . $name : null;
		}

		foreach ( self::entries_of_kind( $kind ) as $id => $e ) {
			if ( 'NAMESPACE' !== $e['class'] && 1 === preg_match( self::to_regex( self::text( $e['name'] ) ), $name ) ) {
				return $id;
			}
		}

		return null;
	}

	/**
	 * Pairs of entries of one kind that can stand for the same name, and uninstall LIKE prefixes that reach a kept entry.
	 *
	 * Empty on a sound registry (gate rule E10).
	 *
	 * @param array<string, array<string, mixed>>|null $entries Entries to
	 *     check, default the core entries.
	 * @return list<string>
	 */
	public static function overlap_problems( ?array $entries = null ): array {
		$entries = $entries ?? self::ENTRIES;
		$p       = [];
		$ids     = array_keys( $entries );
		$n       = count( $ids );

		for ( $i = 0; $i < $n; $i++ ) {
			$a = $entries[ $ids[ $i ] ];

			if ( 'NAMESPACE' === $a['class'] ) {
				continue;
			}

			for ( $j = $i + 1; $j < $n; $j++ ) {
				$b = $entries[ $ids[ $j ] ];

				if ( $a['kind'] === $b['kind'] && 'NAMESPACE' !== $b['class'] && self::patterns_overlap( self::text( $a['name'] ), self::text( $b['name'] ) ) ) {
					$p[] = $ids[ $i ] . ' overlaps ' . $ids[ $j ];
				}
			}
		}

		foreach ( $entries as $id => $e ) {
			if ( ! in_array( $e['uninstall'], [ 'data', 'always' ], true ) || ! self::has_placeholder( self::text( $e['name'] ) ) ) {
				continue;
			}

			$prefix = self::deletion_prefix( self::text( $e['name'] ) );

			// No sweep runs under the bare namespace.
			if ( null === $prefix && 'file' !== $e['kind'] ) {
				continue;
			}

			foreach ( $entries as $kid => $k ) {
				if ( 'keep' !== $k['uninstall'] || $k['kind'] !== $e['kind'] ) {
					continue;
				}

				foreach ( self::sample_names( self::text( $k['name'] ) ) as $s ) {
					// Files go by listed folder (SiteCleanup::UPLOADS_OWN_DIRS), not by a LIKE prefix: the whole pattern counts.
					if ( 'file' === $e['kind'] ? 1 === preg_match( self::to_regex( self::text( $e['name'] ) ), $s ) : 0 === strpos( $s, (string) $prefix ) ) {
						$p[] = "the uninstall sweep of $id reaches $kid, which uninstall keeps";
						break;
					}
				}
			}
		}

		return $p;
	}

	/* ------------------------------------------------------------ cache flush */

	/**
	 * The transients a cache flush keeps (CacheManager::FLUSH_KEPT_TRANSIENTS): sorted, unescaped LIKE prefixes of core STATE transients.
	 *
	 * Core entries only: an extension's transient under FLUSH_SWEEP_PREFIX is flushed whatever its class.
	 *
	 * @param array<string, array<string, mixed>>|null $entries Entries, default
	 *     the core entries.
	 * @return list<string>
	 */
	public static function flush_kept_transient_prefixes( ?array $entries = null ): array {
		$found = [];

		foreach ( $entries ?? self::ENTRIES as $e ) {
			$prefix = self::to_like_prefix( self::text( $e['name'] ?? null ) );

			if ( 'transient' === ( $e['kind'] ?? null ) && 'STATE' === ( $e['class'] ?? null ) && 0 === strpos( $prefix, self::FLUSH_SWEEP_PREFIX ) ) {
				$found[] = $prefix;
			}
		}

		$found = array_values( array_unique( $found ) );
		$out   = [];

		foreach ( $found as $prefix ) {
			foreach ( $found as $other ) {
				if ( $other !== $prefix && 0 === strpos( $prefix, $other ) ) {
					continue 2;
				}
			}

			$out[] = $prefix;
		}

		sort( $out );

		return $out;
	}

	/**
	 * The transients a cache flush deletes by name under a persistent object cache (CacheManager::FLUSH_DELETED_TRANSIENTS).
	 *
	 * Core transients under FLUSH_SWEEP_PREFIX of a deleted class and without a placeholder, sorted.
	 *
	 * @param array<string, array<string, mixed>>|null $entries Entries, default
	 *     the core entries.
	 * @return list<string>
	 */
	public static function flush_deleted_transient_names( ?array $entries = null ): array {
		$out = [];

		foreach ( $entries ?? self::ENTRIES as $e ) {
			$name = self::text( $e['name'] ?? null );

			if ( 'transient' === ( $e['kind'] ?? null )
				&& 'delete' === ( self::FLUSH_TRANSIENT_CLASSES[ self::text( $e['class'] ?? null ) ] ?? null )
				&& 0 === strpos( $name, self::FLUSH_SWEEP_PREFIX )
				&& ! self::has_placeholder( $name )
			) {
				$out[] = $name;
			}
		}

		$out = array_values( array_unique( $out ) );
		sort( $out );

		return $out;
	}

	/**
	 * What is wrong with a list of kept flush prefixes, one line each; empty when sound (gate rule E13).
	 *
	 * Checks: a transient class with no flush rule, a prefix only one side keeps, a kept prefix that reaches a deleted transient.
	 *
	 * @param array<mixed>                             $kept    The list
	 *     (CacheManager::FLUSH_KEPT_TRANSIENTS).
	 * @param array<string, array<string, mixed>>|null $entries Entries, default
	 *     the core entries.
	 * @return list<string>
	 */
	public static function flush_keep_problems( array $kept, ?array $entries = null ): array {
		$entries = $entries ?? self::ENTRIES;
		$want    = self::flush_kept_transient_prefixes( $entries );
		$have    = [];
		$p       = [];

		foreach ( $kept as $prefix ) {
			if ( is_string( $prefix ) ) {
				$have[] = $prefix;
			}
		}

		foreach ( $entries as $id => $e ) {
			if ( 'transient' === ( $e['kind'] ?? null ) && ! isset( self::FLUSH_TRANSIENT_CLASSES[ self::text( $e['class'] ?? null ) ] ) ) {
				$p[] = "$id has class " . self::text( $e['class'] ?? null ) . ', for which a cache flush has no rule';
			}
		}

		foreach ( array_diff( $want, $have ) as $prefix ) {
			$p[] = "a cache flush deletes $prefix*, which the registry classes STATE: CacheManager::FLUSH_KEPT_TRANSIENTS leaves it out";
		}

		foreach ( array_diff( $have, $want ) as $prefix ) {
			$p[] = "a cache flush keeps $prefix*, which no STATE transient entry declares";
		}

		$all = array_values( array_unique( array_merge( $want, $have ) ) );

		foreach ( $entries as $id => $e ) {
			if ( 'transient' !== ( $e['kind'] ?? null ) || 'delete' !== ( self::FLUSH_TRANSIENT_CLASSES[ self::text( $e['class'] ?? null ) ] ?? null ) ) {
				continue;
			}

			$name = self::text( $e['name'] ?? null );
			$re   = self::to_regex( $name );

			foreach ( $all as $prefix ) {
				$reached = false;

				foreach ( self::sample_names( $name ) as $s ) {
					$reached = $reached || 0 === strpos( $s, $prefix );
				}

				foreach ( array_merge( [ $prefix ], self::sample_names( $prefix . '{token}' ) ) as $s ) {
					$reached = $reached || 1 === preg_match( $re, $s );
				}

				if ( $reached ) {
					$p[] = "the kept prefix $prefix* reaches $id, which a cache flush deletes";
				}
			}
		}

		return $p;
	}

	/* ------------------------------------------------------------ export sections and tables */

	/**
	 * Export sections in screen order, the exporter's section list: label, tables, and type_scope (table => `type`
	 * value) where a section owns only a slice of a shared table.
	 *
	 * @param bool $include_planned Also the sections whose writer is not
	 *     built yet.
	 * @return array<string, array{label: string, tables: list<string>, type_scope?: array<string, string>}>
	 */
	public static function sections( bool $include_planned = false ): array {
		$key = $include_planned ? 'all' : 'live';

		if ( isset( self::$memo['sections'][ $key ] ) ) {
			return self::$memo['sections'][ $key ];
		}

		$out = [];

		foreach ( self::section_flags() as $section => $s ) {
			if ( ! $s['live'] && ! $include_planned ) {
				continue;
			}

			$row   = [
				'label'  => $s['label'],
				'tables' => self::section_tables( $section ),
			];
			$scope = [];

			foreach ( $row['tables'] as $table ) {
				$ts = self::TABLES[ $table ]['sections'][ $section ] ?? null;

				if ( null !== $ts ) {
					$scope[ $table ] = $ts;
				}
			}

			if ( [] !== $scope ) {
				$row['type_scope'] = $scope;
			}

			$out[ $section ] = $row;
		}

		self::$memo['sections'][ $key ] = $out;

		return $out;
	}

	/**
	 * Tables a section carries, in import order.
	 *
	 * @param string $section Section key.
	 * @return list<string>
	 */
	public static function section_tables( string $section ): array {
		$out = [];

		foreach ( self::import_tables() as $table ) {
			if ( array_key_exists( $section, self::TABLES[ $table ]['sections'] ) ) {
				$out[] = $table;
			}
		}

		return $out;
	}

	/**
	 * The slice of a shared table a section owns (value of the table's
	 * `type` column), or null when the section takes the whole table.
	 *
	 * @param string $section Section key.
	 * @param string $table   Table short name.
	 * @return string|null
	 */
	public static function type_scope( string $section, string $table ): ?string {
		return self::TABLES[ $table ]['sections'][ $section ] ?? null;
	}

	/**
	 * Imported tables in import order (dependencies first).
	 *
	 * @return list<string>
	 */
	public static function import_tables(): array {
		if ( ! isset( self::$memo['tables'] ) ) {
			$order = [];

			foreach ( self::TABLES as $table => $t ) {
				if ( null !== $t['import_order'] ) {
					$order[ $table ] = (int) $t['import_order'];
				}
			}

			asort( $order );
			self::$memo['tables'] = array_keys( $order );
		}

		return self::$memo['tables'];
	}

	/**
	 * Every unique key of a table, the primary key first.
	 *
	 * @param string $table Table short name.
	 * @return list<list<string>>
	 */
	public static function unique_keys( string $table ): array {
		return self::TABLES[ $table ]['unique'] ?? [];
	}

	/**
	 * Foreign-key columns: column => parent table, for one table, or for
	 * every imported table that has any (table => column => parent).
	 *
	 * @param string|null $table Table short name, or null for all.
	 * @return array<string, string>|array<string, array<string, string>>
	 * @phpstan-return ($table is null ? array<string, array<string, string>> : array<string, string>)
	 */
	public static function fk_refs( ?string $table = null ): array {
		if ( null !== $table ) {
			$out = [];

			foreach ( self::TABLES[ $table ]['columns'] ?? [] as $col => $class ) {
				if ( 0 === strpos( $class, 'fk:' ) ) {
					$out[ $col ] = substr( $class, 3 );
				}
			}

			return $out;
		}

		$all = [];

		foreach ( self::import_tables() as $t ) {
			$refs = self::fk_refs( $t );

			if ( [] !== $refs ) {
				$all[ $t ] = $refs;
			}
		}

		return $all;
	}

	/**
	 * A table's natural key columns.
	 *
	 * @param string $table Table short name.
	 * @return list<string>
	 */
	public static function natural_key( string $table ): array {
		return self::TABLES[ $table ]['natural_key'] ?? [];
	}

	/**
	 * A table's columns => class, in DDL order.
	 *
	 * @param string $table Table short name.
	 * @return array<string, string>
	 */
	public static function table_columns( string $table ): array {
		return self::TABLES[ $table ]['columns'] ?? [];
	}

	/**
	 * Imported tables with a column that holds a post, term or string id
	 * (object_ref): a bundle with rows in them is gated by the site address.
	 *
	 * @return list<string>
	 */
	public static function object_id_tables(): array {
		return self::tables_with_column_class( 'object_ref:' );
	}

	/**
	 * Imported tables, other than languages, that name a language by id.
	 *
	 * @return list<string>
	 */
	public static function language_ref_tables(): array {
		return self::tables_with_column_class( 'fk:languages' );
	}

	/**
	 * Imported tables with a column whose class starts with $prefix.
	 *
	 * @param string $prefix Column class prefix.
	 * @return list<string>
	 */
	private static function tables_with_column_class( string $prefix ): array {
		$out = [];

		foreach ( self::import_tables() as $table ) {
			foreach ( self::TABLES[ $table ]['columns'] as $class ) {
				if ( 0 === strpos( $class, $prefix ) ) {
					$out[] = $table;
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * Entries a section carries.
	 *
	 * @param string      $section      Section key.
	 * @param string|null $kind         Only this kind, or null for every kind.
	 * @param bool        $include_gaps Also the entries the exporter does not
	 *     carry yet (`gap`).
	 * @return array<string, array<string, mixed>>
	 */
	public static function section_entries( string $section, ?string $kind = null, bool $include_gaps = false ): array {
		$out = [];

		foreach ( self::entries() as $id => $e ) {
			if ( $e['export'] !== $section || ( null !== $kind && $e['kind'] !== $kind ) ) {
				continue;
			}

			if ( ! $include_gaps && isset( $e['gap'] ) ) {
				continue;
			}

			$out[ $id ] = $e;
		}

		return $out;
	}

	/**
	 * Where an exported entry sits in the file: its envelope key, `data.<table>`, or `data.<row list>` (an add-on part's own).
	 *
	 * Null when it is not exported or its kind has no place in the file.
	 *
	 * @param string $id Entry id.
	 * @return string|null
	 */
	public static function transport( string $id ): ?string {
		$e = self::entry( $id );

		if ( null === $e || null === $e['export'] ) {
			return null;
		}

		if ( isset( self::ENVELOPE_KEYS[ $id ] ) ) {
			return self::ENVELOPE_KEYS[ $id ];
		}

		if ( 'table' === $e['kind'] ) {
			return 'data.' . self::text( $e['name'] );
		}

		$kind = self::text( $e['kind'] );

		if ( ! isset( self::ROW_LISTS[ $kind ] ) ) {
			return null;
		}

		$part = self::part_key( $e );

		return 'data.' . ( null === $part ? self::ROW_LISTS[ $kind ] : self::part_member( $part, self::ROW_LISTS[ $kind ] ) );
	}

	/**
	 * The extension entry's `sanitize_import` callable for imported values, or null (core entries use the importer's rules).
	 *
	 * @param string $id Entry id.
	 * @return callable|null
	 */
	public static function import_sanitizer( string $id ): ?callable {
		$fn = self::entry( $id )['sanitize_import'] ?? null;

		return is_callable( $fn ) ? $fn : null;
	}

	/**
	 * The places of the file a section fills, in file order: envelope keys, `data.<table>` lists, then `data.<row list>` lists.
	 *
	 * @param string $section Section key.
	 * @return list<string>
	 */
	public static function section_transports( string $section ): array {
		$envelope = [];

		foreach ( self::section_entries( $section ) as $id => $e ) {
			if ( isset( self::ENVELOPE_KEYS[ $id ] ) ) {
				$envelope[] = self::ENVELOPE_KEYS[ $id ];
			}
		}

		$data = array_map(
			static function ( string $table ): string {
				return 'data.' . $table;
			},
			self::section_tables( $section )
		);

		foreach ( self::section_row_lists( $section ) as $list ) {
			$data[] = 'data.' . $list;
		}

		if ( self::ADDON_SECTION === $section ) {
			foreach ( self::addon_parts() as $part => $p ) {
				if ( null === $p['group'] ) {
					$data = array_merge( $data, self::part_transports( $part ) );
				}
			}
		}

		return array_values( array_unique( array_merge( $envelope, $data ) ) );
	}

	/**
	 * The places of the file one add-on part fills: `data.addon_data/<part>/<row list>`, in ROW_LISTS order.
	 *
	 * @param string $part Part key (addon_parts()).
	 * @return list<string>
	 */
	public static function part_transports( string $part ): array {
		$out = [];

		foreach ( self::part_row_lists( $part ) as $list ) {
			$out[] = 'data.' . self::part_member( $part, $list );
		}

		return $out;
	}

	/**
	 * The shared option and meta row lists a set of sections writes in `data`, in ROW_LISTS order.
	 *
	 * Envelope-key entries and add-on parts excluded (a part has its own lists, part_row_lists()).
	 *
	 * @param string ...$sections Section keys.
	 * @return list<string>
	 */
	public static function section_row_lists( string ...$sections ): array {
		$kinds = [];

		foreach ( $sections as $section ) {
			foreach ( self::section_entries( $section ) as $id => $e ) {
				if ( ! isset( self::ENVELOPE_KEYS[ $id ] ) && isset( self::ROW_LISTS[ self::text( $e['kind'] ) ] ) && null === self::part_key( $e ) ) {
					$kinds[ self::text( $e['kind'] ) ] = true;
				}
			}
		}

		return self::lists_of_kinds( $kinds );
	}

	/**
	 * ROW_LISTS values of a set of kinds, in ROW_LISTS order.
	 *
	 * @param array<string, bool> $kinds Kind => true.
	 * @return list<string>
	 */
	private static function lists_of_kinds( array $kinds ): array {
		$out = [];

		foreach ( self::ROW_LISTS as $kind => $list ) {
			if ( isset( $kinds[ $kind ] ) ) {
				$out[] = $list;
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------ add-on parts */

	/**
	 * The add-on part an entry travels in, `<owner>` or `<owner>/<group id>`; null outside the Add-on data section.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return string|null
	 */
	public static function part_key( array $entry ): ?string {
		if ( self::ADDON_SECTION !== ( $entry['export'] ?? null ) ) {
			return null;
		}

		$owner = self::text( $entry['owner'] ?? null );
		$group = is_array( $entry['group'] ?? null ) ? self::text( $entry['group']['id'] ?? null ) : '';

		return '' === $group ? $owner : $owner . '/' . $group;
	}

	/**
	 * Every add-on part in entry order: part => owner, group id and label (null for the shared checkbox), entries.
	 *
	 * @return array<string, array{owner: string, group: string|null, label: string|null, entries: array<string, array<string, mixed>>}>
	 */
	public static function addon_parts(): array {
		if ( isset( self::$memo['parts'] ) ) {
			return self::$memo['parts'];
		}

		$out = [];

		foreach ( self::section_entries( self::ADDON_SECTION ) as $id => $e ) {
			$part = self::part_key( $e );

			if ( null === $part || ! isset( self::ROW_LISTS[ self::text( $e['kind'] ) ] ) ) {
				continue;
			}

			if ( ! isset( $out[ $part ] ) ) {
				$grouped      = is_array( $e['group'] ?? null );
				$out[ $part ] = [
					'owner'   => self::text( $e['owner'] ),
					'group'   => $grouped ? self::text( $e['group']['id'] ?? null ) : null,
					'label'   => $grouped ? self::text( $e['group']['label'] ?? null ) : null,
					'entries' => [],
				];
			}

			$out[ $part ]['entries'][ $id ] = $e;
		}

		self::$memo['parts'] = $out;

		return $out;
	}

	/**
	 * The parts that have their own checkbox: part => label.
	 *
	 * @return array<string, string>
	 */
	public static function addon_groups(): array {
		$out = [];

		foreach ( self::addon_parts() as $part => $p ) {
			if ( null !== $p['group'] ) {
				$out[ $part ] = (string) $p['label'];
			}
		}

		return $out;
	}

	/**
	 * The row lists one part writes, in ROW_LISTS order.
	 *
	 * @param string $part Part key.
	 * @return list<string>
	 */
	public static function part_row_lists( string $part ): array {
		$kinds = [];

		foreach ( self::addon_parts()[ $part ]['entries'] ?? [] as $e ) {
			$kinds[ self::text( $e['kind'] ) ] = true;
		}

		return self::lists_of_kinds( $kinds );
	}

	/**
	 * The `data` member that holds one row list of one part.
	 *
	 * @param string $part Part key.
	 * @param string $list ROW_LISTS value.
	 * @return string
	 */
	public static function part_member( string $part, string $list ): string {
		return self::ADDON_MEMBER_PREFIX . $part . '/' . $list;
	}

	/**
	 * A `data` member read as an add-on part's row list, [ part, row list ], or null when the name is not one.
	 *
	 * @param string $member Member name.
	 * @return array{0: string, 1: string}|null
	 */
	public static function parse_part_member( string $member ): ?array {
		if ( 1 !== preg_match( '#^' . preg_quote( self::ADDON_MEMBER_PREFIX, '#' ) . '((?:core|wc|wp-core|addon:[a-z0-9-]+|ext:[a-z0-9_-]+)(?:/[a-z0-9][a-z0-9_-]{0,39})?)/([a-z_]+)$#', $member, $m ) ) {
			return null;
		}

		return in_array( $m[2], self::ROW_LISTS, true ) ? [ $m[1], $m[2] ] : null;
	}

	/**
	 * Sections whose rows hold post, term, attachment or form ids.
	 *
	 * @param bool $include_planned Also the planned sections.
	 * @return list<string>
	 */
	public static function id_keyed_sections( bool $include_planned = false ): array {
		$out = [];

		foreach ( self::section_flags() as $section => $s ) {
			if ( $s['id_keyed'] && ( $s['live'] || $include_planned ) ) {
				$out[] = $section;
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------ settings */

	/**
	 * Every key of `perflocale_settings`.
	 *
	 * @return list<string>
	 */
	public static function settings_keys(): array {
		return array_keys( self::SETTINGS );
	}

	/**
	 * Settings keys that hold a credential.
	 *
	 * @return list<string>
	 */
	public static function secret_settings(): array {
		return array_keys( self::SETTINGS, 'secret', true );
	}

	/**
	 * Settings keys of one class (SETTING_CLASSES).
	 *
	 * @param string $setting_class Class.
	 * @return list<string>
	 */
	public static function settings_of_class( string $setting_class ): array {
		return array_keys( self::SETTINGS, $setting_class, true );
	}

	/* ------------------------------------------------------------ uninstall */

	/**
	 * Uninstall values that apply in a mode.
	 *
	 * @param string $mode delete (a full-data uninstall) or preserve.
	 * @return list<string>
	 */
	private static function uninstall_values( string $mode ): array {
		return 'preserve' === $mode ? [ 'always' ] : [ 'data', 'always' ];
	}

	/**
	 * Exact option names the generic option sweep deletes, minus those an uninstall_option_likes() pattern reaches.
	 *
	 * Options deleted last (`perflocale_settings`) are in uninstall_last_options().
	 *
	 * @param string $mode delete or preserve.
	 * @return list<string>
	 */
	public static function uninstall_options( string $mode = 'delete' ): array {
		$likes = self::uninstall_option_likes( $mode );
		$out   = [];

		foreach ( self::entries_of_kind( 'option' ) as $e ) {
			$name = self::text( $e['name'] );

			if ( ! in_array( $e['uninstall'], self::uninstall_values( $mode ), true ) || self::has_placeholder( $name ) ) {
				continue;
			}

			if ( ! self::like_covers_any( $likes, $name ) ) {
				$out[] = $name;
			}
		}

		return $out;
	}

	/**
	 * Options a clean full-data purge deletes last.
	 *
	 * @return list<string>
	 */
	public static function uninstall_last_options(): array {
		$out = [];

		foreach ( self::entries_of_kind( 'option' ) as $e ) {
			if ( 'last' === $e['uninstall'] ) {
				$out[] = self::text( $e['name'] );
			}
		}

		return $out;
	}

	/**
	 * LIKE patterns over the options table that the uninstall sweep deletes, covered ones left out.
	 *
	 * `%` is the only wildcard: the caller escapes each piece between with esc_like(). Transients give value and timeout rows.
	 *
	 * @param string $mode delete or preserve.
	 * @return list<string>
	 */
	public static function uninstall_option_likes( string $mode = 'delete' ): array {
		if ( isset( self::$memo['likes'][ $mode ] ) ) {
			return self::$memo['likes'][ $mode ];
		}

		$likes = [];

		foreach ( self::entries() as $e ) {
			if ( ! in_array( $e['uninstall'], self::uninstall_values( $mode ), true ) ) {
				continue;
			}

			$name = self::text( $e['name'] );
			$stem = self::deletion_prefix( $name );

			if ( null === $stem ) {
				continue;
			}

			$tail = self::has_placeholder( $name ) ? $stem . '%' : $name;

			if ( 'option' === $e['kind'] && self::has_placeholder( $name ) ) {
				$likes[] = $tail;
			} elseif ( 'transient' === $e['kind'] ) {
				$likes[] = '_transient_' . $tail;
				$likes[] = '_transient_timeout_' . $tail;
			} elseif ( 'site_transient' === $e['kind'] ) {
				$likes[] = '_site_transient_' . $tail;
				$likes[] = '_site_transient_timeout_' . $tail;
			}
		}

		self::$memo['likes'][ $mode ] = self::drop_covered_likes( $likes );

		return self::$memo['likes'][ $mode ];
	}

	/**
	 * Exact transient names an uninstall deletes, sorted: with a persistent object cache they live outside wp_options, so
	 * the purge deletes each by name (SiteCleanup).
	 *
	 * @param string $mode delete or preserve.
	 * @return list<string>
	 */
	public static function uninstall_transient_names( string $mode = 'delete' ): array {
		$out = [];

		foreach ( self::entries_of_kind( 'transient' ) as $e ) {
			$name = self::text( $e['name'] );

			if ( in_array( $e['uninstall'], self::uninstall_values( $mode ), true ) && ! self::has_placeholder( $name ) ) {
				$out[] = $name;
			}
		}

		$out = array_values( array_unique( $out ) );
		sort( $out );

		return $out;
	}

	/**
	 * Name prefixes of the `<prefix>{user}` transients a full-data uninstall deletes; the user id completes each name.
	 *
	 * @return list<string>
	 */
	public static function uninstall_user_transient_prefixes(): array {
		$out = [];

		foreach ( self::entries_of_kind( 'transient' ) as $e ) {
			$name   = self::text( $e['name'] );
			$prefix = substr( $name, 0, -strlen( '{user}' ) );

			if ( in_array( $e['uninstall'], self::uninstall_values( 'delete' ), true ) && str_ends_with( $name, '{user}' ) && ! self::has_placeholder( $prefix ) ) {
				$out[] = $prefix;
			}
		}

		sort( $out );

		return $out;
	}

	/**
	 * Literal key prefixes the uninstall sweep deletes from one meta table (`meta_key LIKE <esc_like(prefix)>%`), covered ones left out.
	 *
	 * @param string $meta_type post, term, user or order.
	 * @param bool   $namespace Whether the namespace-wide entry counts (false: the enumerated entries only).
	 * @return list<string>
	 */
	public static function uninstall_meta_likes( string $meta_type, bool $namespace = true ): array {
		$prefixes = [];

		foreach ( self::entries_of_kind( $meta_type . '_meta' ) as $e ) {
			if ( ! $namespace && 'NAMESPACE' === $e['class'] ) {
				continue;
			}

			$stem = self::deletion_prefix( self::text( $e['name'] ) );

			if ( null !== $stem && in_array( $e['uninstall'], [ 'data', 'always' ], true ) && self::has_placeholder( self::text( $e['name'] ) ) ) {
				$prefixes[] = $stem . '%';
			}
		}

		return array_map(
			static function ( string $like ): string {
				return substr( $like, 0, -1 );
			},
			self::drop_covered_likes( $prefixes )
		);
	}

	/**
	 * Exact meta keys the uninstall deletes from one meta table: the entries without a placeholder.
	 *
	 * @param string $meta_type post, term, user or order.
	 * @return list<string>
	 */
	public static function uninstall_meta_keys( string $meta_type ): array {
		$out = [];

		foreach ( self::entries_of_kind( $meta_type . '_meta' ) as $e ) {
			if ( in_array( $e['uninstall'], [ 'data', 'always' ], true ) && ! self::has_placeholder( self::text( $e['name'] ) ) ) {
				$out[] = self::text( $e['name'] );
			}
		}

		return $out;
	}

	/**
	 * Network options (wp_sitemeta) the network uninstall deletes once the sweep completes: `data` ones only in delete mode.
	 *
	 * @param string $mode delete (every site that had data deleted it) or preserve.
	 * @return list<string>
	 */
	public static function network_options( string $mode = 'delete' ): array {
		$out = [];

		foreach ( self::entries_of_kind( 'network_option' ) as $e ) {
			if ( in_array( $e['uninstall'], self::uninstall_values( $mode ), true ) ) {
				$out[] = self::text( $e['name'] );
			}
		}

		return $out;
	}

	/**
	 * The user-meta keys of the plugin's admin preferences, the fixed list of the personal-data export and erase.
	 *
	 * @return list<string>
	 */
	public static function user_meta_keys(): array {
		$out = [];

		foreach ( self::entries_of_kind( 'user_meta' ) as $e ) {
			if ( 'USER' === $e['class'] && ! self::has_placeholder( self::text( $e['name'] ) ) ) {
				$out[] = self::text( $e['name'] );
			}
		}

		return $out;
	}

	/**
	 * Cron hooks cleared on deactivation, or on uninstall.
	 *
	 * @param string $when deactivate or uninstall.
	 * @return list<string>
	 */
	public static function cron_hooks( string $when ): array {
		$out = [];

		foreach ( self::entries_of_kind( 'cron' ) as $e ) {
			if ( self::has_placeholder( self::text( $e['name'] ) ) ) {
				continue;
			}

			if ( 'deactivate' === $when ? 'clear' === $e['deactivate'] : 'always' === $e['uninstall'] ) {
				$out[] = self::text( $e['name'] );
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------ translation copy and Sync Fields */

	/**
	 * Post-meta keys never copied onto a new translation.
	 *
	 * @return list<string>
	 */
	public static function copy_excluded_post_meta(): array {
		return self::post_meta_names( 'copy', 'no', false );
	}

	/**
	 * Post-meta key prefixes never copied onto a new translation (entries with a placeholder, up to it).
	 *
	 * @return list<string>
	 */
	public static function copy_excluded_post_meta_prefixes(): array {
		return self::post_meta_names( 'copy', 'no', true );
	}

	/**
	 * Post-meta keys copied onto a new translation only when Sync Fields lists them.
	 *
	 * @return list<string>
	 */
	public static function copy_if_synced_post_meta(): array {
		return self::post_meta_names( 'copy', 'if_synced', false );
	}

	/**
	 * Post-meta keys Sync Fields never mirrors.
	 *
	 * @return list<string>
	 */
	public static function never_sync_meta(): array {
		return self::post_meta_names( 'sync', 'never', false );
	}

	/**
	 * Whether Sync Fields must refuse a meta key: an entry with sync never, or a key of the plugin's own namespace no entry lists.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function is_never_sync_meta( string $key ): bool {
		return self::never_synced_by( self::entries_of_kind( 'post_meta' ), $key );
	}

	/**
	 * The is_never_sync_meta() check over a given list of post-meta entries.
	 *
	 * @param array<string, array<string, mixed>> $post_meta Post-meta entries.
	 * @param string                              $key       Meta key.
	 * @return bool
	 */
	private static function never_synced_by( array $post_meta, string $key ): bool {
		foreach ( $post_meta as $e ) {
			if ( 'NAMESPACE' !== $e['class'] && 1 === preg_match( self::to_regex( self::text( $e['name'] ) ), $key ) ) {
				return 'never' === $e['sync'];
			}
		}

		// Any other key under a namespace's literal prefix takes its rule (SyncMeta::is_never_synced() is the same check).
		foreach ( $post_meta as $e ) {
			if ( 'NAMESPACE' === $e['class'] && str_starts_with( $key, self::to_like_prefix( self::text( $e['name'] ) ) ) ) {
				return 'never' === $e['sync'];
			}
		}

		return false;
	}

	/**
	 * Post-meta entry names (or prefixes) with one value of a field.
	 *
	 * @param string $field    copy or sync.
	 * @param string $value    Wanted value.
	 * @param bool   $prefixes True: the prefixes of pattern entries; false: the exact names.
	 * @return list<string>
	 */
	private static function post_meta_names( string $field, string $value, bool $prefixes ): array {
		$out = [];

		foreach ( self::entries_of_kind( 'post_meta' ) as $e ) {
			$name = self::text( $e['name'] );

			if ( 'NAMESPACE' === $e['class'] || $e[ $field ] !== $value || self::has_placeholder( $name ) !== $prefixes ) {
				continue;
			}

			$out[] = $prefixes ? self::to_like_prefix( $name ) : $name;
		}

		return $out;
	}

	/* ------------------------------------------------------------ round trip */

	/**
	 * Entries an export and import round trip does not bring back: not exported (or `gap`) and not DERIVED.
	 *
	 * The round-trip report prints the list so each loss is visible and owned.
	 *
	 * @return list<string> Entry ids.
	 */
	public static function expected_loss(): array {
		$out = [];

		foreach ( self::entries() as $id => $e ) {
			if ( in_array( $e['class'], [ 'DERIVED', 'NAMESPACE', 'FOREIGN', 'LEGACY' ], true ) ) {
				continue;
			}

			if ( null === $e['export'] || isset( $e['gap'] ) ) {
				$out[] = $id;
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------ helpers */

	/**
	 * Whether one of the LIKE patterns matches a name (`%` the only wildcard).
	 *
	 * @param array<int, string> $likes LIKE patterns.
	 * @param string             $name  Name.
	 * @return bool
	 */
	private static function like_covers_any( array $likes, string $name ): bool {
		foreach ( $likes as $like ) {
			$re = '/^' . str_replace( '%', '.*', preg_quote( $like, '/' ) ) . '$/s';

			if ( 1 === preg_match( $re, $name ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The literal prefix an uninstall or flush may delete under for an entry name (its name when it has no placeholder);
	 * null when that prefix is the bare namespace, which proves nothing is PerfLocale's. Every cache group name starts
	 * `perflocale`, so the groups' prefix is `perflocale_perflocale_` (with the delimiter: `perflocale_perflocalex` is not ours).
	 *
	 * @param string $name Entry name.
	 * @return string|null
	 */
	public static function deletion_prefix( string $name ): ?string {
		$stem = str_starts_with( $name, 'perflocale_{group}_' ) ? 'perflocale_perflocale_' : self::to_like_prefix( $name );

		return in_array( ltrim( $stem, '_' ), [ '', 'perflocale_' ], true ) ? null : $stem;
	}

	/**
	 * WP-Cron hooks an uninstall clears: the plugin's own listed names, and `<prefix>%` for a listed pattern (an
	 * extension's hooks are its own to clear).
	 *
	 * @return list<string>
	 */
	public static function uninstall_cron_hooks(): array {
		$out = [];

		foreach ( self::ENTRIES as $e ) {
			$name = self::text( $e['name'] );
			$stem = self::deletion_prefix( $name );

			if ( null !== $stem && 'cron' === $e['kind'] && 'always' === $e['uninstall'] ) {
				$out[] = self::has_placeholder( $name ) ? $stem . '%' : $name;
			}
		}

		return self::drop_covered_likes( $out );
	}

	/**
	 * Name prefixes of the patterned transients a cache flush deletes (TransientSweep::FLUSH_DELETED_PREFIXES), sorted.
	 *
	 * @param array<string, array<string, mixed>>|null $entries Entries, default the core entries.
	 * @return list<string>
	 */
	public static function flush_deleted_transient_prefixes( ?array $entries = null ): array {
		$out = [];

		foreach ( $entries ?? self::ENTRIES as $e ) {
			$name = self::text( $e['name'] ?? null );
			$stem = self::deletion_prefix( $name );

			if ( null !== $stem
				&& 'transient' === ( $e['kind'] ?? null )
				&& 'delete' === ( self::FLUSH_TRANSIENT_CLASSES[ self::text( $e['class'] ?? null ) ] ?? null )
				&& self::has_placeholder( $name )
			) {
				$out[] = $stem . '%';
			}
		}

		$out = array_map( static fn( string $like ): string => substr( $like, 0, -1 ), self::drop_covered_likes( $out ) );
		sort( $out );

		return $out;
	}

	/**
	 * Drop duplicates and the LIKE patterns another trailing-`%` pattern covers, in first-seen order.
	 *
	 * @param array<int, string> $likes LIKE patterns.
	 * @return list<string>
	 */
	private static function drop_covered_likes( array $likes ): array {
		$likes = array_values( array_unique( $likes ) );
		$out   = [];

		foreach ( $likes as $like ) {
			$covered = false;

			foreach ( $likes as $other ) {
				if ( $other === $like || '%' !== substr( $other, -1 ) ) {
					continue;
				}

				$stem = substr( $other, 0, -1 );

				if ( false === strpos( $stem, '%' ) && 0 === strpos( $like, $stem ) ) {
					$covered = true;
					break;
				}
			}

			if ( ! $covered ) {
				$out[] = $like;
			}
		}

		return $out;
	}
}
