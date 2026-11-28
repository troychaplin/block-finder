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
		if ( WP_Block_Patterns_Registry::get_instance()->is_registered( self::PATTERN ) ) {
			unregister_block_pattern( self::PATTERN );
		}
		parent::tear_down();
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
}
