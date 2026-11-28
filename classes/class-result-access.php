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
	 * Drop sources the current user can't access. Site Editor sources require theme-level edit caps.
	 *
	 * @param string[] $sources Requested sources.
	 * @return string[]
	 */
	public static function filter_sources( $sources ) {
		if ( current_user_can( 'edit_theme_options' ) ) {
			return array_values( $sources );
		}

		return array_values( array_diff( $sources, array( 'templates', 'parts' ) ) );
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
	 * Template / part rows are gated by `edit_theme_options` in filter_sources(), and
	 * registered patterns come from theme or plugin code rather than user content.
	 *
	 * @param array $result Result row.
	 * @return bool
	 */
	public static function can_see_result( $result ) {
		$source = $result['source'] ?? 'post';

		if ( 'template' === $source || 'part' === $source ) {
			return current_user_can( 'edit_theme_options' );
		}

		if ( 'pattern' === $source && ! is_numeric( $result['id'] ) ) {
			return true;
		}

		return current_user_can( 'edit_post', (int) $result['id'] );
	}
}
