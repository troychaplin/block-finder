export interface Option {
	value: string;
	label: string;
}

/**
 * Settings printed by Dashboard::get_settings().
 */
export interface BlockFilterOptions {
	variations: Option[];
	styles: Option[];
}

export interface Settings {
	blocks: Option[];
	/**
	 * Server-registered variations and styles, for blocks that have any.
	 */
	blockFilters: Record<string, BlockFilterOptions>;
	sources: Option[];
	postTypes: Option[];
	statuses: Option[];
}

export interface BlockRef {
	name: string;
	title: string;
}

export type ReferenceType = 'pattern' | 'wp_block' | 'wp_template_part' | 'wp_navigation';

export interface Via {
	type: ReferenceType;
	id: number | string;
	title: string;
}

export interface Instance {
	block: BlockRef;
	depth: number;
	parent_chain: BlockRef[];
	via: Via | null;
}

export type Source = 'post' | 'pattern' | 'template' | 'part' | 'navigation' | 'widget';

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
	follow_references: boolean;
	variation?: string;
	style?: string;
	attributes?: Record<string, string | number | boolean>;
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

/**
 * Advanced search options: what counts as a match.
 */
export interface SearchOptions {
	followReferences: boolean;
	variation: string;
	style: string;
	/**
	 * Attribute values to match, e.g. from the editor's active block variation.
	 */
	attributes: Record<string, string | number | boolean>;
	/**
	 * Human-readable name for `attributes`, e.g. the variation title "YouTube".
	 */
	attributesLabel: string;
}

export const DEFAULT_SEARCH_OPTIONS: SearchOptions = {
	followReferences: false,
	variation: '',
	style: '',
	attributes: {},
	attributesLabel: '',
};

/**
 * Search form values. Results reflect the last submitted criteria.
 */
export interface SearchCriteria {
	block: string | null;
	/**
	 * Source values, e.g. `post`, `pattern`.
	 */
	sources: string[];
	/**
	 * Post type slug, or `all`. Only applies to posts.
	 */
	postType: string;
	/**
	 * Only apply to posts and synced patterns.
	 */
	statuses: string[];
	options: SearchOptions;
}
