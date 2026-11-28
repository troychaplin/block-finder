<?php
/**
 * Abilities API tests.
 *
 * @package Block_Finder
 */

use Block_Finder\Abilities;

/**
 * Tests for the block-finder/find-block-usage ability.
 */
class Test_Abilities extends WP_UnitTestCase {

	/**
	 * Block name used in fixtures.
	 *
	 * @var string
	 */
	const TARGET = 'block-finder-test/target';

	/**
	 * User IDs keyed by role.
	 *
	 * @var array<string, int>
	 */
	private static $users = array();

	/**
	 * Create shared fixtures: a published post by the admin and a draft by the contributor.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		foreach ( array( 'administrator', 'contributor', 'subscriber' ) as $role ) {
			self::$users[ $role ] = $factory->user->create( array( 'role' => $role ) );
		}

		$factory->post->create(
			array(
				'post_author'  => self::$users['administrator'],
				'post_title'   => 'Admin post',
				'post_content' => '<!-- wp:' . self::TARGET . ' /--><!-- wp:group --><div class="wp-block-group"><!-- wp:' . self::TARGET . ' /--></div><!-- /wp:group -->',
			)
		);
		$factory->post->create(
			array(
				'post_author'  => self::$users['contributor'],
				'post_status'  => 'draft',
				'post_title'   => 'Contributor draft',
				'post_content' => '<!-- wp:' . self::TARGET . ' /-->',
			)
		);
	}

	/**
	 * Skip when the Abilities API isn't available.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Requires the Abilities API (WordPress 6.9+).' );
		}
	}

	/**
	 * The registered ability.
	 *
	 * @return WP_Ability
	 */
	private function ability() {
		$ability = wp_get_ability( Abilities::FIND_BLOCK_USAGE );
		$this->assertNotNull( $ability, 'The ability is registered.' );
		return $ability;
	}

	/**
	 * Registration carries the category, REST/MCP exposure and explicit safety annotations.
	 */
	public function test_registration() {
		$ability = $this->ability();
		$meta    = $ability->get_meta();

		$this->assertSame( Abilities::CATEGORY, $ability->get_category() );
		$this->assertTrue( $meta['show_in_rest'] );
		$this->assertTrue( $meta['mcp']['public'] );
		$this->assertTrue( $meta['annotations']['readonly'] );
		$this->assertFalse( $meta['annotations']['destructive'] );
		$this->assertTrue( $meta['annotations']['idempotent'] );
		$this->assertSame( array( 'block' ), $ability->get_input_schema()['required'] );
		$this->assertNotNull( wp_get_ability_category( Abilities::CATEGORY ) );
	}

	/**
	 * Running the ability returns schema-valid output matching the REST endpoint.
	 */
	public function test_execute_matches_rest() {
		wp_set_current_user( self::$users['administrator'] );

		$output = $this->ability()->execute(
			array(
				'block'       => self::TARGET,
				'post_status' => array( 'publish', 'draft' ),
			)
		);

		$this->assertIsArray( $output, is_wp_error( $output ) ? $output->get_error_message() : '' );
		$this->assertSame( 2, $output['total'] );
		$this->assertSame( array( 'Admin post', 'Contributor draft' ), wp_list_pluck( $output['items'], 'title' ) );
		$this->assertSame( 2, $output['items'][0]['count'] );
		$this->assertSame( 1, $output['items'][0]['nested_count'] );

		$request = new WP_REST_Request( 'GET', '/block-finder/v2/usage' );
		$request->set_query_params(
			array(
				'block'       => self::TARGET,
				'post_status' => array( 'publish', 'draft' ),
			)
		);
		$this->assertSame( rest_get_server()->dispatch( $request )->get_data(), $output['items'] );
	}

	/**
	 * Schema defaults apply even though the Abilities API doesn't inject them.
	 */
	public function test_defaults_apply() {
		wp_set_current_user( self::$users['administrator'] );

		$output = $this->ability()->execute( array( 'block' => self::TARGET ) );

		$this->assertSame( array( 'Admin post' ), wp_list_pluck( $output['items'], 'title' ), 'Published posts only by default.' );
		$this->assertSame( 20, $output['per_page'] );
		$this->assertSame( 1, $output['page'] );
	}

	/**
	 * Results are scoped to what the current user can edit, as in REST.
	 */
	public function test_contributor_scoping() {
		wp_set_current_user( self::$users['contributor'] );

		$output = $this->ability()->execute(
			array(
				'block'       => self::TARGET,
				'post_status' => array( 'publish', 'draft' ),
			)
		);

		$this->assertSame( array( 'Contributor draft' ), wp_list_pluck( $output['items'], 'title' ) );
	}

	/**
	 * Users who can't edit posts can't run it.
	 */
	public function test_subscriber_cannot_execute() {
		wp_set_current_user( self::$users['subscriber'] );

		$this->assertWPError( $this->ability()->execute( array( 'block' => self::TARGET ) ) );
	}

	/**
	 * Invalid input is rejected with a useful error.
	 */
	public function test_invalid_input() {
		wp_set_current_user( self::$users['administrator'] );
		$ability = $this->ability();

		$this->assertWPError( $ability->execute( array() ), 'block is required.' );
		$this->assertWPError( $ability->execute( array( 'block' => 'not a block' ) ) );

		$variation = $ability->execute(
			array(
				'block'     => 'core/navigation-link',
				'variation' => 'nope',
			)
		);
		$this->assertWPError( $variation );
		$this->assertSame( 'block_finder_invalid_variation', $variation->get_error_code() );
	}

	/**
	 * The execute callback guards against a missing block when called directly (bypassing schema validation).
	 */
	public function test_direct_execute_without_block() {
		$result = ( new Abilities( new Block_Finder\Search_Service() ) )->execute_find_block_usage( array() );

		$this->assertWPError( $result );
		$this->assertSame( 'block_finder_missing_block', $result->get_error_code() );
	}

	/**
	 * The ability runs through the Abilities REST API as a GET, since it is read-only.
	 */
	public function test_rest_run_endpoint() {
		wp_set_current_user( self::$users['administrator'] );

		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . Abilities::FIND_BLOCK_USAGE . '/run' );
		$request->set_query_params( array( 'input' => array( 'block' => self::TARGET ) ) );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 1, $response->get_data()['total'] );
	}
}
