<?php
/**
 * REST API controller for block usage (v2).
 *
 * @package Block_Finder
 */

namespace Block_Finder;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET block-finder/v2/usage`: where a block is used, as JSON.
 *
 * Follows core collection conventions: items in the body, totals in
 * `X-WP-Total` / `X-WP-TotalPages`, prev/next `Link` headers, `_fields` support.
 */
class REST_Usage_Controller extends WP_REST_Controller {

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
		$this->namespace      = 'block-finder/v2';
		$this->rest_base      = 'usage';
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Query args for the collection.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		return array(
			'context'           => $this->get_context_param( array( 'default' => 'view' ) ),
			'block'             => array(
				'description'       => __( 'Block name to search for (e.g. core/paragraph), or a namespace wildcard (e.g. my-plugin/*). The block does not need to be registered.', 'block-finder' ),
				'type'              => 'string',
				'required'          => true,
				'pattern'           => Search_Service::TARGET_PATTERN,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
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
				'description'       => __( 'Post type slug, or "all" for every public post type that supports the editor. Only applies to the "posts" source.', 'block-finder' ),
				'type'              => 'string',
				'default'           => 'all',
				'enum'              => array_merge( array( 'all' ), Post_Types::get_editor_post_type_names() ),
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_key',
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
				'description'       => __( 'Only count instances of this registered block variation (e.g. "post" for core/navigation-link). Requires a specific block, not a wildcard.', 'block-finder' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_key',
			),
			'style'             => array(
				'description'       => __( 'Only count instances using this block style (e.g. "outline" for core/button). The default style also matches blocks with no style class.', 'block-finder' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_key',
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
				'description'       => __( 'Limit results to items whose title contains this text.', 'block-finder' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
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
	 * Only users who can edit posts may search.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		if ( current_user_can( 'edit_posts' ) ) {
			return true;
		}

		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to search for blocks.', 'block-finder' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Search, then filter, sort and paginate for the current user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$filters = $this->get_instance_filters( $request );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}

		$sources = Result_Access::filter_sources( (array) $request['sources'] );
		$results = Result_Access::filter_results(
			$this->search_service->search(
				$request['block'],
				$request['post_type'],
				(array) $request['post_status'],
				$sources,
				(bool) $request['follow_references'],
				$filters
			)
		);

		$items = array_map( array( $this, 'build_item' ), $results );
		$items = $this->filter_items( $items, $request );
		$items = $this->sort_items( $items, $request['orderby'], $request['order'] );

		$total       = count( $items );
		$per_page    = (int) $request['per_page'];
		$page        = (int) $request['page'];
		$total_pages = (int) ceil( $total / $per_page );

		if ( $total > 0 && $page > $total_pages ) {
			return new WP_Error(
				'rest_invalid_page_number',
				__( 'The page number requested is larger than the number of pages available.', 'block-finder' ),
				array( 'status' => 400 )
			);
		}

		$data = array();
		foreach ( array_slice( $items, ( $page - 1 ) * $per_page, $per_page ) as $item ) {
			$data[] = $this->prepare_response_for_collection( $this->prepare_item_for_response( $item, $request ) );
		}

		$response = rest_ensure_response( $data );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $total_pages );
		$this->add_pagination_links( $response, $request, $page, $total_pages );

		return $response;
	}

	/**
	 * Build the attribute and style filters from the request, resolving `variation`
	 * into the attributes that identify it. Explicit `attributes` win over the variation's.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	private function get_instance_filters( $request ) {
		$attributes = (array) $request['attributes'];
		$variation  = (string) $request['variation'];

		if ( '' !== $variation ) {
			if ( Search_Service::is_wildcard( $request['block'] ) ) {
				return new WP_Error(
					'rest_invalid_param',
					__( 'A variation can only be used with a specific block, not a wildcard.', 'block-finder' ),
					array( 'status' => 400 )
				);
			}

			$variation_attributes = Search_Service::get_variation_attributes( $request['block'], $variation );
			if ( null === $variation_attributes ) {
				return new WP_Error(
					'rest_invalid_param',
					/* translators: 1: variation name, 2: block name */
					sprintf( __( 'The %2$s block has no registered variation named "%1$s".', 'block-finder' ), $variation, $request['block'] ),
					array( 'status' => 400 )
				);
			}

			$attributes = array_merge( $variation_attributes, $attributes );
		}

		return array(
			'attributes' => $attributes,
			'style'      => (string) $request['style'],
		);
	}

	/**
	 * Apply context and `_fields` filtering to one item.
	 *
	 * @param array           $item    Item built by build_item().
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function prepare_item_for_response( $item, $request ) {
		$context = ! empty( $request['context'] ) ? $request['context'] : 'view';
		$fields  = $this->get_fields_for_response( $request );
		$data    = array();

		foreach ( $item as $key => $value ) {
			if ( rest_is_field_included( $key, $fields ) ) {
				$data[ $key ] = $value;
			}
		}

		$data = $this->add_additional_fields_to_object( $data, $request );
		$data = $this->filter_response_by_context( $data, $context );

		return rest_ensure_response( $data );
	}

	/**
	 * Item schema.
	 *
	 * @return array
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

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

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'block-finder-usage',
			'type'       => 'object',
			'properties' => array(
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
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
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
	 * @param array           $items   Items.
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private function filter_items( $items, $request ) {
		if ( $request['nested'] ) {
			$items = array_filter( $items, static fn( $item ) => $item['nested_count'] > 0 );
		}

		$search = trim( (string) $request['search'] );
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

	/**
	 * Add prev/next Link headers, as core collections do.
	 *
	 * @param WP_REST_Response $response    Response.
	 * @param WP_REST_Request  $request     Request.
	 * @param int              $page        Current page.
	 * @param int              $total_pages Total pages.
	 */
	private function add_pagination_links( $response, $request, $page, $total_pages ) {
		$base = add_query_arg(
			urlencode_deep( $request->get_query_params() ),
			rest_url( $this->namespace . '/' . $this->rest_base )
		);

		if ( $page > 1 ) {
			$response->link_header( 'prev', add_query_arg( 'page', min( $page - 1, $total_pages ), $base ) );
		}
		if ( $page < $total_pages ) {
			$response->link_header( 'next', add_query_arg( 'page', $page + 1, $base ) );
		}
	}
}
