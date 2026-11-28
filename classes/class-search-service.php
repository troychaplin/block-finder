<?php
/**
 * Search service: owns the block-search query, parse, and cache pipeline.
 *
 * The REST controller (and any future CLI / popular-blocks endpoint / templates
 * source) talks to this class instead of running queries directly. Keeping the
 * pipeline in one place means one definition of "what counts as a block instance"
 * and one cache strategy across the plugin.
 *
 * @package Block_Finder
 */

namespace Block_Finder;

use WP_Block_Patterns_Registry;

/**
 * Service that runs block searches against post content with parse + cache support.
 */
class Search_Service {

	/**
	 * Search-result cache TTL.
	 *
	 * @var int
	 */
	const CACHE_EXPIRATION = HOUR_IN_SECONDS;

	/**
	 * Transient key prefix.
	 *
	 * @var string
	 */
	const CACHE_PREFIX = 'block_finder_';

	/**
	 * Option holding the cache generation. Every cache key includes it, so bumping
	 * it invalidates every cached search at once. Old entries are orphaned and
	 * expire on their own TTL (core's daily cron purges expired transients).
	 *
	 * Unlike deleting transient rows from wp_options, this also works when a
	 * persistent object cache stores the transients.
	 *
	 * @var string
	 */
	const GENERATION_OPTION = 'block_finder_cache_generation';

	/**
	 * Bump this when search semantics change. Old cached entries are then
	 * naturally orphaned (different hash) and evicted by their TTL.
	 *
	 * @var int
	 */
	const CACHE_VERSION = 2;

	/**
	 * Valid search target: a block name as accepted by register_block_type()
	 * (`namespace/name`), or a namespace wildcard (`namespace/*`).
	 *
	 * @var string
	 */
	const TARGET_PATTERN = '^[a-z0-9-]+/(?:[a-z0-9-]+|\\*)$';

	/**
	 * Posts whose content is loaded per query. Candidate IDs are fetched first, then
	 * content in chunks of this size, so memory stays bounded on large sites.
	 *
	 * @var int
	 */
	const QUERY_CHUNK_SIZE = 200;

	/**
	 * Above this many matching pattern slugs, the SQL prefilter falls back to matching
	 * any pattern reference rather than one LIKE clause per slug.
	 *
	 * @var int
	 */
	const MAX_PATTERN_NEEDLES = 50;

	/**
	 * Reference types followed only when a search opts in, mapped to the block that
	 * references them and the attribute holding the reference.
	 *
	 * @var array<string, array{block: string, attr: string}>
	 */
	const OPT_IN_REFERENCES = array(
		'wp_block'         => array(
			'block' => 'core/block',
			'attr'  => 'ref',
		),
		'wp_template_part' => array(
			'block' => 'core/template-part',
			'attr'  => 'slug',
		),
		'wp_navigation'    => array(
			'block' => 'core/navigation',
			'attr'  => 'ref',
		),
	);

	/**
	 * Whether the search in progress follows synced pattern, template part and
	 * navigation references. Registered pattern (`core/pattern`) references are
	 * always followed.
	 *
	 * @var bool
	 */
	private $follow_references = false;

	/**
	 * Attribute values instances must match for the search in progress, keyed by
	 * attribute name (dot paths reach into objects, e.g. `layout.type`).
	 *
	 * @var array<string, mixed>
	 */
	private $attribute_filter = array();

	/**
	 * Block style instances must use for the search in progress, or '' for any.
	 *
	 * @var string
	 */
	private $style_filter = '';

	/**
	 * Memo key prefix for the search in progress: cache generation plus registry
	 * signature, computed once per search() call.
	 *
	 * @var string
	 */
	private $memo_scope = '';

	/**
	 * Per-request memo of references that contain a block, keyed by memo scope,
	 * block and follow mode.
	 *
	 * @var array<string, array<string, string[]>>
	 */
	private $references_containing = array();

	/**
	 * Per-request memo of loaded reference content, keyed by memo scope and reference key.
	 *
	 * @var array<string, array{content: string, title: string}|null>
	 */
	private $reference_cache = array();

	/**
	 * Register the cache-invalidation hooks. Call once at bootstrap.
	 */
	public function init() {
		add_action( 'save_post', array( $this, 'invalidate_cache_for_post' ) );
		add_action( 'deleted_post', array( $this, 'invalidate_cache_for_post' ) );
		add_action( 'trashed_post', array( $this, 'invalidate_cache_for_post' ) );
		add_action( 'untrashed_post', array( $this, 'invalidate_cache_for_post' ) );

		// Block widgets live in options rather than posts.
		add_action( 'update_option_widget_block', array( $this, 'invalidate_all_cache' ) );
		add_action( 'update_option_sidebars_widgets', array( $this, 'invalidate_all_cache' ) );

		// Code changes can add, remove, or rewrite registered blocks, patterns and templates.
		add_action( 'switch_theme', array( $this, 'invalidate_all_cache' ) );
		add_action( 'activated_plugin', array( $this, 'invalidate_all_cache' ) );
		add_action( 'deactivated_plugin', array( $this, 'invalidate_all_cache' ) );
		add_action( 'upgrader_process_complete', array( $this, 'invalidate_all_cache' ) );
	}

