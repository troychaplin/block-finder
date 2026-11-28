<?php
/**
 * Per-user scoping of search sources and results.
 *
 * @package Block_Finder
 */

namespace Block_Finder;

/**
 * The search cache is shared across users, so every user-facing entry point
 * (REST, abilities, editor integrations) scopes sources before searching and
 * results after. The CLI does not: the shell is its auth boundary.
 */
class Result_Access {

	/**
	 * Sources that require the edit_theme_options capability.
	 *
	 * @var string[]
	 */
	const THEME_SOURCES = array( 'templates', 'parts', 'navigation', 'widgets' );

	/**
	 * Drop sources the current user can't access. Site Editor and widget sources require theme-level edit caps.
	 *
	 * @param string[] $sources Requested sources.
	 * @return string[]
	 */
	public static function filter_sources( $sources ) {
		if ( current_user_can( 'edit_theme_options' ) ) {
			return array_values( $sources );
		}

		return array_values( array_diff( $sources, self::THEME_SOURCES ) );
	}

	/**
	 * Keep only the result rows the current user may see.
	 *
	 * @param array $results Rows from Search_Service::search().
	 * @return array
	 */
	public static function filter_results( $results ) {
		return array_values( array_filter( $results, array( self::class, 'can_see_result' ) ) );
	}

	/**
	 * Whether the current user may see a result row.
	 *
	 * Post-backed rows (posts and synced patterns) require `edit_post` on that post, which
	 * covers other authors' drafts and private posts the same way wp-admin list tables do.
	 * Template, part and widget rows require `edit_theme_options`; navigation menus are
	 * posts whose edit capabilities core maps to `edit_theme_options`. Registered
	 * patterns come from theme or plugin code rather than user content.
	 *
	 * @param array $result Result row.
	 * @return bool
	 */
	public static function can_see_result( $result ) {
		$source = $result['source'] ?? 'post';

		if ( in_array( $source, array( 'template', 'part', 'widget' ), true ) ) {
			return current_user_can( 'edit_theme_options' );
		}

		if ( 'pattern' === $source && ! is_numeric( $result['id'] ) ) {
			return true;
		}

		return current_user_can( 'edit_post', (int) $result['id'] );
	}
}
