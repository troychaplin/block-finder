<?php
/**
 * Dashboard widget for Block Finder.
 *
 * @package Block_Finder
 */

namespace Block_Finder;

use WP_Block_Type_Registry;

/**
 * Registers the Block Finder dashboard widget and provides the settings the
 * React app needs. Searching happens client-side against REST_Usage_Controller.
 */
class Dashboard {

	/**
	 * Post statuses the search supports.
	 *
	 * @var string[]
	 */
	const STATUSES = array( 'publish', 'draft', 'pending', 'future', 'private' );

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'wp_dashboard_setup', array( $this, 'register_widget' ) );
	}

	/**
	 * Add the meta box to the dashboard.
	 */
	public function register_widget() {
		add_meta_box(
			'block_finder',
			esc_html__( 'Block Finder', 'block-finder' ),
			array( $this, 'render_widget' ),
			'dashboard',
			'normal',
			'default'
		);
	}

	/**
	 * Output the mount point for the React app, with its settings as JSON.
	 */
	public function render_widget() {
		printf(
			'<div id="block-finder-root" data-settings="%s"><p class="block-finder-loading">%s</p></div>',
			esc_attr( wp_json_encode( $this->get_settings() ) ),
			esc_html__( 'Loading…', 'block-finder' )
		);
	}

	/**
	 * Settings for the React app.
	 *
	 * @return array{blocks: array, blockFilters: array, sources: array, postTypes: array, statuses: array}
	 */
	public function get_settings() {
		$sources = array(
			array(
				'value' => 'post',
				'label' => __( 'Posts', 'block-finder' ),
			),
			array(
				'value' => 'pattern',
				'label' => __( 'Patterns', 'block-finder' ),
			),
		);

		if ( current_user_can( 'edit_theme_options' ) ) {
			if ( wp_is_block_theme() ) {
				$sources[] = array(
					'value' => 'template',
					'label' => __( 'Templates', 'block-finder' ),
				);
				$sources[] = array(
					'value' => 'part',
					'label' => __( 'Template parts', 'block-finder' ),
				);
				$sources[] = array(
					'value' => 'navigation',
					'label' => __( 'Navigation menus', 'block-finder' ),
				);
			} elseif ( ! empty( $GLOBALS['wp_registered_sidebars'] ) ) {
				$sources[] = array(
					'value' => 'widget',
					'label' => __( 'Widgets', 'block-finder' ),
				);
			}
		}

		$post_types = array();
		foreach ( Post_Types::get_editor_post_types() as $post_type ) {
			$post_types[] = array(
				'value' => $post_type->name,
				'label' => $post_type->labels->singular_name,
			);
		}

		$statuses = array();
		foreach ( self::STATUSES as $status ) {
			$object     = get_post_status_object( $status );
			$statuses[] = array(
				'value' => $status,
				'label' => $object ? $object->label : $status,
			);
		}

		return array(
			'blocks'       => $this->get_block_options(),
			'blockFilters' => $this->get_block_filters(),
			'sources'      => $sources,
			'postTypes'    => $post_types,
			'statuses'     => $statuses,
		);
	}

	/**
	 * Registered variations and styles for the blocks that have any, keyed by block name.
	 *
	 * Only variations registered on the server are listed; most core variations (such as
	 * embed providers) are registered in the editor's JavaScript.
	 *
	 * @return array<string, array{variations: array, styles: array}>
	 */
	public function get_block_filters() {
		$filters = array();

		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $block_name => $block_type ) {
			$variations = array();
			foreach ( $block_type->get_variations() as $variation ) {
				if ( ! empty( $variation['name'] ) ) {
					$variations[] = array(
						'value' => $variation['name'],
						'label' => (string) ( $variation['title'] ?? $variation['name'] ),
					);
				}
			}

			$styles = array();
			foreach ( Search_Service::get_block_styles( $block_name ) as $style ) {
				$styles[] = array(
					'value' => $style['name'],
					'label' => $style['label'],
				);
			}

			if ( $variations || $styles ) {
				$filters[ $block_name ] = array(
					'variations' => $variations,
					'styles'     => $styles,
				);
			}
		}

		return $filters;
	}

	/**
	 * Every registered block as a combobox option.
	 *
	 * Blocks hidden from the inserter (e.g. Synced pattern, Footnotes, and deprecated blocks
	 * that may still be in content) are worth searching for, so they're included after the visible ones
	 * with a label that says so. Each group is sorted by title.
	 *
	 * @return array<int, array{value: string, label: string}>
	 */
	public function get_block_options() {
		$visible = array();
		$hidden  = array();

		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $block_name => $block_type ) {
			$title = $block_type->title ? $block_type->title : $block_name;

			if ( $block_type->supports['inserter'] ?? true ) {
				$visible[] = array(
					'value' => $block_name,
					'label' => $title,
				);
			} else {
				$hidden[] = array(
					'value' => $block_name,
					/* translators: %s: block title */
					'label' => sprintf( __( '%s (not in inserter)', 'block-finder' ), $title ),
				);
			}
		}

		$by_label = static fn( $a, $b ) => strcasecmp( $a['label'], $b['label'] );
		usort( $visible, $by_label );
		usort( $hidden, $by_label );

		return array_merge( $visible, $hidden );
	}
}
