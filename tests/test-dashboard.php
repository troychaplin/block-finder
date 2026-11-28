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
}
