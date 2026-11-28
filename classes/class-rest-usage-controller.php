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
 * `GET block-finder/v2/usage`: where a block is used, as JSON. A thin adapter over
 * Usage_Service, which the `block-finder/find-block-usage` ability also uses.
 *
 * Follows core collection conventions: items in the body, totals in
 * `X-WP-Total` / `X-WP-TotalPages`, prev/next `Link` headers, `_fields` support.
 */
class REST_Usage_Controller extends WP_REST_Controller {

	/**
	 * Shared usage query.
	 *
	 * @var Usage_Service
	 */
	private Usage_Service $usage_service;

	/**
	 * Constructor.
	 *
	 * @param Search_Service $search_service Query + parse + cache pipeline.
	 */
	public function __construct( Search_Service $search_service ) {
		$this->usage_service = new Usage_Service( $search_service );
		$this->namespace     = 'block-finder/v2';
		$this->rest_base     = 'usage';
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
	 * Query args for the collection: the shared query schema, validated and sanitized
	 * by core's default `rest_parse_request_arg`.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		$params                      = Usage_Service::get_query_schema();
		$params['block']['required'] = true;

		return array_merge(
			array( 'context' => $this->get_context_param( array( 'default' => 'view' ) ) ),
			$params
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
	 * Run the shared usage query and return one page as a core-style collection.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$result = $this->usage_service->query( $request->get_params() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data = array();
		foreach ( $result['items'] as $item ) {
			$data[] = $this->prepare_response_for_collection( $this->prepare_item_for_response( $item, $request ) );
		}

		$response = rest_ensure_response( $data );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) $result['total_pages'] );
		$this->add_pagination_links( $response, $request, $result['page'], $result['total_pages'] );

		return $response;
	}

	/**
	 * Apply context and `_fields` filtering to one item.
	 *
	 * @param array           $item    Item from Usage_Service::query().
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
		if ( ! $this->schema ) {
			$this->schema = array(
				'$schema'    => 'http://json-schema.org/draft-04/schema#',
				'title'      => 'block-finder-usage',
				'type'       => 'object',
				'properties' => Usage_Service::get_item_schema_properties(),
			);
		}

		return $this->add_additional_fields_schema( $this->schema );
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
