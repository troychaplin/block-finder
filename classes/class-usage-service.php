<?php
/**
 * Block usage queries shared by the REST API and the Abilities API.
 *
 * @package Block_Finder
 */

namespace Block_Finder;

use WP_Error;

/**
 * Runs a block usage query for the current user: resolves variation and style
 * filters, scopes sources and results to what the user may see, shapes rows into
 * items, then filters, sorts and paginates.
 *
 * REST_Usage_Controller and the `block-finder/find-block-usage` ability are thin
 * adapters over this class, so both return the same items under the same rules.
 */
class Usage_Service {

	/**
	 * Default page size.
	 *
	 * @var int
	 */
	const DEFAULT_PER_PAGE = 20;

	/**
	 * Search backend.
	 *
	 * @var Search_Service
	 */
	private Search_Service $search_service;

	/**
	 * Block titles resolved during this request, by block name.
	 *
	 * @var array<string, string>
	 */
	private array $block_titles = array();

	/**
	 * Constructor.
	 *
	 * @param Search_Service $search_service Query + parse + cache pipeline.
	 */
	public function __construct( Search_Service $search_service ) {
		$this->search_service = $search_service;
	}

	/**
	 * JSON Schema for the query arguments, keyed by argument. `block` is required.
	 *
	 * @return array<string, array>
	 */
	public static function get_query_schema() {
		return array(
			'block'             => array(
				'description' => __( 'Block name to search for (e.g. core/paragraph), or a namespace wildcard (e.g. my-plugin/*). The block does not need to be registered.', 'block-finder' ),
				'type'        => 'string',
				'pattern'     => Search_Service::TARGET_PATTERN,
			),
			'sources'           => array(
				'description' => __( 'Where to search. Templates, template parts and navigation menus apply to block themes, widgets to classic themes; all four require the edit_theme_options capability.', 'block-finder' ),
				'type'        => 'array',
				'items'       => array(
					'type' => 'string',
					'enum' => array( 'posts', 'patterns', 'templates', 'parts', 'navigation', 'widgets' ),
				),
				'default'     => array( 'posts' ),
			),
			'post_type'         => array(
				'description' => __( 'Post type slug, or "all" for every public post type that supports the editor. Only applies to the "posts" source.', 'block-finder' ),
				'type'        => 'string',
				'default'     => 'all',
				'enum'        => array_merge( array( 'all' ), Post_Types::get_editor_post_type_names() ),
			),
			'post_status'       => array(
				'description' => __( 'Post statuses to include for the "posts" and "patterns" sources.', 'block-finder' ),
				'type'        => 'array',
				'items'       => array(
					'type' => 'string',
					'enum' => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				),
				'default'     => array( 'publish' ),
			),
			'variation'         => array(
				'description' => __( 'Only count instances of this registered block variation (e.g. "post" for core/navigation-link). Requires a specific block, not a wildcard.', 'block-finder' ),
				'type'        => 'string',
			),
			'style'             => array(
				'description' => __( 'Only count instances using this block style (e.g. "outline" for core/button). The default style also matches blocks with no style class.', 'block-finder' ),
				'type'        => 'string',
			),
			'attributes'        => array(
				'description'          => __( 'Only count instances whose attributes have these values, e.g. attributes[providerNameSlug]=youtube. Dot paths reach nested values (attributes[layout.type]=flex). Unsaved attributes fall back to the block default.', 'block-finder' ),
				'type'                 => 'object',
				'additionalProperties' => array(
					'type' => array( 'string', 'number', 'boolean' ),
				),
				'default'              => array(),
			),
			'follow_references' => array(
				'description' => __( 'Also find the block inside synced patterns, template parts and navigation menus that the content references. Blocks inside registered patterns are always found.', 'block-finder' ),
				'type'        => 'boolean',
				'default'     => false,
			),
			'nested'            => array(
				'description' => __( 'Only return items where the block appears nested inside another block at least once.', 'block-finder' ),
				'type'        => 'boolean',
				'default'     => false,
			),
			'search'            => array(
				'description' => __( 'Limit results to items whose title contains this text.', 'block-finder' ),
				'type'        => 'string',
			),
			'orderby'           => array(
				'description' => __( 'Sort by title or by the number of block instances.', 'block-finder' ),
				'type'        => 'string',
				'default'     => 'title',
				'enum'        => array( 'title', 'count' ),
			),
			'order'             => array(
				'description' => __( 'Sort direction.', 'block-finder' ),
				'type'        => 'string',
				'default'     => 'asc',
				'enum'        => array( 'asc', 'desc' ),
			),
			'page'              => array(
				'description' => __( 'Current page of the collection.', 'block-finder' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'per_page'          => array(
				'description' => __( 'Maximum number of items to be returned in result set.', 'block-finder' ),
				'type'        => 'integer',
				'default'     => self::DEFAULT_PER_PAGE,
				'minimum'     => 1,
				'maximum'     => 100,
			),
		);
	}

	/**
	 * JSON Schema properties of one usage item.
	 *
	 * @return array<string, array>
	 */
	public static function get_item_schema_properties() {
		$block_ref = array(
			'type'       => 'object',
			'properties' => array(
				'name'  => array(
					'description' => __( 'Block name.', 'block-finder' ),
					'type'        => 'string',
				),
				'title' => array(
					'description' => __( 'Block title, or the name when the block is not registered.', 'block-finder' ),
					'type'        => 'string',
				),
			),
		);

		return array(
			'id'           => array(
				'description' => __( 'Post ID, template ID (theme//slug), registered pattern name, or widget ID (block-N).', 'block-finder' ),
				'type'        => array( 'integer', 'string' ),
				'context'     => array( 'view' ),
				'readonly'    => true,
			),
			'title'        => array(
				'description' => __( 'Title of the post, pattern or template.', 'block-finder' ),
				'type'        => 'string',
				'context'     => array( 'view' ),
				'readonly'    => true,
			),
			'source'       => array(
				'description' => __( 'Where the item lives.', 'block-finder' ),
				'type'        => 'string',
				'enum'        => array( 'post', 'pattern', 'template', 'part', 'navigation', 'widget' ),
				'context'     => array( 'view' ),
				'readonly'    => true,
			),
			'post_type'    => array(
				'description' => __( 'Post type, or an empty string for registered patterns.', 'block-finder' ),
				'type'        => 'string',
				'context'     => array( 'view' ),
				'readonly'    => true,
			),
			'status'       => array(
				'description' => __( 'Post status.', 'block-finder' ),
				'type'        => 'string',
				'context'     => array( 'view' ),
				'readonly'    => true,
			),
			'edit_link'    => array(
				'description' => __( 'URL to edit the item.', 'block-finder' ),
				'type'        => 'string',
				'format'      => 'uri',
				'context'     => array( 'view' ),
				'readonly'    => true,
			),
			'view_link'    => array(
				'description' => __( 'Public URL, or an empty string when the item has none.', 'block-finder' ),
				'type'        => 'string',
				'context'     => array( 'view' ),
				'readonly'    => true,
			),
			'count'        => array(
				'description' => __( 'Number of times the block appears in the item.', 'block-finder' ),
				'type'        => 'integer',
				'context'     => array( 'view' ),
				'readonly'    => true,
			),
			'nested_count' => array(
				'description' => __( 'Number of those appearances nested inside another block.', 'block-finder' ),
				'type'        => 'integer',
				'context'     => array( 'view' ),
				'readonly'    => true,
			),
			'instances'    => array(
				'description' => __( 'Each appearance of the block, with its ancestors from outermost to innermost.', 'block-finder' ),
				'type'        => 'array',
				'context'     => array( 'view' ),
				'readonly'    => true,
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'block'        => $block_ref,
						'depth'        => array(
							'description' => __( 'Nesting depth; 0 for top-level blocks.', 'block-finder' ),
							'type'        => 'integer',
						),
						'parent_chain' => array(
							'description' => __( 'Ancestor blocks, outermost first.', 'block-finder' ),
							'type'        => 'array',
							'items'       => $block_ref,
						),
						'via'          => array(
							'description' => __( 'The closest pattern, synced pattern, template part or navigation menu the block was found in, or null when it is directly in the content.', 'block-finder' ),
							'type'        => array( 'object', 'null' ),
							'properties'  => array(
								'type'  => array(
									'type' => 'string',
									'enum' => array( 'pattern', 'wp_block', 'wp_template_part', 'wp_navigation' ),
								),
								'id'    => array(
									'type' => array( 'integer', 'string' ),
								),
								'title' => array(
									'type' => 'string',
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Fill in defaults for missing arguments. Callers such as the Abilities API don't
	 * apply schema defaults, so the service does.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public static function normalize_args( $args ) {
		$args = (array) $args;

		foreach ( self::get_query_schema() as $key => $schema ) {
			if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] ) {
				$args[ $key ] = $schema['default'] ?? null;
			}
		}

		$args['block']             = (string) $args['block'];
		$args['post_status']       = (array) $args['post_status'];
		$args['sources']           = (array) $args['sources'];
		$args['attributes']        = (array) $args['attributes'];
		$args['variation']         = (string) $args['variation'];
		$args['style']             = (string) $args['style'];
		$args['search']            = (string) $args['search'];
		$args['nested']            = (bool) $args['nested'];
		$args['follow_references'] = (bool) $args['follow_references'];
		$args['page']              = max( 1, (int) $args['page'] );
		$args['per_page']          = min( 100, max( 1, (int) $args['per_page'] ) );

		return $args;
	}

	/**
	 * Run a usage query for the current user.
	 *
	 * @param array $args Query arguments (see get_query_schema()).
	 * @return array{items: array, total: int, total_pages: int, page: int, per_page: int}|WP_Error
	 */
	public function query( $args ) {
		$args = self::normalize_args( $args );

		if ( '' === $args['block'] || ! preg_match( '#' . Search_Service::TARGET_PATTERN . '#', $args['block'] ) ) {
			return new WP_Error(
				'block_finder_invalid_block',
				__( 'Provide a block name such as core/paragraph, or a namespace wildcard such as my-plugin/*.', 'block-finder' ),
				array( 'status' => 400 )
			);
		}

		$filters = $this->get_instance_filters( $args );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}

		$results = Result_Access::filter_results(
			$this->search_service->search(
				$args['block'],
				$args['post_type'],
				$args['post_status'],
				Result_Access::filter_sources( $args['sources'] ),
				$args['follow_references'],
				$filters
			)
		);

		$items = array_map( array( $this, 'build_item' ), $results );
		$items = $this->filter_items( $items, $args );
		$items = $this->sort_items( $items, $args['orderby'], $args['order'] );

		$total       = count( $items );
		$total_pages = (int) ceil( $total / $args['per_page'] );

		if ( $total > 0 && $args['page'] > $total_pages ) {
			return new WP_Error(
				'rest_invalid_page_number',
				__( 'The page number requested is larger than the number of pages available.', 'block-finder' ),
				array( 'status' => 400 )
			);
		}

		return array(
			'items'       => array_slice( $items, ( $args['page'] - 1 ) * $args['per_page'], $args['per_page'] ),
			'total'       => $total,
			'total_pages' => $total_pages,
			'page'        => $args['page'],
			'per_page'    => $args['per_page'],
		);
	}

	/**
	 * Build the attribute and style filters, resolving `variation` into the attributes
	 * that identify it. Explicit `attributes` win over the variation's.
	 *
	 * @param array $args Normalized query args.
	 * @return array|WP_Error
	 */
	private function get_instance_filters( $args ) {
		$attributes = $args['attributes'];

		if ( '' !== $args['variation'] ) {
			if ( Search_Service::is_wildcard( $args['block'] ) ) {
				return new WP_Error(
					'block_finder_invalid_variation',
					__( 'A variation can only be used with a specific block, not a wildcard.', 'block-finder' ),
					array( 'status' => 400 )
				);
			}

			$variation_attributes = Search_Service::get_variation_attributes( $args['block'], $args['variation'] );
			if ( null === $variation_attributes ) {
				return new WP_Error(
					'block_finder_invalid_variation',
					/* translators: 1: variation name, 2: block name */
					sprintf( __( 'The %2$s block has no registered variation named "%1$s".', 'block-finder' ), $args['variation'], $args['block'] ),
					array( 'status' => 400 )
				);
			}

			$attributes = array_merge( $variation_attributes, $attributes );
		}

		return array(
			'attributes' => $attributes,
			'style'      => $args['style'],
		);
	}

	/**
	 * Shape a Search_Service row into a response item.
	 *
	 * @param array $result Result row.
	 * @return array
	 */
	private function build_item( $result ) {
		$instances = array();
		$nested    = 0;

		foreach ( $result['block_instances'] as $instance ) {
			if ( ! $instance['is_root'] ) {
				++$nested;
			}

			$via = $instance['via'] ?? null;

			$instances[] = array(
				'block'        => $this->block_ref( $instance['name'] ),
				'depth'        => (int) $instance['depth'],
				'parent_chain' => array_map( array( $this, 'block_ref' ), $instance['parent_chain'] ),
				'via'          => $via ? array(
					'type'  => $via['type'],
					'id'    => is_numeric( $via['id'] ) ? (int) $via['id'] : (string) $via['id'],
					'title' => html_entity_decode( (string) $via['title'], ENT_QUOTES, get_bloginfo( 'charset' ) ),
				) : null,
			);
		}

		return array(
			'id'           => is_numeric( $result['id'] ) ? (int) $result['id'] : (string) $result['id'],
			'title'        => html_entity_decode( (string) $result['title'], ENT_QUOTES, get_bloginfo( 'charset' ) ),
			'source'       => $result['source'],
			'post_type'    => (string) $result['post_type'],
			'status'       => (string) $result['status'],
			'edit_link'    => (string) $result['edit_link'],
			'view_link'    => (string) $result['view_link'],
			'count'        => count( $instances ),
			'nested_count' => $nested,
			'instances'    => $instances,
		);
	}

	/**
	 * Name and title for a block.
	 *
	 * @param string $name Block name.
	 * @return array{name: string, title: string}
	 */
	private function block_ref( $name ) {
		if ( ! isset( $this->block_titles[ $name ] ) ) {
			$type                        = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
			$this->block_titles[ $name ] = $type && $type->title ? $type->title : $name;
		}

		return array(
			'name'  => $name,
			'title' => $this->block_titles[ $name ],
		);
	}

	/**
	 * Apply the `nested` and `search` filters.
	 *
	 * @param array $items Items.
	 * @param array $args  Normalized query args.
	 * @return array
	 */
	private function filter_items( $items, $args ) {
		if ( $args['nested'] ) {
			$items = array_filter( $items, static fn( $item ) => $item['nested_count'] > 0 );
		}

		$search = trim( (string) $args['search'] );
		if ( '' !== $search ) {
			$items = array_filter( $items, static fn( $item ) => false !== mb_stripos( $item['title'], $search ) );
		}

		return array_values( $items );
	}

	/**
	 * Sort items by title or instance count. Count ties fall back to title.
	 *
	 * @param array  $items   Items.
	 * @param string $orderby "title" or "count".
	 * @param string $order   "asc" or "desc".
	 * @return array
	 */
	private function sort_items( $items, $orderby, $order ) {
		$direction = 'desc' === $order ? -1 : 1;

		usort(
			$items,
			static function ( $a, $b ) use ( $orderby, $direction ) {
				$cmp = 'count' === $orderby ? $a['count'] <=> $b['count'] : 0;
				if ( 0 === $cmp ) {
					$cmp = strnatcasecmp( $a['title'], $b['title'] );
				}
				return $cmp * $direction;
			}
		);

		return $items;
	}
}
