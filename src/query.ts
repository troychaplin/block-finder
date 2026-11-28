import type { View } from '@wordpress/dataviews/wp';
import type { Settings, UsageQuery } from './types';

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

// List suits the narrow dashboard column; table stays available for wide screens.
export const DEFAULT_VIEW: View = {
	type: 'list',
	search: '',
	page: 1,
	perPage: 10,
	sort: { field: 'title', direction: 'asc' },
	titleField: 'title',
	fields: ['source', 'status', 'count', 'nested', 'location'],
	filters: [
		{ field: 'source', operator: 'isAny', value: ['post'] },
		{ field: 'status', operator: 'isAny', value: ['publish'] },
	],
	layout: {},
};

/**
 * Translate a DataViews view into v2 query args.
 *
 * An empty or removed source / status filter means "any".
 *
 * @param block            Block being searched.
 * @param view             Current view.
 * @param settings         Widget settings.
 * @param followReferences Whether to follow synced pattern, template part and navigation references.
 * @return Query args.
 */
export function viewToQuery(
	block: string,
	view: View,
	settings: Settings,
	followReferences = false
): UsageQuery {
	const filter = (field: string) =>
		(view.filters ?? []).find(f => f.field === field && f.value !== undefined);

	const sourceValues: string[] = filter('source')?.value?.length
		? filter('source')!.value
		: settings.sources.map(source => source.value);
	const statusValues: string[] = filter('status')?.value?.length
		? filter('status')!.value
		: settings.statuses.map(status => status.value);

	return {
		block,
		sources: sourceValues.map(value => SOURCE_TO_REQUEST[value]).filter(Boolean),
		post_type: filter('post_type')?.value || 'all',
		post_status: statusValues,
		nested: filter('nested')?.value === 'yes',
		follow_references: followReferences,
		search: view.search ?? '',
		orderby: view.sort?.field === 'count' ? 'count' : 'title',
		order: view.sort?.direction === 'desc' ? 'desc' : 'asc',
		page: view.page ?? 1,
		per_page: view.perPage ?? 10,
	};
}
