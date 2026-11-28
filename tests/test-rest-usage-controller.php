<?php
/**
 * Tests for the v2 usage endpoint.
 *
 * @package Block_Finder
 */

/**
 * REST_Usage_Controller tests.
 */
class Test_REST_Usage_Controller extends WP_UnitTestCase {

	/**
	 * Block name used in fixtures.
	 *
	 * @var string
	 */
	const TARGET = 'block-finder-test/target';

	/**
	 * Route under test.
	 *
	 * @var string
	 */
	const ROUTE = '/block-finder/v2/usage';

	/**
	 * Every status the endpoint accepts.
	 *
	 * @var string[]
	 */
	const ALL_STATUSES = array( 'publish', 'draft', 'pending', 'future', 'private' );

	/**
	 * User IDs keyed by role.
	 *
	 * @var array<string, int>
	 */
	private static $users = array();

	/**
	 * Post IDs keyed by fixture name.
	 *
	 * @var array<string, int>
	 */
	private static $posts = array();

	/**
	 * Create shared fixtures.
	 *
	 * Titles are chosen so title order and count order differ:
	 * Alpha (1 root), Bravo (3: 1 root + 2 nested), Charlie draft by the contributor (2 root).
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		foreach ( array( 'administrator', 'editor', 'contributor', 'subscriber' ) as $role ) {
			self::$users[ $role ] = $factory->user->create( array( 'role' => $role ) );
		}

		$target = '<!-- wp:' . self::TARGET . ' /-->';
		$group  = static fn( $inner ) => '<!-- wp:group --><div class="wp-block-group">' . $inner . '</div><!-- /wp:group -->';

		self::$posts['alpha']   = $factory->post->create(
			array(
				'post_author'  => self::$users['administrator'],
				'post_title'   => 'Alpha',
				'post_content' => $target,
			)
		);
		self::$posts['bravo']   = $factory->post->create(
			array(
				'post_author'  => self::$users['administrator'],
				'post_title'   => 'Bravo',
				'post_content' => $target . $group( $target . $group( $target ) ),
			)
		);
		self::$posts['charlie'] = $factory->post->create(
			array(
				'post_author'  => self::$users['contributor'],
				'post_status'  => 'draft',
				'post_title'   => 'Charlie',
				'post_content' => $target . $target,
			)
		);
		self::$posts['private'] = $factory->post->create(
			array(
				'post_author'  => self::$users['administrator'],
				'post_status'  => 'private',
				'post_title'   => 'Delta private',
				'post_content' => $target,
			)
		);
	}

	/**
	 * Dispatch a request as the given role.
	 *
	 * @param string $role   Role key in self::$users.
	 * @param array  $params Query params.
	 * @return WP_REST_Response
	 */
	private function get_as( $role, $params = array() ) {
		wp_set_current_user( self::$users[ $role ] );

		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params(
			array_merge(
				array(
					'block'       => self::TARGET,
					'post_status' => self::ALL_STATUSES,
				),
				$params
			)
		);

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Subscribers can't search.
	 */
	public function test_subscriber_is_forbidden() {
		$this->assertSame( 403, $this->get_as( 'subscriber' )->get_status() );
	}

	/**
	 * Items carry counts and a titled parent chain.
	 */
	public function test_item_shape() {
		$response = $this->get_as( 'administrator', array( 'search' => 'Bravo' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $data );

		$item = $data[0];
		$this->assertSame( self::$posts['bravo'], $item['id'] );
		$this->assertSame( 'Bravo', $item['title'] );
		$this->assertSame( 'post', $item['source'] );
		$this->assertSame( 'post', $item['post_type'] );
		$this->assertSame( 'publish', $item['status'] );
		$this->assertSame( 3, $item['count'] );
		$this->assertSame( 2, $item['nested_count'] );
		$this->assertNotEmpty( $item['edit_link'] );
		$this->assertNotEmpty( $item['view_link'] );

		$deepest = $item['instances'][2];
		$this->assertSame( 2, $deepest['depth'] );
		$this->assertSame(
			array(
				array(
					'name'  => 'core/group',
					'title' => 'Group',
				),
				array(
					'name'  => 'core/group',
					'title' => 'Group',
				),
			),
			$deepest['parent_chain']
		);
		$this->assertSame(
			array(
				'name'  => self::TARGET,
				'title' => self::TARGET,
			),
			$deepest['block'],
			'Unregistered blocks fall back to their name as the title.'
		);
	}

	/**
	 * Totals are in headers, and pages slice the sorted set.
	 */
	public function test_pagination_headers_and_links() {
		$response = $this->get_as(
			'administrator',
			array(
				'per_page' => 2,
				'page'     => 2,
			)
		);
		$headers  = $response->get_headers();

		$this->assertSame( '4', $headers['X-WP-Total'] );
		$this->assertSame( '2', $headers['X-WP-TotalPages'] );
		$this->assertSame( array( 'Charlie', 'Delta private' ), wp_list_pluck( $response->get_data(), 'title' ) );

		$this->assertStringContainsString( 'rel="prev"', $headers['Link'] );
		$this->assertStringNotContainsString( 'rel="next"', $headers['Link'] );
		$this->assertStringContainsString( 'page=1', $headers['Link'] );
	}

	/**
	 * Requesting a page past the end is an error, as in core collections.
	 */
	public function test_page_out_of_range() {
		$response = $this->get_as(
			'administrator',
			array(
				'per_page' => 2,
				'page'     => 3,
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_page_number', $response->as_error()->get_error_code() );
	}

	/**
	 * An empty result is an empty list, not an error.
	 */
	public function test_no_results() {
		$response = $this->get_as( 'administrator', array( 'block' => 'block-finder-test/nothing' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );
		$this->assertSame( '0', $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * Sorting by count, with title as the tie-breaker.
	 */
	public function test_orderby_count() {
		$data = $this->get_as(
			'administrator',
			array(
				'orderby' => 'count',
				'order'   => 'desc',
			)
		)->get_data();

		$this->assertSame( array( 'Bravo', 'Charlie', 'Delta private', 'Alpha' ), wp_list_pluck( $data, 'title' ) );
	}

	/**
	 * The nested filter keeps only items with nested instances.
	 */
	public function test_nested_filter() {
		$data = $this->get_as( 'administrator', array( 'nested' => true ) )->get_data();

		$this->assertSame( array( 'Bravo' ), wp_list_pluck( $data, 'title' ) );
	}

	/**
	 * Contributors only see items they can edit.
	 */
	public function test_contributor_only_sees_editable_items() {
		$data = $this->get_as( 'contributor' )->get_data();

		$this->assertSame( array( 'Charlie' ), wp_list_pluck( $data, 'title' ) );
	}

	/**
	 * `_fields` limits the returned keys.
	 */
	public function test_fields_param() {
		$data = $this->get_as( 'administrator', array( '_fields' => 'id,title' ) )->get_data();

		$this->assertSame( array( 'id', 'title' ), array_keys( $data[0] ) );
	}

	/**
	 * Invalid input is rejected.
	 */
	public function test_rejects_invalid_params() {
		$this->assertSame( 400, $this->get_as( 'administrator', array( 'block' => 'nope' ) )->get_status() );
		$this->assertSame( 400, $this->get_as( 'administrator', array( 'post_type' => 'wp_navigation' ) )->get_status() );
		$this->assertSame( 400, $this->get_as( 'administrator', array( 'per_page' => 101 ) )->get_status() );
	}

	/**
	 * The schema is published for discovery.
	 */
	public function test_schema() {
		$controller = new Block_Finder\REST_Usage_Controller( new Block_Finder\Search_Service() );
		$schema     = $controller->get_public_item_schema();

		$this->assertSame( 'block-finder-usage', $schema['title'] );
		foreach ( array( 'id', 'title', 'source', 'count', 'nested_count', 'instances', 'edit_link' ) as $field ) {
			$this->assertArrayHasKey( $field, $schema['properties'] );
		}
	}

	/**
	 * Editors can edit others' posts, so they see every item.
	 */
	public function test_editor_sees_other_authors_items() {
		$response = $this->get_as( 'editor' );

		$this->assertSame( '4', $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * A namespace wildcard is accepted and matches the namespaced fixtures.
	 */
	public function test_accepts_namespace_wildcard() {
		$response = $this->get_as( 'administrator', array( 'block' => 'block-finder-test/*' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '4', $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * Templates are searched for administrators, link to the Site Editor, and are
	 * dropped for users without edit_theme_options.
	 */
	public function test_templates_source() {
		if ( ! wp_get_theme( 'twentytwentyfour' )->exists() ) {
			$this->markTestSkipped( 'Requires the Twenty Twenty-Four block theme.' );
		}
		switch_theme( 'twentytwentyfour' );

		$template_id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template',
				'post_name'    => 'bf-test-template',
				'post_title'   => 'BF test template',
				'post_content' => '<!-- wp:' . self::TARGET . ' /-->',
			)
		);
		wp_set_post_terms( $template_id, get_stylesheet(), 'wp_theme' );

		$admin = $this->get_as( 'administrator', array( 'sources' => array( 'templates' ) ) )->get_data();
		$this->assertCount( 1, $admin );
		$this->assertSame( 'template', $admin[0]['source'] );
		$this->assertSame( 'twentytwentyfour//bf-test-template', $admin[0]['id'] );
		$this->assertStringContainsString(
			'site-editor.php?p=/wp_template/twentytwentyfour//bf-test-template&canvas=edit',
			$admin[0]['edit_link']
		);

		$contributor = $this->get_as( 'contributor', array( 'sources' => array( 'templates' ) ) )->get_data();
		$this->assertSame( array(), $contributor );
	}

	/**
	 * The follow_references param finds blocks inside referenced synced patterns and exposes `via`.
	 */
	public function test_follow_references() {
		$synced = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Footer CTA',
				'post_content' => '<!-- wp:' . self::TARGET . ' /-->',
			)
		);
		self::factory()->post->create(
			array(
				'post_title'   => 'Uses synced',
				'post_content' => '<!-- wp:block {"ref":' . $synced . '} /-->',
			)
		);

		$without = $this->get_as( 'administrator', array( 'search' => 'Uses synced' ) )->get_data();
		$this->assertSame( array(), $without );

		$with = $this->get_as(
			'administrator',
			array(
				'search'            => 'Uses synced',
				'follow_references' => true,
			)
		)->get_data();

		$this->assertCount( 1, $with );
		$this->assertSame(
			array(
				'type'  => 'wp_block',
				'id'    => $synced,
				'title' => 'Footer CTA',
			),
			$with[0]['instances'][0]['via']
		);
		$this->assertSame(
			WP_Block_Type_Registry::get_instance()->get_registered( 'core/block' )->title,
			$with[0]['instances'][0]['parent_chain'][0]['title']
		);
	}

	/**
	 * Navigation menus are searchable by theme editors and dropped for contributors.
	 */
	public function test_navigation_source_requires_theme_caps() {
		self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Main menu',
				'post_content' => '<!-- wp:' . self::TARGET . ' /-->',
			)
		);

		$admin = $this->get_as( 'administrator', array( 'sources' => array( 'navigation' ) ) )->get_data();
		$this->assertSame( array( 'Main menu' ), wp_list_pluck( $admin, 'title' ) );

		$contributor = $this->get_as( 'contributor', array( 'sources' => array( 'navigation', 'widgets' ) ) )->get_data();
		$this->assertSame( array(), $contributor );
	}

	/**
	 * Attribute, style and variation params filter instances; bad variations are rejected.
	 */
	public function test_instance_filters() {
		self::factory()->post->create(
			array(
				'post_title'   => 'Buttons',
				'post_content' => '<!-- wp:button {"className":"is-style-outline"} --><div class="wp-block-button"></div><!-- /wp:button -->'
					. '<!-- wp:button --><div class="wp-block-button"></div><!-- /wp:button -->'
					. '<!-- wp:navigation-link {"label":"About","type":"page","kind":"post-type"} /-->',
			)
		);

		$outline = $this->get_as(
			'administrator',
			array(
				'block' => 'core/button',
				'style' => 'outline',
			)
		)->get_data();
		$this->assertSame( 1, $outline[0]['count'] );

		$by_attribute = $this->get_as(
			'administrator',
			array(
				'block'      => 'core/button',
				'attributes' => array( 'className' => 'is-style-outline' ),
			)
		)->get_data();
		$this->assertSame( 1, $by_attribute[0]['count'] );

		$pages = $this->get_as(
			'administrator',
			array(
				'block'     => 'core/navigation-link',
				'variation' => 'page',
			)
		)->get_data();
		$this->assertCount( 1, $pages );

		$posts = $this->get_as(
			'administrator',
			array(
				'block'     => 'core/navigation-link',
				'variation' => 'post',
			)
		)->get_data();
		$this->assertSame( array(), $posts );

		$unknown = $this->get_as(
			'administrator',
			array(
				'block'     => 'core/navigation-link',
				'variation' => 'nope',
			)
		);
		$this->assertSame( 400, $unknown->get_status() );

		$wildcard = $this->get_as(
			'administrator',
			array(
				'block'     => 'core/*',
				'variation' => 'page',
			)
		);
		$this->assertSame( 400, $wildcard->get_status() );
	}
}