	/**
	 * Run a block search across the requested sources, returning the parsed result set.
	 *
	 * Reads from / writes to the transient cache transparently. Callers do not
	 * touch the cache directly.
	 *
	 * @param string   $block       Block name (e.g. core/paragraph).
	 * @param string   $post_type   Post type slug or "all" (only used for the "posts" source).
	 * @param string[] $post_status Statuses to include for post-based sources (publish, draft, pending, future, private).
	 * @param string[] $sources           Subset of: posts, patterns, templates, parts, navigation, widgets. Defaults to ["posts"].
	 * @param bool     $follow_references Also find the block inside synced patterns, template parts
	 *                                    and navigation menus that the content references.
	 * @param array    $filters {
	 *     Optional. Only count instances that match these.
	 *
	 *     @type array<string, mixed> $attributes Attribute values, keyed by name or dot path.
	 *     @type string               $style      Block style name (the `is-style-*` class).
	 * }
	 * @return array
	 */
	public function search( $block, $post_type, $post_status, $sources = array( 'posts' ), $follow_references = false, $filters = array() ) {
		if ( empty( $sources ) ) {
			return array();
		}

		$this->follow_references = (bool) $follow_references;
		$this->attribute_filter  = (array) ( $filters['attributes'] ?? array() );
		$this->style_filter      = (string) ( $filters['style'] ?? '' );
		ksort( $this->attribute_filter );
		$this->memo_scope = $this->get_generation() . '|' . $this->get_registry_signature();

		$cache_key = $this->get_cache_key( $block, $post_type, $post_status, $sources );
		$results   = get_transient( $cache_key );

		if ( false === $results ) {
			$results = array();

			/**
			 * Filters the list of sources to search for the current request.
			 *
			 * Third-party code can register additional sources by hooking this and
			 * appending custom keys, then handling them via `block_finder_results`.
			 *
			 * @param string[] $sources Sources to search.
			 * @param string   $block   Block name being searched for.
			 */
			$sources = apply_filters( 'block_finder_sources', $sources, $block );

			if ( in_array( 'posts', $sources, true ) ) {
				$results = array_merge( $results, $this->search_posts( $block, $post_type, $post_status ) );
			}
			if ( in_array( 'patterns', $sources, true ) ) {
				$results = array_merge( $results, $this->search_patterns( $block, $post_status ) );
			}
			if ( in_array( 'templates', $sources, true ) ) {
				$results = array_merge( $results, $this->search_templates( $block, 'wp_template' ) );
			}
			if ( in_array( 'parts', $sources, true ) ) {
				$results = array_merge( $results, $this->search_templates( $block, 'wp_template_part' ) );
			}
			if ( in_array( 'navigation', $sources, true ) ) {
				$results = array_merge( $results, $this->search_navigation( $block, $post_status ) );
			}
			if ( in_array( 'widgets', $sources, true ) ) {
				$results = array_merge( $results, $this->search_widgets( $block ) );
			}

			/**
			 * Filters the assembled result set before it's cached and returned.
			 *
			 * @param array    $results     Result rows merged across all sources.
			 * @param string   $block       Block name searched for.
			 * @param string   $post_type   Post type slug or "all".
			 * @param string[] $post_status Statuses included.
			 * @param string[] $sources           Sources included.
			 * @param bool     $follow_references Whether references were followed.
			 */
			$results = apply_filters( 'block_finder_results', $results, $block, $post_type, $post_status, $sources, $this->follow_references );

			set_transient( $cache_key, $results, self::CACHE_EXPIRATION );
		}

		return $results;
	}

	/**
	 * Invalidate cached searches when a post changes. Autosaves and revisions are ignored.
	 *
	 * @param int $post_id Post ID.
	 */
	public function invalidate_cache_for_post( $post_id ) {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		$this->invalidate_all_cache();
	}

	/**
	 * Invalidate every cached search by bumping the cache generation.
	 */
	public function invalidate_all_cache() {
		update_option( self::GENERATION_OPTION, $this->get_generation() + 1, false );
	}

	/**
	 * Current cache generation.
	 *
	 * @return int
	 */
	private function get_generation() {
		return (int) get_option( self::GENERATION_OPTION, 0 );
	}

