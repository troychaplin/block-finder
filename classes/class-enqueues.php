<?php
/**
 * Asset loading for the dashboard widget, the editor integration and the
 * admin-wide command.
 *
 * @package Block_Finder
 */

namespace Block_Finder;

/**
 * Enqueues the built scripts and styles. REST URL + nonce are provided by the
 * `wp-api-fetch` dependency that `@wordpress/scripts` adds to each asset file.
 */
class Enqueues {

	/**
	 * Path resolver for the build directory.
	 *
	 * @var Plugin_Paths
	 */
	private Plugin_Paths $build_dir;

	/**
	 * Constructor.
	 *
	 * @param string $build_path Absolute path to the build directory.
	 */
	public function __construct( string $build_path ) {
		$this->build_dir = new Plugin_Paths( $build_path );
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ) );
	}

	/**
	 * Dashboard widget on the dashboard; the "Find block usage" command elsewhere in wp-admin.
	 */
	public function enqueue_admin_assets() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( 'dashboard' === $screen?->base ) {
			$this->enqueue_entry( 'block-finder', true );
		}

		// Block editors get their own command, which opens results in place.
		if ( ! $screen?->is_block_editor() && wp_script_is( 'wp-commands', 'registered' ) ) {
			if ( $this->enqueue_entry( 'block-finder-commands', false ) ) {
				wp_add_inline_script(
					'block-finder-commands',
					'window.blockFinderDashboardUrl = ' . wp_json_encode( admin_url( 'index.php#block_finder' ) ) . ';',
					'before'
				);
			}
		}
	}

	/**
	 * Block menu item, commands and results modal in the post and site editors.
	 */
	public function enqueue_editor_assets() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->base, array( 'post', 'site-editor' ), true ) ) {
			return;
		}

		if ( $this->enqueue_entry( 'block-finder-editor', true ) ) {
			wp_add_inline_script(
				'block-finder-editor',
				'window.blockFinderSettings = ' . wp_json_encode( ( new Dashboard() )->get_settings() ) . ';',
				'before'
			);
		}
	}

	/**
	 * Enqueue one built entry point.
	 *
	 * @param string $entry     Entry name (file name without extension).
	 * @param bool   $has_style Whether the entry has a stylesheet.
	 * @return bool Whether the entry was found and enqueued.
	 */
	private function enqueue_entry( $entry, $has_style ) {
		$asset_meta = $this->build_dir->get_asset_meta( $entry . '.js' );

		if ( ! $asset_meta ) {
			return false;
		}

		if ( $has_style ) {
			// `$asset_meta['dependencies']` lists *script* handles, which aren't valid style
			// handles. DataViews needs the wp-components stylesheet loaded before its own.
			wp_enqueue_style(
				$entry . '-css',
				$this->build_dir->get_url( $entry . '.css' ),
				array( 'wp-components' ),
				$asset_meta['version']
			);
			wp_style_add_data( $entry . '-css', 'rtl', 'replace' );
		}

		wp_enqueue_script(
			$entry,
			$this->build_dir->get_url( $entry . '.js' ),
			$asset_meta['dependencies'],
			$asset_meta['version'],
			true
		);

		wp_set_script_translations( $entry, 'block-finder' );

		return true;
	}
}
