<?php
/**
 * Asset loading tests.
 *
 * @package Block_Finder
 */

use Block_Finder\Enqueues;

/**
 * Enqueues tests: which entry points load on which screens, for whom.
 */
class Test_Enqueues extends WP_UnitTestCase {

	/**
	 * Enqueues instance under test.
	 *
	 * @var Enqueues
	 */
	private Enqueues $enqueues;

	/**
	 * Set up a fresh script/style registry and an editor user.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! file_exists( dirname( __DIR__ ) . '/build/block-finder-editor.asset.php' ) ) {
			$this->markTestSkipped( 'Requires a build (npm run build).' );
		}

		$GLOBALS['wp_scripts'] = new WP_Scripts();
		$GLOBALS['wp_styles']  = new WP_Styles();
		wp_default_scripts( $GLOBALS['wp_scripts'] );
		wp_default_packages( $GLOBALS['wp_scripts'] );

		$this->enqueues = new Enqueues( dirname( __DIR__ ) . '/build' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
	}

	/**
	 * Reset globals.
	 */
	public function tear_down() {
		unset( $GLOBALS['current_screen'] );
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
		parent::tear_down();
	}

	/**
	 * The dashboard loads the widget and the command.
	 */
	public function test_dashboard() {
		set_current_screen( 'dashboard' );
		$this->enqueues->enqueue_admin_assets();

		$this->assertTrue( wp_script_is( 'block-finder', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'block-finder-css', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'block-finder-commands', 'enqueued' ) );
		$this->assertStringContainsString( 'index.php#block_finder', implode( '', wp_scripts()->get_data( 'block-finder-commands', 'before' ) ) );
	}

	/**
	 * Other admin screens load only the command.
	 */
	public function test_other_admin_screen() {
		set_current_screen( 'edit-post' );
		$this->enqueues->enqueue_admin_assets();

		$this->assertFalse( wp_script_is( 'block-finder', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'block-finder-commands', 'enqueued' ) );
	}

	/**
	 * The post editor loads the editor integration with settings, and not the admin command.
	 */
	public function test_post_editor() {
		set_current_screen( 'post' );
		get_current_screen()->is_block_editor( true );

		$this->enqueues->enqueue_admin_assets();
		$this->enqueues->enqueue_editor_assets();

		$this->assertFalse( wp_script_is( 'block-finder-commands', 'enqueued' ), 'Editors register their own command.' );
		$this->assertTrue( wp_script_is( 'block-finder-editor', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'block-finder-editor-css', 'enqueued' ) );
		$this->assertStringContainsString( 'window.blockFinderSettings', implode( '', wp_scripts()->get_data( 'block-finder-editor', 'before' ) ) );
	}

	/**
	 * Other block editors (e.g. widgets) don't load the integration.
	 */
	public function test_widgets_editor() {
		set_current_screen( 'widgets' );
		$this->enqueues->enqueue_editor_assets();

		$this->assertFalse( wp_script_is( 'block-finder-editor', 'enqueued' ) );
	}

	/**
	 * Users who can't edit posts get nothing.
	 */
	public function test_subscriber_gets_nothing() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		set_current_screen( 'dashboard' );

		$this->enqueues->enqueue_admin_assets();

		$this->assertFalse( wp_script_is( 'block-finder', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'block-finder-commands', 'enqueued' ) );
	}
}