	/**
	 * Database-level search for posts containing the given block, parsed for nesting context.
	 *
	 * @param string   $block       Block name (e.g. core/paragraph).
	 * @param string   $post_type   Post type slug or "all".
	 * @param string[] $post_status Statuses to include (publish, draft, pending, future, private).
	 * @return array
	 */
	private function search_posts( $block, $post_type, $post_status ) {
		$post_types = 'all' === $post_type ? Post_Types::get_editor_post_type_names() : array( $post_type );
		$results    = array();

		foreach ( $this->query_candidate_posts( $post_types, $post_status, $block ) as $post ) {
			$instances = $this->find_block_instances( $post->post_content, $block );
			if ( empty( $instances ) ) {
				continue;
			}

			$results[] = array(
				'id'              => $post->ID,
				'title'           => $post->post_title ? $post->post_title : __( 'No title available', 'block-finder' ),
				'source'          => 'post',
				'post_type'       => $post->post_type,
				'status'          => $post->post_status,
				'edit_link'       => get_edit_post_link( $post->ID, 'raw' ),
				'view_link'       => get_permalink( $post->ID ),
				'block_instances' => $instances,
			);
		}

		return $results;
	}

	/**
	 * Yield posts whose content may contain the block, ordered by title.
	 *
	 * Matching IDs are fetched first, then content in chunks of QUERY_CHUNK_SIZE. The
	 * LIKE prefilter can over-match (e.g. `wp:group` also matches `wp:group-x`); callers
	 * confirm each candidate by parsing it.
	 *
	 * @param string[] $post_types  Post types to search.
	 * @param string[] $post_status Statuses to include.
	 * @param string   $block       Block name.
	 * @return \Generator<object> Rows with ID, post_title, post_content, post_status, post_type.
	 */
	private function query_candidate_posts( $post_types, $post_status, $block ) {
		global $wpdb;

		if ( empty( $post_types ) || empty( $post_status ) ) {
			return;
		}

		$needles             = $this->get_content_needles( $block );
		$type_placeholders   = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$status_placeholders = implode( ', ', array_fill( 0, count( $post_status ), '%s' ) );
		$like_clauses        = implode( ' OR ', array_fill( 0, count( $needles ), 'post_content LIKE %s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Placeholder lists are built from array_fill() above.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type IN ($type_placeholders)
				AND post_status IN ($status_placeholders)
				AND ( $like_clauses )
				ORDER BY post_title ASC, ID ASC",
				array_merge( $post_types, $post_status, $needles )
			)
		);

		foreach ( array_chunk( $ids, self::QUERY_CHUNK_SIZE ) as $chunk ) {
			$id_placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$rows            = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_title, post_content, post_status, post_type
					FROM {$wpdb->posts}
					WHERE ID IN ($id_placeholders)",
					$chunk
				),
				OBJECT_K
			);

			// Re-apply the title ordering from the ID query.
			foreach ( $chunk as $id ) {
				if ( isset( $rows[ $id ] ) ) {
					yield $rows[ $id ];
				}
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Placeholder lists are built from array_fill() above.
	}

	/**
	 * LIKE needles for the SQL prefilter.
	 *
	 * Matches the block's serialized comment (core blocks are serialized without the
	 * `core/` prefix, but the parser also accepts the explicit form), plus references to
	 * the patterns, synced patterns, template parts and navigation menus that contain the
	 * block. Attributes are serialized with unescaped slashes by both the JS and PHP
	 * serializers. Needles may over-match (e.g. `"ref":12` matches `"ref":123`); callers
	 * confirm candidates by parsing.
	 *
	 * @param string $block Block name.
	 * @return string[]
	 */
	private function get_content_needles( $block ) {
		global $wpdb;

		if ( self::is_wildcard( $block ) ) {
			$namespace = self::get_wildcard_namespace( $block );

			// Core blocks are serialized without a namespace, which LIKE can't tell apart
			// from other blocks, so `core/*` has to consider every post containing blocks.
			$needles = array(
				'core' === $namespace
					? '%<!-- wp:%'
					: '%<!-- wp:' . $wpdb->esc_like( $namespace . '/' ) . '%',
			);
		} else {
			$needles = array( '%<!-- wp:' . $wpdb->esc_like( $block ) . '%' );

			if ( str_starts_with( $block, 'core/' ) ) {
				$needles[] = '%<!-- wp:' . $wpdb->esc_like( substr( $block, strlen( 'core/' ) ) ) . '%';
			}
		}

		$comment = array(
			'pattern'          => 'pattern',
			'wp_block'         => 'block ',
			'wp_template_part' => 'template-part',
			'wp_navigation'    => 'navigation ',
		);

		foreach ( $this->get_references_containing( $block ) as $type => $ids ) {
			if ( empty( $ids ) ) {
				continue;
			}

			$prefix = '%<!-- wp:' . $comment[ $type ] . '%';

			if ( count( $ids ) > self::MAX_PATTERN_NEEDLES ) {
				$needles[] = $prefix;
				continue;
			}

			foreach ( $ids as $id ) {
				switch ( $type ) {
					case 'pattern':
						$needles[] = $prefix . $wpdb->esc_like( '"' . $id . '"' ) . '%';
						break;
					case 'wp_template_part':
						// Template part IDs are `theme//slug`; content references the slug.
						$slug      = substr( (string) strrchr( $id, '/' ), 1 );
						$needles[] = $prefix . $wpdb->esc_like( '"slug":"' . $slug . '"' ) . '%';
						break;
					default:
						$needles[] = $prefix . $wpdb->esc_like( '"ref":' . $id ) . '%';
				}
			}
		}

		return $needles;
	}

