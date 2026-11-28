<?php
/**
 * Post type helpers shared by the dashboard, REST controller and search service.
 *
 * @package Block_Finder
 */

namespace Block_Finder;

/**
 * Single definition of which post types Block Finder searches.
 */
class Post_Types {

	/**
	 * Public post types that support the block editor, sorted alphabetically by label.
	 *
	 * @return array<string, \WP_Post_Type>
	 */
	public static function get_editor_post_types() {
		$post_types = array_filter(
			get_post_types( array( 'public' => true ), 'objects' ),
			static fn( $post_type ) => post_type_supports( $post_type->name, 'editor' )
		);

		uasort(
			$post_types,
			static fn( $a, $b ) => strcmp( $a->label, $b->label )
		);

		return $post_types;
	}

	/**
	 * Slugs of the editor post types.
	 *
	 * @return string[]
	 */
	public static function get_editor_post_type_names() {
		return array_keys( self::get_editor_post_types() );
	}
}
