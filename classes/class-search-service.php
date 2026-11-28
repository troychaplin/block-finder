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
	 * Per-request memo of registered pattern slugs that contain a block, keyed by block name and registry signature.
	 *
	 * @var array<string, string[]>
	 */
	private $patterns_containing = array();

	/**
	 * Register the cache-invalidation hooks. Call once at bootstrap.
	 */
	public function init() {
		add_action( 'save_post', array( $this, 'invalidate_cache_for_post' ) );
		add_action( 'deleted_post', array( $this, 'invalidate_cache_for_post' ) );
		add_action( 'trashed_post', array( $this, 'invalidate_cache_for_post' ) );
		add_action( 'untrashed_post', array( $this, 'invalidate_cache_for_post' ) );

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
	 * @param string[] $sources     Subset of: posts, templates, parts, patterns. Defaults to ["posts"].
	 * @return array
	 */
	public function search( $block, $post_type, $post_status, $sources = array( 'posts' ) ) {
		if ( empty( $sources ) ) {
			return array();
		}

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

			/**
			 * Filters the assembled result set before it's cached and returned.
			 *
			 * @param array    $results     Result rows merged across all sources.
			 * @param string   $block       Block name searched for.
			 * @param string   $post_type   Post type slug or "all".
			 * @param string[] $post_status Statuses included.
			 * @param string[] $sources     Sources included.
			 */
			$results = apply_filters( 'block_finder_results', $results, $block, $post_type, $post_status, $sources );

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
	 * the registered patterns that contain the block. Pattern attributes are serialized
	 * with unescaped slashes by both the JS and PHP serializers.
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

		$slugs = $this->get_patterns_containing( $block );

		if ( count( $slugs ) > self::MAX_PATTERN_NEEDLES ) {
			$needles[] = '%<!-- wp:pattern%';
		} else {
			foreach ( $slugs as $slug ) {
				$needles[] = '%<!-- wp:pattern%' . $wpdb->esc_like( '"' . $slug . '"' ) . '%';
			}
		}

		return $needles;
	}

	/**
	 * Slugs of registered patterns that contain the block, directly or through nested
	 * `core/pattern` references.
	 *
	 * @param string $block Block name.
	 * @return string[]
	 */
	private function get_patterns_containing( $block ) {
		// Keyed on the registry signature so patterns registered later in the request are seen.
		$memo_key = $block . '|' . $this->get_registry_signature();
		if ( isset( $this->patterns_containing[ $memo_key ] ) ) {
			return $this->patterns_containing[ $memo_key ];
		}

		$memo  = array();
		$slugs = array();

		foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $entry ) {
			if ( ! empty( $entry['name'] ) && $this->pattern_contains( $entry['name'], $block, $memo, array() ) ) {
				$slugs[] = $entry['name'];
			}
		}

		$this->patterns_containing[ $memo_key ] = $slugs;

		return $slugs;
	}

	/**
	 * Whether a registered pattern contains the block.
	 *
	 * @param string              $slug     Pattern slug.
	 * @param string              $block    Block name.
	 * @param array<string, bool> $memo     Results so far, by slug (by reference).
	 * @param array<string, bool> $visiting Slugs on the current reference path, for cycle protection.
	 * @return bool
	 */
	private function pattern_contains( $slug, $block, &$memo, $visiting ) {
		if ( isset( $memo[ $slug ] ) ) {
			return $memo[ $slug ];
		}
		if ( isset( $visiting[ $slug ] ) ) {
			return false;
		}

		$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );
		if ( empty( $pattern['content'] ) ) {
			$memo[ $slug ] = false;
			return false;
		}

		$visiting[ $slug ] = true;
		$memo[ $slug ]     = $this->blocks_contain( parse_blocks( $pattern['content'] ), $block, $memo, $visiting );

		return $memo[ $slug ];
	}

	/**
	 * Whether parsed blocks contain the block, following `core/pattern` references.
	 *
	 * @param array               $blocks   Parsed blocks.
	 * @param string              $block    Block name.
	 * @param array<string, bool> $memo     Pattern results so far (by reference).
	 * @param array<string, bool> $visiting Pattern slugs on the current path.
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
			if (
				'core/pattern' === $parsed['blockName']
				&& ! empty( $parsed['attrs']['slug'] )
				&& $this->pattern_contains( $parsed['attrs']['slug'], $block, $memo, $visiting )
			) {
				return true;
			}
			if ( ! empty( $parsed['innerBlocks'] ) && $this->blocks_contain( $parsed['innerBlocks'], $block, $memo, $visiting ) ) {
				return true;
			}
		}

		return false;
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
		$this->traverse_blocks( parse_blocks( $content ), $target, array(), $instances );
		return $instances;
	}

	/**
	 * Recursive traversal that records each match with its parent chain.
	 *
	 * Recurses into `core/pattern` references by looking the pattern up in the
	 * patterns registry and walking its content — modern block themes (TT24,
	 * TT25, etc.) often have template parts whose content is just a pattern
	 * reference, with the actual blocks living inside the registered pattern.
	 *
	 * `core/template-part` and `core/block` references are NOT followed; those
	 * entities surface on their own when their source is included in the search.
	 *
	 * @param array  $blocks       Parsed blocks.
	 * @param string $target       Block name to find.
	 * @param array  $parent_chain Names of ancestor blocks at this depth.
	 * @param array  $instances    Accumulator (by reference).
	 */
	private function traverse_blocks( $blocks, $target, $parent_chain, &$instances ) {
		// Cheap recursion guard — prevents pathological pattern cycles from hanging the search.
		if ( count( $parent_chain ) > 20 ) {
			return;
		}

		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}

			if ( self::block_name_matches( $block['blockName'], $target ) ) {
				$instances[] = array(
					'name'         => $block['blockName'],
					'is_root'      => empty( $parent_chain ),
					'parent_chain' => $parent_chain,
					'depth'        => count( $parent_chain ),
				);
			}

			if (
				'core/pattern' === $block['blockName']
				&& ! empty( $block['attrs']['slug'] )
			) {
				$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( $block['attrs']['slug'] );
				if ( $pattern && ! empty( $pattern['content'] ) ) {
					$this->traverse_blocks(
						parse_blocks( $pattern['content'] ),
						$target,
						array_merge( $parent_chain, array( $block['blockName'] ) ),
						$instances
					);
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$this->traverse_blocks(
					$block['innerBlocks'],
					$target,
					array_merge( $parent_chain, array( $block['blockName'] ) ),
					$instances
				);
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
