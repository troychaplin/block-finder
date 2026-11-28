<?php
/**
 * REST controller tests, focused on what each role is allowed to see.
 *
 * @package Block_Finder
 */

/**
 * REST_Controller tests.
 */
class Test_REST_Controller extends WP_UnitTestCase {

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
	const ROUTE = '/block-finder/v1/search';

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
	 * @param WP_UnitTest_Factory $factory Factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		foreach ( array( 'administrator', 'editor', 'contributor', 'subscriber' ) as $role ) {
			self::$users[ $role ] = $factory->user->create( array( 'role' => $role ) );
		}

		$content = '<!-- wp:' . self::TARGET . ' /-->';
		$admin   = self::$users['administrator'];
		$contrib = self::$users['contributor'];

		self::$posts = array(
			'admin_publish'   => self::post( $factory, $admin, 'publish', 'BF admin published', $content ),
			'admin_draft'     => self::post( $factory, $admin, 'draft', 'BF admin draft', $content ),
			'admin_pending'   => self::post( $factory, $admin, 'pending', 'BF admin pending', $content ),
			'admin_private'   => self::post( $factory, $admin, 'private', 'BF admin private', $content ),
			'contrib_draft'   => self::post( $factory, $contrib, 'draft', 'BF contributor draft', $content ),
			'contrib_pending' => self::post( $factory, $contrib, 'pending', 'BF contributor pending', $content ),
		);
	}

	/**
	 * Create one fixture post.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 * @param int                 $author  Author ID.
	 * @param string              $status  Post status.
	 * @param string              $title   Post title.
	 * @param string              $content Post content.
	 * @return int
	 */
	private static function post( $factory, $author, $status, $title, $content ) {
		return $factory->post->create(
			array(
				'post_author'  => $author,
				'post_status'  => $status,
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
	}

	/**
	 * Dispatch a search request as the given role.
	 *
	 * @param string $role   Role key in self::$users.
	 * @param array  $params Query params.
	 * @return WP_REST_Response
	 */
	private function search_as( $role, $params = array() ) {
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
		$response = $this->search_as( 'subscriber' );

		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Administrators see posts by every author in every status.
	 */
	public function test_administrator_sees_all_authors_and_statuses() {
		$response = $this->search_as( 'administrator' );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( count( self::$posts ), $data['total'] );
		$this->assertStringContainsString( 'BF admin private', $data['html'] );
		$this->assertStringContainsString( 'BF contributor draft', $data['html'] );
	}

	/**
	 * Contributors only see posts they can edit: their own drafts, not other authors' drafts or private posts.
	 */
	public function test_contributor_only_sees_posts_they_can_edit() {
		$response = $this->search_as( 'contributor' );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $data['total'] );
		$this->assertStringContainsString( 'BF contributor draft', $data['html'] );
		$this->assertStringContainsString( 'BF contributor pending', $data['html'] );

		$this->assertStringNotContainsString( 'BF admin published', $data['html'], 'Contributors cannot edit other authors\' published posts.' );
		$this->assertStringNotContainsString( 'BF admin draft', $data['html'] );
		$this->assertStringNotContainsString( 'BF admin pending', $data['html'] );
		$this->assertStringNotContainsString( 'BF admin private', $data['html'] );
	}

	/**
	 * Editors can edit others' posts, so they see everything.
	 */
	public function test_editor_sees_other_authors_posts() {
		$data = $this->search_as( 'editor' )->get_data();

		$this->assertSame( count( self::$posts ), $data['total'] );
	}

	/**
	 * Post types outside the editor-supporting public set are rejected.
	 */
	public function test_rejects_non_public_post_type() {
		register_post_type(
			'bf_private_type',
			array(
				'public'   => false,
				'supports' => array( 'editor' ),
			)
		);

		$response = $this->search_as( 'administrator', array( 'post_type' => 'bf_private_type' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->as_error()->get_error_code() );

		unregister_post_type( 'bf_private_type' );
	}

	/**
	 * A specific editor post type is still accepted.
	 */
	public function test_accepts_editor_post_type() {
		$response = $this->search_as( 'administrator', array( 'post_type' => 'post' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Template sources are dropped for users without edit_theme_options.
	 */
	public function test_templates_are_dropped_for_contributors() {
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

		$admin = $this->search_as( 'administrator', array( 'sources' => array( 'templates' ) ) )->get_data();
		$this->assertSame( 1, $admin['total'] );

		$contributor = $this->search_as( 'contributor', array( 'sources' => array( 'templates' ) ) )->get_data();
		$this->assertSame( 0, $contributor['total'] );
	}

	/**
	 * Malformed block names are rejected.
	 */
	public function test_rejects_malformed_block_name() {
		$response = $this->search_as( 'administrator', array( 'block' => 'not a block' ) );

		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * Namespace wildcards are accepted.
	 */
	public function test_accepts_namespace_wildcard() {
		$data = $this->search_as( 'administrator', array( 'block' => 'block-finder-test/*' ) )->get_data();

		$this->assertSame( count( self::$posts ), $data['total'] );
		$this->assertStringContainsString( 'block-finder-test/*', $data['html'] );
	}
}