	/**
	 * References that contain the block, directly or through nested references.
	 *
	 * Registered patterns are always considered; synced patterns, template parts and
	 * navigation menus only when the search follows references.
	 *
	 * @param string $block Block name.
	 * @return array<string, string[]> Reference IDs keyed by type (pattern, wp_block, wp_template_part, wp_navigation).
	 */
	private function get_references_containing( $block ) {
		// Keyed so content edits and registrations later in the request are seen.
		$memo_key = implode( '|', array( $this->memo_scope, $block, (int) $this->follow_references ) );
		if ( isset( $this->references_containing[ $memo_key ] ) ) {
			return $this->references_containing[ $memo_key ];
		}

		$candidates = array(
			'pattern' => wp_list_pluck( WP_Block_Patterns_Registry::get_instance()->get_all_registered(), 'name' ),
		);

		if ( $this->follow_references ) {
			foreach ( array( 'wp_block', 'wp_navigation' ) as $post_type ) {
				$candidates[ $post_type ] = array_map(
					'strval',
					get_posts(
						array(
							'post_type'        => $post_type,
							'post_status'      => 'publish',
							'posts_per_page'   => -1,
							'fields'           => 'ids',
							'no_found_rows'    => true,
							'suppress_filters' => true,
						)
					)
				);
			}
			$candidates['wp_template_part'] = wp_list_pluck( get_block_templates( array(), 'wp_template_part' ), 'id' );
		}

		$memo   = array();
		$result = array();

		foreach ( $candidates as $type => $ids ) {
			$result[ $type ] = array();
			foreach ( $ids as $id ) {
				if ( '' !== (string) $id && $this->reference_contains( $type . ':' . $id, $block, $memo, array() ) ) {
					$result[ $type ][] = (string) $id;
				}
			}
		}

		$this->references_containing[ $memo_key ] = $result;

		return $result;
	}

	/**
	 * Whether a referenced entity contains the block.
	 *
	 * @param string              $key      Reference key, `{type}:{id}`.
	 * @param string              $block    Block name.
	 * @param array<string, bool> $memo     Results so far, by key (by reference).
	 * @param array<string, bool> $visiting Keys on the current reference path, for cycle protection.
	 * @return bool
	 */
	private function reference_contains( $key, $block, &$memo, $visiting ) {
		if ( isset( $memo[ $key ] ) ) {
			return $memo[ $key ];
		}
		if ( isset( $visiting[ $key ] ) ) {
			return false;
		}

		$loaded = $this->load_reference( $key );
		if ( ! $loaded ) {
			$memo[ $key ] = false;
			return false;
		}

		$visiting[ $key ] = true;
		$memo[ $key ]     = $this->blocks_contain( parse_blocks( $loaded['content'] ), $block, $memo, $visiting );

		return $memo[ $key ];
	}

