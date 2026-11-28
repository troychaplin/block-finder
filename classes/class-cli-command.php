<?php
/**
 * WP-CLI command for Block Finder.
 *
 * @package Block_Finder
 */

namespace Block_Finder;

use WP_CLI;

/**
 * Run block-usage searches from the command line.
 *
 * Wraps `Search_Service` and skips the REST permission gate — CLI execution is
 * the auth boundary, same convention core's `wp post list` follows.
 */
class CLI_Command {

	/**
	 * Search backend.
	 *
	 * @var Search_Service
	 */
	private Search_Service $search_service;

	/**
	 * Allowed post statuses (matches the REST endpoint enum).
	 *
	 * @var string[]
	 */
	private const ALLOWED_STATUSES = array( 'publish', 'draft', 'pending', 'future', 'private' );

	/**
	 * Allowed search sources (matches the REST endpoint enum).
	 *
	 * @var string[]
	 */
	private const ALLOWED_SOURCES = array( 'posts', 'patterns', 'templates', 'parts', 'navigation', 'widgets' );

	/**
	 * Default columns for table / CSV output.
	 *
	 * @var string
	 */
	private const DEFAULT_FIELDS = 'id,title,source,status,count,nested,url';

	/**
	 * Constructor.
	 *
	 * @param Search_Service $search_service Shared search service.
	 */
	public function __construct( Search_Service $search_service ) {
		$this->search_service = $search_service;
	}

	/**
	 * Search posts for usage of a specific block.
	 *
	 * ## OPTIONS
	 *
	 * <block>
	 * : The block name to search for, e.g. core/paragraph or my-plugin/custom-block, or a namespace wildcard such as my-plugin/*. The block does not need to be registered, so blocks from deactivated plugins can be found.
	 *
	 * [--post-type=<slug>]
	 * : A specific post type slug, or "all" for every editor-supporting public type.
	 * ---
	 * default: all
	 * ---
	 *
	 * [--post-status=<list>]
	 * : Comma-separated post statuses. Allowed: publish, draft, pending, future, private.
	 * ---
	 * default: publish
	 * ---
	 *
	 * [--sources=<list>]
	 * : Comma-separated sources to search. Allowed: posts, patterns, templates, parts, navigation, widgets. Templates, parts and navigation apply to block themes; widgets to classic themes.
	 * ---
	 * default: posts
	 * ---
	 *
	 * [--variation=<name>]
	 * : Only count instances of this registered block variation, e.g. "post" for core/navigation-link.
	 *
	 * [--style=<name>]
	 * : Only count instances using this block style, e.g. "outline" for core/button.
	 *
	 * [--attr=<list>]
	 * : Only count instances whose attributes have these values. Comma-separated key=value pairs; dot paths reach nested values, e.g. providerNameSlug=youtube or layout.type=flex.
	 *
	 * [--follow-references]
	 * : Also find the block inside synced patterns, template parts and navigation menus that the content references.
	 *
	 * [--filter=<filter>]
	 * : Only return posts with at least one nested (InnerBlock) instance when set to "nested".
	 * ---
	 * default: all
	 * options:
	 *   - all
	 *   - nested
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format. "count" returns a single integer; "ids" returns one ID per line.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - count
	 *   - ids
	 * ---
	 *
	 * [--fields=<list>]
	 * : Comma-separated list of fields for table/csv/json output. Available: id, title, source, status, count, nested, url.
	 *
	 * ## EXAMPLES
	 *
	 *     # Quick check on a core block
	 *     $ wp block-finder search core/paragraph
	 *
	 *     # CSV export for an audit
	 *     $ wp block-finder search core/group --post-type=page --format=csv > group_usage.csv
	 *
	 *     # CI-friendly: exit code by post count
	 *     $ test "$(wp block-finder search my-plugin/deprecated --format=count)" -eq 0
	 *
	 *     # Pipe IDs into another command
	 *     $ wp block-finder search core/heading --filter=nested --format=ids | xargs -I {} wp post get {}
	 *
	 *     # Search across drafts too
	 *     $ wp block-finder search core/cover --post-status=publish,draft
	 *
	 *     # Every block from one plugin, even if the plugin is deactivated
	 *     $ wp block-finder search 'my-plugin/*' --format=count
	 *
	 *     # YouTube embeds only
	 *     $ wp block-finder search core/embed --attr=providerNameSlug=youtube
	 *
	 *     # Outline buttons
	 *     $ wp block-finder search core/button --style=outline --format=count
	 *
	 *     # Count posts that show a block through a synced pattern or template part too
	 *     $ wp block-finder search core/button --follow-references --format=count
	 *
	 *     # Include block-theme templates and patterns in the search
	 *     $ wp block-finder search core/heading --sources=posts,templates,parts,patterns
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments (block name).
	 * @param array $assoc_args Named arguments.
	 */
	public function search( $args, $assoc_args ) {
		$block = (string) $args[0];

		if ( ! preg_match( '#' . Search_Service::TARGET_PATTERN . '#', $block ) ) {
			WP_CLI::error( sprintf( 'Invalid block name: %s. Use namespace/name (e.g. core/paragraph) or namespace/* (e.g. my-plugin/*).', $block ) );
		}
		$post_type  = (string) ( $assoc_args['post-type'] ?? 'all' );
		$filter     = (string) ( $assoc_args['filter'] ?? 'all' );
		$format     = (string) ( $assoc_args['format'] ?? 'table' );
		$fields_arg = (string) ( $assoc_args['fields'] ?? self::DEFAULT_FIELDS );
		$statuses   = $this->parse_status_list( (string) ( $assoc_args['post-status'] ?? 'publish' ) );
		$sources    = $this->parse_sources_list( (string) ( $assoc_args['sources'] ?? 'posts' ) );

		$follow  = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'follow-references', false );
		$filters = array(
			'attributes' => $this->parse_attribute_list( (string) ( $assoc_args['attr'] ?? '' ) ),
			'style'      => (string) ( $assoc_args['style'] ?? '' ),
		);

