import type { View } from '@wordpress/dataviews/wp';
import type { SearchCriteria, Settings, UsageQuery } from './types';
import { DEFAULT_SEARCH_OPTIONS } from './types';

/**
 * Source values in items map to these `sources` request values.
 */
const SOURCE_TO_REQUEST: Record<string, string> = {
	post: 'posts',
	pattern: 'patterns',
	template: 'templates',
	part: 'parts',
	navigation: 'navigation',
	widget: 'widgets',
};

/**
 * Table layout: compact rows, everything left-aligned. Column spacing is in style.scss.
 */
export const TABLE_LAYOUT = {
	density: 'compact' as const,
	styles: {
		count: { align: 'start' as const },
	},
};

// Results only: the search form owns what is searched, the view owns sorting and paging.
export const DEFAULT_VIEW: View = {
	type: 'table',
	page: 1,
	perPage: 10,
	sort: { field: 'title', direction: 'asc' },
	titleField: 'title',
	fields: ['source', 'status', 'count', 'nested'],
	filters: [],
	layout: TABLE_LAYOUT,
};

/**
 * Form values for a fresh search: posts, published only, like 1.x.
 *
 * @param settings Widget settings.
 * @param block    Block to search for.
 * @return Criteria.
 */
export function getDefaultCriteria(
	settings: Settings,
	block: string | null = null
): SearchCriteria {
	return {
		block,
		sources: settings.sources.some(source => source.value === 'post') ? ['post'] : [],
		postType: 'all',
		statuses: ['publish'],
		options: { ...DEFAULT_SEARCH_OPTIONS },
	};
}

/**
 * Whether posts or synced patterns are searched, i.e. whether statuses apply.
 *
 * @param sources Selected source values.
 * @return Whether post statuses apply.
 */
export function statusesApply(sources: string[]): boolean {
	return sources.includes('post') || sources.includes('pattern');
}

/**
 * Translate submitted form values plus the results view into v2 query args.
 *
 * @param criteria Submitted search form values (with a block).
 * @param view     Current results view (sorting and paging).
 * @return Query args.
 */
export function criteriaToQuery(
	criteria: SearchCriteria & { block: string },
	view: View
): UsageQuery {
	const { options } = criteria;

	return {
		block: criteria.block,
		sources: criteria.sources.map(value => SOURCE_TO_REQUEST[value]).filter(Boolean),
		post_type: criteria.sources.includes('post') ? criteria.postType || 'all' : 'all',
		post_status: criteria.statuses,
		nested: false,
		follow_references: options.followReferences,
		variation: options.variation || undefined,
		style: options.style || undefined,
		attributes: Object.keys(options.attributes).length ? options.attributes : undefined,
		search: '',
		orderby: view.sort?.field === 'count' ? 'count' : 'title',
		order: view.sort?.direction === 'desc' ? 'desc' : 'asc',
		page: view.page ?? 1,
		per_page: view.perPage ?? 10,
	};
}
