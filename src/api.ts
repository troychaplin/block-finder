import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import type { UsagePage, UsageQuery, UsageItem } from './types';

const ROUTE = '/block-finder/v2/usage';

/**
 * Fetch one page of block usage.
 *
 * @param query  Query args for the v2 endpoint.
 * @param signal Abort signal, so superseded requests can be cancelled.
 * @return Items plus totals read from the X-WP-Total headers.
 */
export async function fetchUsage(query: UsageQuery, signal?: AbortSignal): Promise<UsagePage> {
	const response = await apiFetch<UsageItem[], false>({
		path: addQueryArgs(ROUTE, { ...query, search: query.search || undefined }),
		parse: false,
		signal,
	});

	return {
		items: (await response.json()) as UsageItem[],
		total: Number(response.headers.get('X-WP-Total') ?? 0),
		totalPages: Number(response.headers.get('X-WP-TotalPages') ?? 0),
	};
}

/**
 * Fetch every matching item, 100 at a time (used for CSV export).
 *
 * @param query Query args; page and per_page are overridden.
 * @return All items.
 */
export async function fetchAllUsage(query: UsageQuery): Promise<UsageItem[]> {
	const items: UsageItem[] = [];
	let page = 1;
	let totalPages = 1;

	do {
		const result = await fetchUsage({ ...query, page, per_page: 100 });
		items.push(...result.items);
		totalPages = result.totalPages;
		page++;
	} while (page <= totalPages);

	return items;
}