		if ( ! empty( $assoc_args['variation'] ) ) {
			if ( Search_Service::is_wildcard( $block ) ) {
				WP_CLI::error( '--variation can only be used with a specific block, not a wildcard.' );
			}
			$variation_attributes = Search_Service::get_variation_attributes( $block, (string) $assoc_args['variation'] );
			if ( null === $variation_attributes ) {
				WP_CLI::error( sprintf( 'The %s block has no registered variation named "%s".', $block, $assoc_args['variation'] ) );
			}
			$filters['attributes'] = array_merge( $variation_attributes, $filters['attributes'] );
		}

		$results = $this->search_service->search( $block, $post_type, $statuses, $sources, $follow, $filters );

		if ( 'nested' === $filter ) {
			$results = array_values(
				array_filter(
					$results,
					static function ( $result ) {
						foreach ( $result['block_instances'] as $instance ) {
							if ( ! $instance['is_root'] ) {
								return true;
							}
						}
						return false;
					}
				)
			);
		}

		if ( 'count' === $format ) {
			WP_CLI::log( (string) count( $results ) );
			return;
		}

		if ( 'ids' === $format ) {
			foreach ( $results as $result ) {
				WP_CLI::log( (string) $result['id'] );
			}
			return;
		}

		$rows   = array_map( array( $this, 'flatten_result' ), $results );
		$fields = array_values( array_filter( array_map( 'trim', explode( ',', $fields_arg ) ) ) );

		WP_CLI\Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Reduce a search result to a flat row suitable for table / csv / json output.
	 *
	 * @param array $result Result row from Search_Service::search().
	 * @return array
	 */
	private function flatten_result( $result ) {
		$total  = count( $result['block_instances'] );
		$nested = 0;
		foreach ( $result['block_instances'] as $instance ) {
			if ( ! $instance['is_root'] ) {
				++$nested;
			}
		}

		return array(
			'id'     => $result['id'],
			'title'  => $result['title'],
			'source' => $result['source'] ?? 'post',
			'status' => $result['status'],
			'count'  => $total,
			'nested' => $nested,
			'url'    => $result['edit_link'],
		);
	}

	/**
	 * Parse `key=value,key2=value2` into an attribute filter.
	 *
	 * @param string $raw Comma-separated pairs.
	 * @return array<string, string>
	 */
	private function parse_attribute_list( $raw ) {
		$attributes = array();

		foreach ( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) as $pair ) {
			if ( ! str_contains( $pair, '=' ) ) {
				WP_CLI::error( sprintf( 'Invalid --attr value: %s. Use key=value.', $pair ) );
			}
			list( $key, $value ) = array_map( 'trim', explode( '=', $pair, 2 ) );
			$attributes[ $key ]  = $value;
		}

		return $attributes;
	}

	/**
	 * Parse a comma-separated sources list, erroring on any value that's not in the allowed set.
	 *
	 * @param string $raw Comma-separated sources.
	 * @return string[]
	 */
	private function parse_sources_list( $raw ) {
		$requested = array_values(
			array_filter(
				array_map( 'trim', explode( ',', $raw ) )
			)
		);

		if ( empty( $requested ) ) {
			return array( 'posts' );
		}

		$invalid = array_diff( $requested, self::ALLOWED_SOURCES );
		if ( ! empty( $invalid ) ) {
			WP_CLI::error(
				sprintf(
					'Unknown source(s): %s. Allowed: %s.',
					implode( ', ', $invalid ),
					implode( ', ', self::ALLOWED_SOURCES )
				)
			);
		}

		return $requested;
	}

	/**
	 * Parse a comma-separated status list, erroring on any value that's not in the allowed set.
	 *
	 * @param string $raw Comma-separated statuses.
	 * @return string[]
	 */
	private function parse_status_list( $raw ) {
		$requested = array_values(
			array_filter(
				array_map( 'trim', explode( ',', $raw ) )
			)
		);

		if ( empty( $requested ) ) {
			return array( 'publish' );
		}

		$invalid = array_diff( $requested, self::ALLOWED_STATUSES );
		if ( ! empty( $invalid ) ) {
			WP_CLI::error(
				sprintf(
					'Unknown post status(es): %s. Allowed: %s.',
					implode( ', ', $invalid ),
					implode( ', ', self::ALLOWED_STATUSES )
				)
			);
		}

		return $requested;
	}
}
