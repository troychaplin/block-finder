<?php
/**
 * Dashboard widget tests.
 *
 * @package Block_Finder
 */

use Block_Finder\Dashboard;

/**
 * Dashboard tests.
 */
class Test_Dashboard extends WP_UnitTestCase {

	/**
	 * Blocks hidden from the inserter are offered after visible ones, labelled as such.
	 */
	public function test_block_options_include_blocks_hidden_from_inserter() {
		$options = ( new Dashboard() )->get_block_options();
		$values  = wp_list_pluck( $options, 'value' );

		$this->assertContains( 'core/paragraph', $values );
		$this->assertContains( 'core/block', $values, 'core/block (synced pattern) sets inserter: false.' );

		$by_value = array_column( $options, 'label', 'value' );
		$this->assertStringContainsString( 'not in inserter', $by_value['core/block'] );
		$this->assertStringNotContainsString( 'not in inserter', $by_value['core/paragraph'] );

		$this->assertLessThan(
			array_search( 'core/block', $values, true ),
			array_search( 'core/paragraph', $values, true ),
			'Visible blocks come before hidden ones.'
		);
	}

	/**
	 * Settings expose sources, post types and statuses; template sources only for theme editors on block themes.
	 */
	public function test_settings() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( wp_get_theme( 'twentytwentyfour' )->exists() ) {
			switch_theme( 'twentytwentyfour' );
		}

		$settings = ( new Dashboard() )->get_settings();

		$this->assertSame( array( 'blocks', 'blockFilters', 'sources', 'postTypes', 'statuses' ), array_keys( $settings ) );
		$this->assertContains( 'outline', wp_list_pluck( $settings['blockFilters']['core/button']['styles'], 'value' ) );
		$this->assertContains( 'page', wp_list_pluck( $settings['blockFilters']['core/navigation-link']['variations'], 'value' ) );
		$this->assertArrayNotHasKey( 'core/paragraph', $settings['blockFilters'], 'Blocks without variations or styles are omitted.' );
		$this->assertContains( 'post', wp_list_pluck( $settings['postTypes'], 'value' ) );
		$this->assertSame( array( 'publish', 'draft', 'pending', 'future', 'private' ), wp_list_pluck( $settings['statuses'], 'value' ) );

		$sources = wp_list_pluck( $settings['sources'], 'value' );
		$this->assertSame( array( 'post', 'pattern' ), array_slice( $sources, 0, 2 ) );
		if ( wp_is_block_theme() ) {
			$this->assertContains( 'template', $sources );
			$this->assertNotContains( 'navigation', $sources, 'Navigation menus are not offered in the widget.' );
			$this->assertNotContains( 'widget', $sources, 'Block themes have no widget areas.' );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$contributor_sources = wp_list_pluck( ( new Dashboard() )->get_settings()['sources'], 'value' );
		$this->assertSame( array( 'post', 'pattern' ), $contributor_sources );
	}

	/**
	 * The widget prints a mount point carrying its settings.
	 */
	public function test_render_widget_outputs_mount_point() {
		ob_start();
		( new Dashboard() )->render_widget();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'id="block-finder-root"', $html );
		$this->assertStringContainsString( 'data-settings="', $html );
	}

	/**
	 * Classic themes with widget areas offer the widgets source instead of Site Editor sources.
	 */
	public function test_settings_on_classic_theme() {
		if ( ! wp_get_theme( 'twentytwentyone' )->exists() ) {
			$this->markTestSkipped( 'Requires the Twenty Twenty-One classic theme.' );
		}
		switch_theme( 'twentytwentyone' );
		register_sidebar( array( 'id' => 'bf-classic-sidebar' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$sources = wp_list_pluck( ( new Dashboard() )->get_settings()['sources'], 'value' );

		$this->assertSame( array( 'post', 'pattern', 'widget' ), $sources );

		unregister_sidebar( 'bf-classic-sidebar' );
	}
}
