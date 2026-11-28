<?php
/**
 * Characterization tests for Search_Service.
 *
 * These pin down current behaviour so later refactors (caching, query
 * changes) can be checked against it.
 *
 * @package Block_Finder
 */

use Block_Finder\Search_Service;

/**
 * Search_Service tests.
 */
class Test_Search_Service extends WP_UnitTestCase {

	/**
	 * Block name used in fixtures. Namespaced so theme / plugin patterns in the
	 * test environment can't contain it.
	 *
	 * @var string
	 */
	const TARGET = 'block-finder-test/target';

	/**
	 * Registered pattern slug used in fixtures.
	 *
	 * @var string
	 */
	const PATTERN = 'block-finder-test/pattern';

	/**
	 * Service under test.
	 *
	 * @var Search_Service
	 */
	private Search_Service $service;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		$this->service = new Search_Service();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( array( self::PATTERN, self::PATTERN . '-outer', self::PATTERN . '-loop' ) as $slug ) {
			if ( $registry->is_registered( $slug ) ) {
				unregister_block_pattern( $slug );
			}
		}
		parent::tear_down();
	}

	/**
	 * Capture the SQL of the candidate ID query run during a search.
	 *
	 * @param callable $search Runs the search.
	 * @return string
	 */
	private function capture_candidate_query( $search ) {
		$captured = '';
		$listener = static function ( $sql ) use ( &$captured ) {
			if ( '' === $captured && str_contains( $sql, 'SELECT ID FROM' ) ) {
				$captured = $sql;
			}
			return $sql;
		};

		add_filter( 'query', $listener );
		$search();
		remove_filter( 'query', $listener );

		return $captured;
	}

	/**
	 * Serialized markup for the target block.
	 *
	 * @return string
	 */
	private function target_markup() {
		return '<!-- wp:' . self::TARGET . ' /-->';
	}

	/**
	 * Wrap markup in a core/group block.
	 *
	 * @param string $inner Inner markup.
	 * @return string
	 */
	private function group( $inner ) {
		return '<!-- wp:group --><div class="wp-block-group">' . $inner . '</div><!-- /wp:group -->';
	}

	/**
	 * Find the result row for a post ID.
	 *
	 * @param array      $results Results.
	 * @param int|string $id      Row ID.
	 * @return array|null
	 */
	private function find_row( $results, $id ) {
		foreach ( $results as $row ) {
			// Post rows carry the ID as returned by $wpdb (a numeric string).
			if ( (string) $row['id'] === (string) $id ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Root and nested instances are reported with their parent chain.
	 */
	public function test_finds_root_and_nested_instances() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => $this->target_markup() . $this->group( $this->group( $this->target_markup() ) ),
			)
		);

		$results = $this->service->search( self::TARGET, 'all', array( 'publish' ) );
		$row     = $this->find_row( $results, $post_id );

		$this->assertNotNull( $row );
		$this->assertSame( 'post', $row['source'] );
		$this->assertCount( 2, $row['block_instances'] );

		$this->assertTrue( $row['block_instances'][0]['is_root'] );
		$this->assertSame( 0, $row['block_instances'][0]['depth'] );

		$this->assertFalse( $row['block_instances'][1]['is_root'] );
		$this->assertSame( 2, $row['block_instances'][1]['depth'] );
		$this->assertSame( array( 'core/group', 'core/group' ), $row['block_instances'][1]['parent_chain'] );
	}

	/**
	 * Posts that only contain a block whose name starts with the target are excluded.
	 */
	public function test_ignores_blocks_sharing_a_name_prefix() {
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:' . self::TARGET . '-extra /-->' )
		);

		$results = $this->service->search( self::TARGET, 'all', array( 'publish' ) );

		$this->assertNull( $this->find_row( $results, $post_id ) );
	}

	/**
	 * Only the requested statuses are searched.
	 */
	public function test_filters_by_post_status() {
		$published = self::factory()->post->create( array( 'post_content' => $this->target_markup() ) );
		$draft     = self::factory()->post->create(
			array(
				'post_content' => $this->target_markup(),
				'post_status'  => 'draft',
			)
		);

		$publish_only = $this->service->search( self::TARGET, 'all', array( 'publish' ) );
		$this->assertNotNull( $this->find_row( $publish_only, $published ) );
		$this->assertNull( $this->find_row( $publish_only, $draft ) );

		$with_drafts = $this->service->search( self::TARGET, 'all', array( 'publish', 'draft' ) );
		$this->assertNotNull( $this->find_row( $with_drafts, $draft ) );
		$this->assertSame( 'draft', $this->find_row( $with_drafts, $draft )['status'] );
	}

	/**
	 * A specific post type limits results; "all" spans editor post types.
	 */
	public function test_scopes_by_post_type() {
		$post = self::factory()->post->create( array( 'post_content' => $this->target_markup() ) );
		$page = self::factory()->post->create(
			array(
				'post_content' => $this->target_markup(),
				'post_type'    => 'page',
			)
		);

		$pages_only = $this->service->search( self::TARGET, 'page', array( 'publish' ) );
		$this->assertNotNull( $this->find_row( $pages_only, $page ) );
		$this->assertNull( $this->find_row( $pages_only, $post ) );

		$all = $this->service->search( self::TARGET, 'all', array( 'publish' ) );
		$this->assertNotNull( $this->find_row( $all, $page ) );
		$this->assertNotNull( $this->find_row( $all, $post ) );
	}

	/**
	 * Blocks inside a referenced registered pattern count as nested instances.
	 */
	public function test_follows_core_pattern_references() {
		register_block_pattern(
			self::PATTERN,
			array(
				'title'   => 'Block Finder test pattern',
				'content' => $this->target_markup(),
			)
		);

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:pattern {"slug":"' . self::PATTERN . '"} /-->' )
		);

		$results = $this->service->search( self::TARGET, 'all', array( 'publish' ) );
		$row     = $this->find_row( $results, $post_id );

		$this->assertNotNull( $row );
		$this->assertCount( 1, $row['block_instances'] );
		$this->assertSame( array( 'core/pattern' ), $row['block_instances'][0]['parent_chain'] );
	}

	/**
	 * The patterns source covers synced patterns and registered patterns.
	 */
	public function test_patterns_source_includes_synced_and_registered_patterns() {
		register_block_pattern(
			self::PATTERN,
			array(
				'title'   => 'Block Finder test pattern',
				'content' => $this->target_markup(),
			)
		);

		$synced = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Synced test pattern',
				'post_content' => $this->target_markup(),
			)
		);

		$results = $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'patterns' ) );

		$synced_row = $this->find_row( $results, $synced );
		$this->assertNotNull( $synced_row );
		$this->assertSame( 'pattern', $synced_row['source'] );
		$this->assertSame( 'wp_block', $synced_row['post_type'] );

		$registered_row = $this->find_row( $results, self::PATTERN );
		$this->assertNotNull( $registered_row );
		$this->assertSame( 'pattern', $registered_row['source'] );
	}

	/**
	 * Cached results are refreshed as soon as a post changes.
	 */
	public function test_results_refresh_after_post_update() {
		$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:paragraph /-->' ) );

		$this->assertNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => $this->target_markup(),
			)
		);

		$this->assertNotNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );
	}

	/**
	 * With a persistent object cache, transients never touch wp_options, so
	 * invalidation must not depend on deleting option rows.
	 */
	public function test_results_refresh_with_persistent_object_cache() {
		$was_using = wp_using_ext_object_cache( true );

		try {
			$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:paragraph /-->' ) );

			$this->assertNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );

			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => $this->target_markup(),
				)
			);

			$this->assertNotNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );
		} finally {
			wp_using_ext_object_cache( $was_using );
		}
	}

	/**
	 * Trashing a post removes it from cached results.
	 */
	public function test_results_refresh_after_trash() {
		$post_id = self::factory()->post->create( array( 'post_content' => $this->target_markup() ) );

		$this->assertNotNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );

		wp_trash_post( $post_id );

		$this->assertNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );
	}

	/**
	 * Registering a pattern (e.g. after a code deploy) invalidates cached results
	 * even though no hooked event fired.
	 */
	public function test_results_refresh_when_patterns_change() {
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:pattern {"slug":"' . self::PATTERN . '"} /-->' )
		);

		$this->assertNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );

		register_block_pattern(
			self::PATTERN,
			array(
				'title'   => 'Block Finder test pattern',
				'content' => $this->target_markup(),
			)
		);

		$this->assertNotNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );
	}

	/**
	 * Plugin activation, updates and theme switches invalidate the cache.
	 */
	public function test_code_change_hooks_invalidate_cache() {
		$this->service->init();

		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'switch_theme', 'upgrader_process_complete' ) as $hook ) {
			$this->assertNotFalse( has_action( $hook, array( $this->service, 'invalidate_all_cache' ) ), $hook );
			remove_action( $hook, array( $this->service, 'invalidate_all_cache' ) );
		}
		foreach ( array( 'save_post', 'deleted_post', 'trashed_post', 'untrashed_post' ) as $hook ) {
			remove_action( $hook, array( $this->service, 'invalidate_cache_for_post' ) );
		}

		$before = (int) get_option( Search_Service::GENERATION_OPTION, 0 );
		$this->service->invalidate_all_cache();
		$this->assertSame( $before + 1, (int) get_option( Search_Service::GENERATION_OPTION, 0 ) );
	}

	/**
	 * Core blocks written with the explicit `core/` prefix are found.
	 *
	 * Saving through kses normalizes `wp:core/quote` to `wp:quote`, but content saved by
	 * users with unfiltered_html (or imported) keeps the explicit form, so the fixture is
	 * written to the database directly.
	 */
	public function test_finds_core_blocks_with_explicit_namespace() {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->posts,
			array( 'post_content' => '<!-- wp:core/quote --><blockquote class="wp-block-quote"></blockquote><!-- /wp:core/quote -->' ),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );

		$results = $this->service->search( 'core/quote', 'all', array( 'publish' ) );

		$this->assertNotNull( $this->find_row( $results, $post_id ) );
	}

	/**
	 * A namespace that merely contains "core/" is not mangled into another block name.
	 */
	public function test_finds_blocks_whose_namespace_contains_core() {
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:acme-core/widget /-->' )
		);

		$results = $this->service->search( 'acme-core/widget', 'all', array( 'publish' ) );

		$this->assertNotNull( $this->find_row( $results, $post_id ) );
	}

	/**
	 * Patterns that reference other patterns are followed when deciding which posts to load.
	 */
	public function test_follows_nested_pattern_references() {
		register_block_pattern(
			self::PATTERN,
			array(
				'title'   => 'Inner',
				'content' => $this->target_markup(),
			)
		);
		register_block_pattern(
			self::PATTERN . '-outer',
			array(
				'title'   => 'Outer',
				'content' => '<!-- wp:pattern {"slug":"' . self::PATTERN . '"} /-->',
			)
		);

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:pattern {"slug":"' . self::PATTERN . '-outer"} /-->' )
		);

		$row = $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id );

		$this->assertNotNull( $row );
		$this->assertSame( array( 'core/pattern', 'core/pattern' ), $row['block_instances'][0]['parent_chain'] );
	}

	/**
	 * Self-referencing patterns don't hang the search.
	 */
	public function test_pattern_reference_cycles_terminate() {
		register_block_pattern(
			self::PATTERN . '-loop',
			array(
				'title'   => 'Loop',
				'content' => '<!-- wp:pattern {"slug":"' . self::PATTERN . '-loop"} /-->',
			)
		);
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:pattern {"slug":"' . self::PATTERN . '-loop"} /-->' )
		);

		$this->assertNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );
	}

	/**
	 * Posts that only reference unrelated patterns aren't loaded at all.
	 */
	public function test_prefilter_only_matches_patterns_that_contain_the_block() {
		$sql = $this->capture_candidate_query(
			fn() => $this->service->search( self::TARGET, 'all', array( 'publish' ) )
		);
		$this->assertNotSame( '', $sql );
		$this->assertStringNotContainsString( 'wp:pattern', $sql, 'No registered pattern contains the block, so no pattern needle is needed.' );

		register_block_pattern(
			self::PATTERN,
			array(
				'title'   => 'Contains target',
				'content' => $this->target_markup(),
			)
		);

		$sql = $this->capture_candidate_query(
			fn() => $this->service->search( self::TARGET, 'all', array( 'publish' ) )
		);
		$this->assertStringContainsString( self::PATTERN, $sql );
	}

	/**
	 * Results spanning several content chunks are all returned, in title order.
	 */
	public function test_returns_all_results_across_chunks_in_title_order() {
		$count = Search_Service::QUERY_CHUNK_SIZE + 5;
		for ( $i = $count; $i > 0; $i-- ) {
			self::factory()->post->create(
				array(
					'post_title'   => sprintf( 'Chunk %04d', $i ),
					'post_content' => $this->target_markup(),
				)
			);
		}

		$results = $this->service->search( self::TARGET, 'all', array( 'publish' ) );
		$titles  = wp_list_pluck( $results, 'title' );
		$sorted  = $titles;
		sort( $sorted );

		$this->assertCount( $count, $results );
		$this->assertSame( $sorted, $titles );
	}

	/**
	 * A namespace wildcard matches every block in that namespace and records which one matched.
	 */
	public function test_namespace_wildcard_matches_every_block_in_namespace() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:block-finder-test/one /-->'
					. $this->group( '<!-- wp:block-finder-test/two /-->' )
					. '<!-- wp:block-finder-other/three /-->',
			)
		);
		$other   = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:block-finder-other/three /-->' )
		);

		$results = $this->service->search( 'block-finder-test/*', 'all', array( 'publish' ) );
		$row     = $this->find_row( $results, $post_id );

		$this->assertNotNull( $row );
		$this->assertNull( $this->find_row( $results, $other ) );
		$this->assertSame(
			array( 'block-finder-test/one', 'block-finder-test/two' ),
			wp_list_pluck( $row['block_instances'], 'name' )
		);
	}

	/**
	 * `core/*` matches core blocks, which are serialized without their namespace.
	 */
	public function test_core_wildcard_matches_unprefixed_core_blocks() {
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' )
		);

		$row = $this->find_row( $this->service->search( 'core/*', 'all', array( 'publish' ) ), $post_id );

		$this->assertNotNull( $row );
		$this->assertSame( 'core/paragraph', $row['block_instances'][0]['name'] );
	}

	/**
	 * Wildcards are followed through registered patterns too.
	 */
	public function test_namespace_wildcard_follows_pattern_references() {
		register_block_pattern(
			self::PATTERN,
			array(
				'title'   => 'Contains target',
				'content' => $this->target_markup(),
			)
		);
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:pattern {"slug":"' . self::PATTERN . '"} /-->' )
		);

		$this->assertNotNull( $this->find_row( $this->service->search( 'block-finder-test/*', 'all', array( 'publish' ) ), $post_id ) );
	}

	/**
	 * Unregistered blocks (e.g. from a deactivated plugin) can be searched.
	 */
	public function test_finds_unregistered_blocks() {
		$this->assertFalse( WP_Block_Type_Registry::get_instance()->is_registered( self::TARGET ) );

		$post_id = self::factory()->post->create( array( 'post_content' => $this->target_markup() ) );

		$this->assertNotNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ) );
	}

	/**
	 * The shared target pattern accepts names and wildcards only.
	 */
	public function test_target_pattern() {
		$pattern = '#' . Search_Service::TARGET_PATTERN . '#';

		foreach ( array( 'core/paragraph', 'my-plugin/my-block', 'my-plugin/*', 'acme-core/widget' ) as $valid ) {
			$this->assertSame( 1, preg_match( $pattern, $valid ), $valid );
		}
		foreach ( array( 'paragraph', 'core/', '*/*', 'Core/Paragraph', 'my-plugin/my-*', 'a/b/c', "core/paragraph'" ) as $invalid ) {
			$this->assertSame( 0, preg_match( $pattern, $invalid ), $invalid );
		}
	}

	/**
	 * Create a published synced pattern.
	 *
	 * @param string $content Content.
	 * @param string $title   Title.
	 * @param string $status  Post status.
	 * @return int
	 */
	private function synced_pattern( $content, $title = 'Synced test pattern', $status = 'publish' ) {
		return self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => $title,
				'post_status'  => $status,
				'post_content' => $content,
			)
		);
	}

	/**
	 * Synced pattern references are only followed when asked, and record where the block came from.
	 */
	public function test_follows_synced_pattern_references_when_asked() {
		$synced  = $this->synced_pattern( $this->target_markup(), 'Footer CTA' );
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:block {"ref":' . $synced . '} /-->' )
		);

		$this->assertNull(
			$this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id ),
			'References are not followed by default.'
		);

		$row = $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'posts' ), true ), $post_id );

		$this->assertNotNull( $row );
		$this->assertSame( array( 'core/block' ), $row['block_instances'][0]['parent_chain'] );
		$this->assertSame(
			array(
				'type'  => 'wp_block',
				'id'    => (string) $synced,
				'title' => 'Footer CTA',
			),
			$row['block_instances'][0]['via']
		);
	}

	/**
	 * Unpublished synced patterns aren't rendered by core, so they aren't followed.
	 */
	public function test_ignores_unpublished_synced_patterns() {
		$synced  = $this->synced_pattern( $this->target_markup(), 'Draft synced', 'draft' );
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:block {"ref":' . $synced . '} /-->' )
		);

		$this->assertNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'posts' ), true ), $post_id ) );
	}

	/**
	 * Synced patterns inside synced patterns are followed, and the closest one is reported.
	 */
	public function test_follows_nested_synced_patterns() {
		$inner   = $this->synced_pattern( $this->target_markup(), 'Inner' );
		$outer   = $this->synced_pattern( $this->group( '<!-- wp:block {"ref":' . $inner . '} /-->' ), 'Outer' );
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:block {"ref":' . $outer . '} /-->' )
		);

		$row = $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'posts' ), true ), $post_id );

		$this->assertNotNull( $row );
		$this->assertSame( array( 'core/block', 'core/group', 'core/block' ), $row['block_instances'][0]['parent_chain'] );
		$this->assertSame( 'Inner', $row['block_instances'][0]['via']['title'] );
	}

	/**
	 * Self-referencing synced patterns don't hang the search.
	 */
	public function test_synced_pattern_cycles_terminate() {
		$synced = $this->synced_pattern( '' );
		wp_update_post(
			array(
				'ID'           => $synced,
				'post_content' => '<!-- wp:block {"ref":' . $synced . '} /-->',
			)
		);
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:block {"ref":' . $synced . '} /-->' )
		);

		$this->assertNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'posts' ), true ), $post_id ) );
	}

	/**
	 * Navigation menu references are followed.
	 */
	public function test_follows_navigation_references() {
		$menu    = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Main menu',
				'post_content' => $this->target_markup(),
			)
		);
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:navigation {"ref":' . $menu . '} /-->' )
		);

		$row = $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'posts' ), true ), $post_id );

		$this->assertNotNull( $row );
		$this->assertSame( 'wp_navigation', $row['block_instances'][0]['via']['type'] );
		$this->assertSame( 'Main menu', $row['block_instances'][0]['via']['title'] );
	}

	/**
	 * Template part references are followed, including from templates.
	 */
	public function test_follows_template_part_references() {
		if ( ! wp_get_theme( 'twentytwentyfour' )->exists() ) {
			$this->markTestSkipped( 'Requires the Twenty Twenty-Four block theme.' );
		}
		switch_theme( 'twentytwentyfour' );

		$part = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template_part',
				'post_name'    => 'bf-part',
				'post_title'   => 'BF part',
				'post_content' => $this->target_markup(),
			)
		);
		wp_set_post_terms( $part, get_stylesheet(), 'wp_theme' );

		$template = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template',
				'post_name'    => 'bf-template',
				'post_title'   => 'BF template',
				'post_content' => '<!-- wp:template-part {"slug":"bf-part"} /-->',
			)
		);
		wp_set_post_terms( $template, get_stylesheet(), 'wp_theme' );

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:template-part {"slug":"bf-part","theme":"twentytwentyfour"} /-->' )
		);

		$results = $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'posts', 'templates' ), true );

		$post_row = $this->find_row( $results, $post_id );
		$this->assertNotNull( $post_row );
		$this->assertSame( 'wp_template_part', $post_row['block_instances'][0]['via']['type'] );
		$this->assertSame( 'twentytwentyfour//bf-part', $post_row['block_instances'][0]['via']['id'] );

		$this->assertNotNull( $this->find_row( $results, 'twentytwentyfour//bf-template' ) );
	}

	/**
	 * Registered pattern matches record the pattern as `via`.
	 */
	public function test_pattern_matches_record_via() {
		register_block_pattern(
			self::PATTERN,
			array(
				'title'   => 'Hero',
				'content' => $this->target_markup(),
			)
		);
		$post_id = self::factory()->post->create(
			array( 'post_content' => $this->target_markup() . '<!-- wp:pattern {"slug":"' . self::PATTERN . '"} /-->' )
		);

		$row = $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $post_id );

		$this->assertNull( $row['block_instances'][0]['via'] );
		$this->assertSame(
			array(
				'type'  => 'pattern',
				'id'    => self::PATTERN,
				'title' => 'Hero',
			),
			$row['block_instances'][1]['via']
		);
	}

	/**
	 * With references followed, the prefilter matches posts referencing the right synced patterns only.
	 */
	public function test_prefilter_matches_referencing_posts() {
		$synced = $this->synced_pattern( $this->target_markup() );
		$other  = $this->synced_pattern( '<!-- wp:paragraph /-->', 'Unrelated' );

		$sql = $this->capture_candidate_query(
			fn() => $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'posts' ), true )
		);

		// Quotes are backslash-escaped in the prepared SQL, so match from the colon.
		$this->assertStringContainsString( 'wp:block %', $sql );
		$this->assertStringContainsString( '":' . $synced . '%', $sql );
		$this->assertStringNotContainsString( '":' . $other . '%', $sql );

		$sql = $this->capture_candidate_query(
			fn() => $this->service->search( self::TARGET, 'all', array( 'publish' ) )
		);
		$this->assertStringNotContainsString( 'wp:block %', $sql, 'No reference needles when references are not followed.' );
	}

	/**
	 * Editing a referenced synced pattern refreshes results.
	 */
	public function test_results_refresh_when_referenced_pattern_changes() {
		$synced  = $this->synced_pattern( '<!-- wp:paragraph /-->' );
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:block {"ref":' . $synced . '} /-->' )
		);

		$this->assertNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'posts' ), true ), $post_id ) );

		wp_update_post(
			array(
				'ID'           => $synced,
				'post_content' => $this->target_markup(),
			)
		);

		$this->assertNotNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'posts' ), true ), $post_id ) );
	}

	/**
	 * The navigation source searches wp_navigation posts and links to the Site Editor.
	 */
	public function test_navigation_source() {
		$menu = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Main menu',
				'post_content' => $this->target_markup(),
			)
		);

		$this->assertNull( $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ) ), $menu ), 'Menus are not posts.' );

		$row = $this->find_row( $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'navigation' ) ), $menu );

		$this->assertNotNull( $row );
		$this->assertSame( 'navigation', $row['source'] );
		$this->assertSame( 'Main menu', $row['title'] );
		$this->assertStringContainsString( 'site-editor.php?p=/wp_navigation/' . $menu . '&canvas=edit', $row['edit_link'] );
	}

	/**
	 * Register a sidebar holding block widgets.
	 *
	 * @param array<int, string> $widgets Widget number => content.
	 * @param string[]           $placed  Widget IDs to place in the sidebar.
	 * @param string[]           $inactive Widget IDs to leave inactive.
	 */
	private function set_up_widgets( $widgets, $placed, $inactive = array() ) {
		register_sidebar(
			array(
				'id'   => 'bf-sidebar',
				'name' => 'BF Sidebar',
			)
		);

		$option = array( '_multiwidget' => 1 );
		foreach ( $widgets as $number => $content ) {
			$option[ $number ] = array( 'content' => $content );
		}
		update_option( 'widget_block', $option );

		wp_set_sidebars_widgets(
			array(
				'wp_inactive_widgets' => $inactive,
				'bf-sidebar'          => $placed,
				'unregistered'        => array( 'block-9' ),
			)
		);
	}

	/**
	 * The widgets source searches block widgets in registered sidebars only.
	 */
	public function test_widgets_source() {
		$this->set_up_widgets(
			array(
				2 => $this->target_markup(),
				3 => '<!-- wp:paragraph /-->',
				4 => $this->target_markup(),
				9 => $this->target_markup(),
			),
			array( 'block-2', 'block-3', 'text-1' ),
			array( 'block-4' )
		);

		$results = $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'widgets' ) );

		$this->assertSame( array( 'block-2' ), wp_list_pluck( $results, 'id' ), 'Inactive widgets and unregistered sidebars are skipped.' );
		$this->assertSame( 'widget', $results[0]['source'] );
		$this->assertSame( 'BF Sidebar: block widget 2', $results[0]['title'] );
		$this->assertSame( admin_url( 'widgets.php' ), $results[0]['edit_link'] );

		unregister_sidebar( 'bf-sidebar' );
	}

	/**
	 * Saving widgets refreshes cached results.
	 */
	public function test_results_refresh_when_widgets_change() {
		$this->set_up_widgets( array( 2 => '<!-- wp:paragraph /-->' ), array( 'block-2' ) );

		$this->assertSame( array(), $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'widgets' ) ) );

		update_option(
			'widget_block',
			array(
				2              => array( 'content' => $this->target_markup() ),
				'_multiwidget' => 1,
			)
		);

		$this->assertCount( 1, $this->service->search( self::TARGET, 'all', array( 'publish' ), array( 'widgets' ) ) );

		unregister_sidebar( 'bf-sidebar' );
	}

	/**
	 * Count the matching instances for a block in one post.
	 *
	 * @param string $block   Block name.
	 * @param int    $post_id Post ID.
	 * @param array  $filters Attribute / style filters.
	 * @return int|null Instance count, or null when the post isn't in the results.
	 */
	private function count_matches( $block, $post_id, $filters ) {
		$row = $this->find_row( $this->service->search( $block, 'all', array( 'publish' ), array( 'posts' ), false, $filters ), $post_id );
		return $row ? count( $row['block_instances'] ) : null;
	}

	/**
	 * Attribute filters keep only matching instances, and drop posts with none.
	 */
	public function test_attribute_filter() {
		$embed = static fn( $provider ) => '<!-- wp:embed {"url":"https://example.com","providerNameSlug":"' . $provider . '"} /-->';

		$mixed      = self::factory()->post->create( array( 'post_content' => $embed( 'youtube' ) . $embed( 'vimeo' ) . $embed( 'youtube' ) ) );
		$vimeo_only = self::factory()->post->create( array( 'post_content' => $embed( 'vimeo' ) ) );
		$youtube    = array( 'attributes' => array( 'providerNameSlug' => 'youtube' ) );

		$this->assertSame( 2, $this->count_matches( 'core/embed', $mixed, $youtube ) );
		$this->assertNull( $this->count_matches( 'core/embed', $vimeo_only, $youtube ) );
		$this->assertSame( 3, $this->count_matches( 'core/embed', $mixed, array() ), 'No filter counts every instance.' );
	}

	/**
	 * Dot paths reach nested attribute values.
	 */
	public function test_attribute_filter_dot_path() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:group {"layout":{"type":"flex"}} --><div class="wp-block-group"></div><!-- /wp:group -->'
					. '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group"></div><!-- /wp:group -->',
			)
		);

		$this->assertSame( 1, $this->count_matches( 'core/group', $post_id, array( 'attributes' => array( 'layout.type' => 'flex' ) ) ) );
	}

	/**
	 * Unsaved attributes fall back to the block's default, and string values match scalars.
	 */
	public function test_attribute_filter_defaults_and_types() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:heading --><h2 class="wp-block-heading">A</h2><!-- /wp:heading -->'
					. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">B</h3><!-- /wp:heading -->'
					. '<!-- wp:block-finder-test/target {"flag":true} /-->',
			)
		);

		$this->assertSame( 1, $this->count_matches( 'core/heading', $post_id, array( 'attributes' => array( 'level' => '2' ) ) ), 'The default level is 2.' );
		$this->assertSame( 1, $this->count_matches( 'core/heading', $post_id, array( 'attributes' => array( 'level' => 3 ) ) ) );
		$this->assertSame( 1, $this->count_matches( self::TARGET, $post_id, array( 'attributes' => array( 'flag' => 'true' ) ) ) );
		$this->assertNull( $this->count_matches( self::TARGET, $post_id, array( 'attributes' => array( 'flag' => 'false' ) ) ) );
	}

	/**
	 * Style filters match the is-style class, and the default style matches unstyled blocks.
	 */
	public function test_style_filter() {
		$button  = static fn( $class_name ) => '<!-- wp:button' . ( $class_name ? ' {"className":"' . $class_name . '"}' : '' ) . ' --><div class="wp-block-button"><a class="wp-block-button__link">x</a></div><!-- /wp:button -->';
		$post_id = self::factory()->post->create(
			array( 'post_content' => $button( '' ) . $button( 'is-style-outline' ) . $button( 'extra is-style-outline' ) . $button( 'is-style-fill' ) )
		);

		$this->assertSame( 2, $this->count_matches( 'core/button', $post_id, array( 'style' => 'outline' ) ) );
		$this->assertSame( 2, $this->count_matches( 'core/button', $post_id, array( 'style' => 'fill' ) ), 'Fill is the default: unstyled and explicit fill buttons.' );
	}

	/**
	 * Registered variations resolve to the attributes that identify them.
	 */
	public function test_variation_attributes() {
		$this->assertSame(
			array(
				'type' => 'page',
				'kind' => 'post-type',
			),
			Search_Service::get_variation_attributes( 'core/navigation-link', 'page' )
		);
		$this->assertNull( Search_Service::get_variation_attributes( 'core/navigation-link', 'nope' ) );
		$this->assertNull( Search_Service::get_variation_attributes( 'block-finder-test/unregistered', 'x' ) );

		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:navigation-link {"label":"About","type":"page","kind":"post-type","id":2} /-->'
					. '<!-- wp:navigation-link {"label":"News","type":"post","kind":"post-type","id":1} /-->',
			)
		);

		$filters = array( 'attributes' => Search_Service::get_variation_attributes( 'core/navigation-link', 'page' ) );
		$this->assertSame( 1, $this->count_matches( 'core/navigation-link', $post_id, $filters ) );
	}

	/**
	 * Block styles combine block.json styles and register_block_style().
	 */
	public function test_get_block_styles() {
		register_block_style(
			'core/button',
			array(
				'name'  => 'bf-pill',
				'label' => 'BF Pill',
			)
		);

		$styles = wp_list_pluck( Search_Service::get_block_styles( 'core/button' ), 'isDefault', 'name' );

		$this->assertTrue( $styles['fill'] );
		$this->assertFalse( $styles['outline'] );
		$this->assertArrayHasKey( 'bf-pill', $styles );

		unregister_block_style( 'core/button', 'bf-pill' );
	}
}
