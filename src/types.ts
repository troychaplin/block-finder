export interface Option {
	value: string;
	label: string;
}

/**
 * Settings printed by Dashboard::get_settings().
 */
export interface Settings {
	blocks: Option[];
	sources: Option[];
	postTypes: Option[];
	statuses: Option[];
}

export interface BlockRef {
	name: string;
	title: string;
}

export interface Instance {
	block: BlockRef;
	depth: number;
	parent_chain: BlockRef[];
}

export type Source = 'post' | 'pattern' | 'template' | 'part';

/**
 * One item from GET block-finder/v2/usage.
 */
export interface UsageItem {
	id: number | string;
	title: string;
	source: Source;
	post_type: string;
	status: string;
	edit_link: string;
	view_link: string;
	count: number;
	nested_count: number;
	instances: Instance[];
}

export interface UsageQuery {
	block: string;
	sources: string[];
	post_type: string;
	post_status: string[];
	nested: boolean;
	search: string;
	orderby: 'title' | 'count';
	order: 'asc' | 'desc';
	page: number;
	per_page: number;
}

export interface UsagePage {
	items: UsageItem[];
	total: number;
	totalPages: number;
}
