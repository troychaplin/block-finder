<?php
/**
 * PHPUnit bootstrap for Block Finder.
 *
 * Runs inside the wp-env `tests-cli` container, which provides the WordPress
 * test library at /wordpress-phpunit (exposed as WP_TESTS_DIR).
 *
 * @package Block_Finder
 */

$block_finder_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $block_finder_tests_dir ) {
	$block_finder_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $block_finder_tests_dir . '/includes/functions.php' ) ) {
	echo "Could not find {$block_finder_tests_dir}/includes/functions.php. Run the tests through `npm run test:php`." . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', __DIR__ . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Name required by the WP test library.

require_once $block_finder_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/block-finder.php';
	}
);

require $block_finder_tests_dir . '/includes/bootstrap.php';