	/**
	 * Whether parsed blocks contain the block, following references.
	 *
	 * @param array               $blocks   Parsed blocks.
	 * @param string              $block    Block name.
	 * @param array<string, bool> $memo     Reference results so far (by reference).
	 * @param array<string, bool> $visiting Reference keys on the current path.
	 * @return bool
	 */
	private function blocks_contain( $blocks, $block, &$memo, $visiting ) {
		foreach ( $blocks as $parsed ) {
			if ( empty( $parsed['blockName'] ) ) {
				continue;
			}
			if ( self::block_name_matches( $parsed['blockName'], $block ) ) {
				return true;
			}

			$key = $this->get_reference_key( $parsed );
			if ( $key && $this->reference_contains( $key, $block, $memo, $visiting ) ) {
				return true;
			}

			if ( ! empty( $parsed['innerBlocks'] ) && $this->blocks_contain( $parsed['innerBlocks'], $block, $memo, $visiting ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Reference key (`{type}:{id}`) for a parsed block that points at other content.
	 *
	 * `core/pattern` is always followed; `core/block`, `core/template-part` and
	 * `core/navigation` only when the search follows references.
	 *
	 * @param array $parsed Parsed block.
	 * @return string|null
	 */
	private function get_reference_key( $parsed ) {
		$attrs = $parsed['attrs'] ?? array();

		if ( 'core/pattern' === $parsed['blockName'] ) {
			return empty( $attrs['slug'] ) ? null : 'pattern:' . $attrs['slug'];
		}

		if ( ! $this->follow_references ) {
			return null;
		}

		foreach ( self::OPT_IN_REFERENCES as $type => $reference ) {
			if ( $reference['block'] !== $parsed['blockName'] || empty( $attrs[ $reference['attr'] ] ) ) {
				continue;
			}

			if ( 'wp_template_part' === $type ) {
				$theme = ! empty( $attrs['theme'] ) ? $attrs['theme'] : get_stylesheet();
				return $type . ':' . $theme . '//' . $attrs['slug'];
			}

			return $type . ':' . (int) $attrs[ $reference['attr'] ];
		}

		return null;
	}

	/**
	 * Load the content and title of a referenced entity.
	 *
	 * Synced patterns and navigation menus must be published, as that's all core renders.
	 *
	 * @param string $key Reference key, `{type}:{id}`.
	 * @return array{content: string, title: string}|null
	 */
	private function load_reference( $key ) {
		$memo_key = $this->memo_scope . '|' . $key;
		if ( array_key_exists( $memo_key, $this->reference_cache ) ) {
			return $this->reference_cache[ $memo_key ];
		}

		list( $type, $id ) = explode( ':', $key, 2 );
		$loaded            = null;

		switch ( $type ) {
			case 'pattern':
				$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( $id );
				if ( ! empty( $pattern['content'] ) ) {
					$loaded = array(
						'content' => $pattern['content'],
						'title'   => $pattern['title'] ?? $id,
					);
				}
				break;

			case 'wp_template_part':
				$template = get_block_template( $id, 'wp_template_part' );
				if ( $template && ! empty( $template->content ) ) {
					$loaded = array(
						'content' => $template->content,
						'title'   => $template->title ? $template->title : $template->slug,
					);
				}
				break;

			default:
				$post = get_post( (int) $id );
				if ( $post && $type === $post->post_type && 'publish' === $post->post_status && '' !== $post->post_content ) {
					$loaded = array(
						'content' => $post->post_content,
						'title'   => $post->post_title,
					);
				}
		}

		$this->reference_cache[ $memo_key ] = $loaded;

		return $loaded;
	}

	/**
	 * Search across patterns. Covers both user-saved synced patterns (`wp_block`
	 * posts) and theme- / plugin-registered patterns from `WP_Block_Patterns_Registry`.
	 *
	 * @param string   $block       Block name.
	 * @param string[] $post_status Statuses to include for the user-saved side.
	 * @return array
	 */
	private function search_patterns( $block, $post_status ) {
		$results = array_merge(
			$this->search_synced_patterns( $block, $post_status ),
			$this->search_registered_patterns( $block )
		);

		// Stable alphabetical ordering across both sources.
		usort( $results, static fn( $a, $b ) => strcmp( $a['title'], $b['title'] ) );

		return $results;
	}

	/**
	 * Database-level search for user-saved synced patterns (`wp_block` post type).
	 *
	 * @param string   $block       Block name.
	 * @param string[] $post_status Statuses to include.
	 * @return array
	 */
	private function search_synced_patterns( $block, $post_status ) {
		$results = array();

		foreach ( $this->query_candidate_posts( array( 'wp_block' ), $post_status, $block ) as $post ) {
			$instances = $this->find_block_instances( $post->post_content, $block );
			if ( empty( $instances ) ) {
				continue;
			}

			$results[] = array(
				'id'              => $post->ID,
				'title'           => $post->post_title ? $post->post_title : __( 'No title available', 'block-finder' ),
				'source'          => 'pattern',
				'post_type'       => 'wp_block',
				'status'          => $post->post_status,
				'edit_link'       => get_edit_post_link( $post->ID, 'raw' ),
				'view_link'       => '',
				'block_instances' => $instances,
			);
		}

		return $results;
	}

	/**
	 * Search theme- and plugin-registered patterns via `WP_Block_Patterns_Registry`.
	 *
	 * These are PHP/JSON-registered patterns (the bulk of what shows up in the editor's
	 * pattern picker for a modern block theme). They don't live in `wp_posts`, so they
	 * aren't covered by the synced-pattern query above.
	 *
	 * @param string $block Block name.
	 * @return array
	 */
	private function search_registered_patterns( $block ) {
		$registry     = WP_Block_Patterns_Registry::get_instance();
		$entries      = $registry->get_all_registered();
		$patterns_url = add_query_arg( 'p', '/pattern', admin_url( 'site-editor.php' ) );
		$results      = array();

		foreach ( $entries as $entry ) {
			if ( empty( $entry['name'] ) ) {
				continue;
			}

			// `get_registered()` lazy-loads content for file-based patterns. The bare
			// entry in `get_all_registered()` doesn't always carry the content yet.
			$pattern = $registry->get_registered( $entry['name'] );
			if ( empty( $pattern['content'] ) ) {
				continue;
			}

			$instances = $this->find_block_instances( $pattern['content'], $block );
			if ( empty( $instances ) ) {
				continue;
			}

			$results[] = array(
				'id'              => $entry['name'],
				'title'           => $pattern['title'] ?? $entry['name'],
				'source'          => 'pattern',
				'post_type'       => '',
				'status'          => 'publish',
				'edit_link'       => $patterns_url,
				'view_link'       => '',
				'block_instances' => $instances,
			);
		}

		return $results;
	}

	/**
	 * Search block themes' templates or template parts (both file-based and DB-based).
	 *
	 * @param string $block Block name.
	 * @param string $type  Either "wp_template" or "wp_template_part".
	 * @return array
	 */
	private function search_templates( $block, $type ) {
		$templates    = get_block_templates( array(), $type );
		$results      = array();
		$source_label = 'wp_template_part' === $type ? 'part' : 'template';

		// Templates are few enough (dozens at most) that parsing every one is fine, and
		// many modern themes (TT24, TT25) put all their real content inside theme-registered
		// patterns — so a strpos pre-filter on the target block name would miss them.
		foreach ( $templates as $template ) {
			if ( empty( $template->content ) ) {
				continue;
			}

			$instances = $this->find_block_instances( $template->content, $block );
			if ( empty( $instances ) ) {
				continue;
			}

			// Site Editor route format used since WordPress 6.7: ?p=/{post type}/{id}&canvas=edit.
			$edit_link = add_query_arg(
				array(
					'p'      => '/' . $type . '/' . $template->id,
					'canvas' => 'edit',
				),
				admin_url( 'site-editor.php' )
			);

			$results[] = array(
				'id'              => $template->id,
				'title'           => $template->title ? $template->title : $template->slug,
				'source'          => $source_label,
				'post_type'       => $type,
				'status'          => $template->status ?? 'publish',
				'edit_link'       => $edit_link,
				'view_link'       => '',
				'block_instances' => $instances,
			);
		}

		usort( $results, static fn( $a, $b ) => strcmp( $a['title'], $b['title'] ) );

		return $results;
	}

	/**
	 * Search navigation menus (`wp_navigation` posts), which block themes render.
	 *
	 * @param string   $block       Block name.
	 * @param string[] $post_status Statuses to include.
	 * @return array
	 */
	private function search_navigation( $block, $post_status ) {
		$results = array();

		foreach ( $this->query_candidate_posts( array( 'wp_navigation' ), $post_status, $block ) as $post ) {
			$instances = $this->find_block_instances( $post->post_content, $block );
			if ( empty( $instances ) ) {
				continue;
			}

			$results[] = array(
				'id'              => $post->ID,
				'title'           => $post->post_title ? $post->post_title : __( 'Untitled menu', 'block-finder' ),
				'source'          => 'navigation',
				'post_type'       => 'wp_navigation',
				'status'          => $post->post_status,
				'edit_link'       => add_query_arg(
					array(
						'p'      => '/wp_navigation/' . $post->ID,
						'canvas' => 'edit',
					),
					admin_url( 'site-editor.php' )
				),
				'view_link'       => '',
				'block_instances' => $instances,
			);
		}

		return $results;
	}

	/**
	 * Search block widgets placed in registered sidebars (classic themes).
	 *
	 * Block widgets are stored in the `widget_block` option. Only widgets assigned to a
	 * registered sidebar are searched, as inactive widgets and sidebars left over from a
	 * previous theme don't render.
	 *
	 * @param string $block Block name.
	 * @return array
	 */
	private function search_widgets( $block ) {
		global $wp_registered_sidebars;

		$widgets = get_option( 'widget_block', array() );
		if ( empty( $widgets ) || ! is_array( $widgets ) || empty( $wp_registered_sidebars ) ) {
			return array();
		}

		$results = array();

		foreach ( wp_get_sidebars_widgets() as $sidebar_id => $widget_ids ) {
			if ( 'wp_inactive_widgets' === $sidebar_id || ! isset( $wp_registered_sidebars[ $sidebar_id ] ) || ! is_array( $widget_ids ) ) {
				continue;
			}

			$sidebar_name = $wp_registered_sidebars[ $sidebar_id ]['name'] ?? $sidebar_id;

			foreach ( $widget_ids as $widget_id ) {
				if ( ! preg_match( '/^block-(\d+)$/', (string) $widget_id, $matches ) ) {
					continue;
				}

				$content = $widgets[ (int) $matches[1] ]['content'] ?? '';
				if ( '' === $content ) {
					continue;
				}

				$instances = $this->find_block_instances( $content, $block );
				if ( empty( $instances ) ) {
					continue;
				}

				$results[] = array(
					'id'              => $widget_id,
					'title'           => sprintf(
						/* translators: 1: sidebar name, 2: widget number */
						__( '%1$s: block widget %2$d', 'block-finder' ),
						$sidebar_name,
						(int) $matches[1]
					),
					'source'          => 'widget',
					'post_type'       => '',
					'status'          => 'publish',
					'edit_link'       => admin_url( 'widgets.php' ),
					'view_link'       => '',
					'block_instances' => $instances,
				);
			}
		}

		return $results;
	}

	/**
	 * Resolve a registered block variation into the attribute values that identify it.
	 *
	 * Uses the variation's `isActive` attribute names when it declares them (the
	 * array form; a function can't be registered in PHP), otherwise every attribute
	 * the variation sets, which is how the editor detects active variations.
	 *
	 * @param string $block     Block name.
	 * @param string $variation Variation name.
	 * @return array<string, mixed>|null Attribute values, or null when the variation isn't registered.
	 */
	public static function get_variation_attributes( $block, $variation ) {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $block );
		if ( ! $type ) {
			return null;
		}

		foreach ( $type->get_variations() as $candidate ) {
			if ( ( $candidate['name'] ?? '' ) !== $variation ) {
				continue;
			}

			$attributes = (array) ( $candidate['attributes'] ?? array() );
			$keys       = is_array( $candidate['isActive'] ?? null ) ? $candidate['isActive'] : array_keys( $attributes );
			$result     = array();

			foreach ( $keys as $key ) {
				$value = self::get_path( $attributes, (string) $key );
				if ( null !== $value ) {
					$result[ (string) $key ] = $value;
				}
			}

			return $result;
		}

		return null;
	}

	/**
	 * Whether a parsed block satisfies the attribute and style filters of the search in progress.
	 *
	 * Attributes the block doesn't serialize fall back to the block type's default value,
	 * since defaults are omitted from saved markup.
	 *
	 * @param array $parsed Parsed block.
	 * @return bool
	 */
	private function instance_matches( $parsed ) {
		if ( empty( $this->attribute_filter ) && '' === $this->style_filter ) {
			return true;
		}

		$attrs = $parsed['attrs'] ?? array();
		$type  = \WP_Block_Type_Registry::get_instance()->get_registered( $parsed['blockName'] );

		foreach ( $this->attribute_filter as $path => $expected ) {
			$actual = self::get_path( $attrs, $path );

			if ( null === $actual && $type && false === strpos( $path, '.' ) ) {
				$actual = $type->attributes[ $path ]['default'] ?? null;
			}

			if ( ! self::values_equal( $actual, $expected ) ) {
				return false;
			}
		}

		if ( '' !== $this->style_filter ) {
			$classes = preg_split( '/\s+/', (string) ( $attrs['className'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
			$styles  = array();
			foreach ( $classes as $class ) {
				if ( str_starts_with( $class, 'is-style-' ) ) {
					$styles[] = substr( $class, strlen( 'is-style-' ) );
				}
			}

			if ( empty( $styles ) ) {
				return $this->is_default_style( $parsed['blockName'], $this->style_filter );
			}

			return in_array( $this->style_filter, $styles, true );
		}

		return true;
	}

	/**
	 * Whether a style is the block's default style (blocks using it carry no `is-style-*` class).
	 *
	 * @param string $block Block name.
	 * @param string $style Style name.
	 * @return bool
	 */
	private function is_default_style( $block, $style ) {
		foreach ( self::get_block_styles( $block ) as $candidate ) {
			if ( $candidate['name'] === $style ) {
				return ! empty( $candidate['isDefault'] );
			}
		}

		return false;
	}

	/**
	 * Styles for a block: those declared in block.json plus any registered with register_block_style().
	 *
	 * @param string $block Block name.
	 * @return array<int, array{name: string, label: string, isDefault: bool}>
	 */
	public static function get_block_styles( $block ) {
		$type   = \WP_Block_Type_Registry::get_instance()->get_registered( $block );
		$styles = array();

		$declared   = $type ? (array) $type->styles : array();
		$registered = array_values( \WP_Block_Styles_Registry::get_instance()->get_registered_styles_for_block( $block ) );

		foreach ( array_merge( $declared, $registered ) as $style ) {
			if ( empty( $style['name'] ) || isset( $styles[ $style['name'] ] ) ) {
				continue;
			}

			$styles[ $style['name'] ] = array(
				'name'      => $style['name'],
				'label'     => (string) ( $style['label'] ?? $style['name'] ),
				'isDefault' => ! empty( $style['isDefault'] ) || ! empty( $style['is_default'] ),
			);
		}

		return array_values( $styles );
	}

	/**
	 * Read a value by dot path from nested arrays.
	 *
	 * @param array  $data Data.
	 * @param string $path Key or dot path.
	 * @return mixed|null
	 */
	private static function get_path( $data, $path ) {
		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $data ) || ! array_key_exists( $segment, $data ) ) {
				return null;
			}
			$data = $data[ $segment ];
		}

		return $data;
	}

	/**
	 * Compare an attribute value with an expected value. Values passed as strings
	 * (from query strings or the CLI) match their scalar equivalents, so `"true"`
	 * matches `true` and `"2"` matches `2`.
	 *
	 * @param mixed $actual   Value from the block.
	 * @param mixed $expected Value to match.
	 * @return bool
	 */
	private static function values_equal( $actual, $expected ) {
		if ( is_array( $actual ) || is_array( $expected ) ) {
			return wp_json_encode( $actual ) === wp_json_encode( $expected );
		}
		if ( null === $actual ) {
			return null === $expected;
		}
		if ( is_bool( $actual ) ) {
			return $actual === rest_sanitize_boolean( $expected );
		}

		return (string) $actual === (string) $expected;
	}

	/**
	 * Whether a search target is a namespace wildcard such as `my-plugin/*`.
	 *
	 * @param string $target Block name or wildcard.
	 * @return bool
	 */
	public static function is_wildcard( $target ) {
		return str_ends_with( $target, '/*' );
	}

	/**
	 * Namespace of a wildcard target (`my-plugin/*` → `my-plugin`).
	 *
	 * @param string $target Wildcard target.
	 * @return string
	 */
	public static function get_wildcard_namespace( $target ) {
		return substr( $target, 0, -2 );
	}

	/**
	 * Whether a block name matches a search target (exact name or namespace wildcard).
	 *
	 * @param string $name   Parsed block name.
	 * @param string $target Block name or `namespace/*`.
	 * @return bool
	 */
	public static function block_name_matches( $name, $target ) {
		if ( self::is_wildcard( $target ) ) {
			return str_starts_with( $name, self::get_wildcard_namespace( $target ) . '/' );
		}

		return $name === $target;
	}

	/**
	 * Parse blocks in content and locate every instance of $target with its parent chain.
	 *
	 * @param string $content Post content.
	 * @param string $target  Block name (or `namespace/*`) to find.
	 * @return array
	 */
	private function find_block_instances( $content, $target ) {
		$instances = array();
		$this->traverse_blocks( parse_blocks( $content ), $target, array(), $instances, null, array() );
		return $instances;
	}

	/**
	 * Recursive traversal that records each match with its parent chain.
	 *
	 * Follows `core/pattern` references into the registered pattern's content (modern
	 * block themes often keep a template part's real blocks in a pattern). When the
	 * search follows references, also walks into synced patterns (`core/block`),
	 * template parts and navigation menus. Matches found through a reference record the
	 * closest reference as `via`.
	 *
	 * @param array                                               $blocks       Parsed blocks.
	 * @param string                                              $target       Block name to find.
	 * @param string[]                                            $parent_chain Names of ancestor blocks at this depth.
	 * @param array                                               $instances    Accumulator (by reference).
	 * @param array{type: string, id: string, title: string}|null $via    Closest reference, if inside one.
	 * @param array<string, bool>                                 $visiting     Reference keys on the current path.
	 */
	private function traverse_blocks( $blocks, $target, $parent_chain, &$instances, $via, $visiting ) {
		// Depth guard, in addition to cycle protection on references.
		if ( count( $parent_chain ) > 30 ) {
			return;
		}

		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}

			$chain = array_merge( $parent_chain, array( $block['blockName'] ) );

			if ( self::block_name_matches( $block['blockName'], $target ) && $this->instance_matches( $block ) ) {
				$instances[] = array(
					'name'         => $block['blockName'],
					'is_root'      => empty( $parent_chain ),
					'parent_chain' => $parent_chain,
					'depth'        => count( $parent_chain ),
					'via'          => $via,
				);
			}

			$key = $this->get_reference_key( $block );
			if ( $key && ! isset( $visiting[ $key ] ) ) {
				$loaded = $this->load_reference( $key );
				if ( $loaded ) {
					list( $type, $id ) = explode( ':', $key, 2 );
					$this->traverse_blocks(
						parse_blocks( $loaded['content'] ),
						$target,
						$chain,
						$instances,
						array(
							'type'  => $type,
							'id'    => $id,
							'title' => $loaded['title'],
						),
						$visiting + array( $key => true )
					);
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$this->traverse_blocks( $block['innerBlocks'], $target, $chain, $instances, $via, $visiting );
			}
		}
	}

	/**
	 * Build the transient key.
	 *
	 * Besides the search arguments, the key covers the cache generation (bumped on
	 * content and code changes), the active theme and its version, and a signature
	 * of the registered block and pattern names, so registry changes made outside
	 * the hooked events (e.g. a code deploy) still miss the cache.
	 *
	 * @param string   $block       Block name.
	 * @param string   $post_type   Post type slug or "all".
	 * @param string[] $post_status Statuses included in the search.
	 * @param string[] $sources     Sources included in the search.
	 * @return string
	 */
	private function get_cache_key( $block, $post_type, $post_status, $sources ) {
		$statuses       = $post_status;
		$sorted_sources = $sources;
		sort( $statuses );
		sort( $sorted_sources );

		$parts = array(
			self::CACHE_VERSION,
			$this->get_generation(),
			get_stylesheet(),
			wp_get_theme()->get( 'Version' ),
			$this->get_registry_signature(),
			$block,
			$post_type,
			implode( ',', $statuses ),
			implode( ',', $sorted_sources ),
			$this->follow_references ? 'refs' : 'norefs',
			wp_json_encode( $this->attribute_filter ),
			$this->style_filter,
		);

		return self::CACHE_PREFIX . md5( implode( '|', $parts ) );
	}

	/**
	 * Hash of the registered block type and pattern names.
	 *
	 * @return string
	 */
	private function get_registry_signature() {
		$blocks   = array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() );
		$patterns = wp_list_pluck( WP_Block_Patterns_Registry::get_instance()->get_all_registered(), 'name' );

		return md5( implode( ',', $blocks ) . '|' . implode( ',', $patterns ) );
	}
}
