<?php
/**
 * Abilities API registration (WordPress 6.9+).
 *
 * @package Block_Finder
 */

namespace Block_Finder;

use WP_Error;

/**
 * Registers `block-finder/find-block-usage`, a read-only ability that answers
 * "where is this block used?". It is a thin adapter over Usage_Service, the same
 * query the dashboard and REST API use, so it returns the same items under the
 * same permission rules. Agents (MCP), the command palette and other plugins can
 * discover and run it through the Abilities API.
 */
class Abilities {

	/**
	 * Ability category.
	 *
	 * @var string
	 */
	const CATEGORY = 'block-finder';

	/**
	 * Ability name.
	 *
	 * @var string
	 */
	const FIND_BLOCK_USAGE = 'block-finder/find-block-usage';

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
	}

	/**
	 * Register hooks. Does nothing on WordPress versions without the Abilities API.
	 */
	public function init() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the Block Finder ability category.
	 */
	public function register_category() {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Block Finder', 'block-finder' ),
				'description' => __( 'Find where blocks are used across the site.', 'block-finder' ),
			)
		);
	}

	/**
	 * Register the abilities.
	 */
	public function register_abilities() {
		wp_register_ability(
			self::FIND_BLOCK_USAGE,
			array(
				'label'               => __( 'Find block usage', 'block-finder' ),
				'description'         => __( 'Find where a block is used across posts, patterns, templates, template parts, navigation menus and widgets. Returns each matching item with how many times the block appears, how many of those are nested inside other blocks, where each appearance sits, and links to edit it. Accepts a block name (core/paragraph) or a namespace wildcard (my-plugin/*), and can narrow by source, post type, status, block style, variation or attribute values. Only returns content the current user can edit.', 'block-finder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => self::get_input_schema(),
				'output_schema'       => self::get_output_schema(),
				'execute_callback'    => array( $this, 'execute_find_block_usage' ),
				'permission_callback' => array( $this, 'can_find_block_usage' ),
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array(
						'public' => true,
					),
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Input schema: the shared usage query arguments, with `block` required.
	 *
	 * @return array
	 */
	public static function get_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => Usage_Service::get_query_schema(),
			'required'             => array( 'block' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Output schema: one page of usage items plus totals.
	 *
	 * @return array
	 */
	public static function get_output_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'items'       => array(
					'description' => __( 'Items on this page.', 'block-finder' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => Usage_Service::get_item_schema_properties(),
					),
				),
				'total'       => array(
					'description' => __( 'Total number of matching items.', 'block-finder' ),
					'type'        => 'integer',
				),
				'total_pages' => array(
					'description' => __( 'Total number of pages.', 'block-finder' ),
					'type'        => 'integer',
				),
				'page'        => array(
					'description' => __( 'Current page.', 'block-finder' ),
					'type'        => 'integer',
				),
				'per_page'    => array(
					'description' => __( 'Items per page.', 'block-finder' ),
					'type'        => 'integer',
				),
			),
		);
	}

	/**
	 * Same gate as the REST endpoint; results are further scoped per item.
	 *
	 * @param mixed $input Ability input (unused).
	 * @return bool
	 */
	public function can_find_block_usage( $input = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature required by the Abilities API.
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Run the usage query.
	 *
	 * @param mixed $input Ability input.
	 * @return array|WP_Error
	 */
	public function execute_find_block_usage( $input = null ) {
		$input = is_array( $input ) ? $input : array();

		if ( empty( $input['block'] ) || ! is_string( $input['block'] ) ) {
			return new WP_Error(
				'block_finder_missing_block',
				__( 'A block name is required, such as core/paragraph or my-plugin/*.', 'block-finder' )
			);
		}

		return $this->usage_service->query( $input );
	}
}
