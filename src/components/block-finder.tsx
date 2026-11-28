import { Suspense, lazy, useEffect, useMemo, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, Spinner, ToggleControl } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import type { View } from '@wordpress/dataviews/wp';
import { __, _n, sprintf } from '@wordpress/i18n';
import type { SearchOptions, Settings, UsageItem } from '../types';
import { DEFAULT_SEARCH_OPTIONS } from '../types';
import { fetchUsage } from '../api';
import BlockPicker from './block-picker';
import { DEFAULT_VIEW, viewToQuery } from '../query';

// DataViews is large; only download it once someone actually searches.
const UsageView = lazy(() => import(/* webpackChunkName: "usage-view" */ './usage-view'));

interface BlockFinderProps {
	settings: Settings;
	/**
	 * Block to search for on mount, e.g. when opened from the editor.
	 */
	initialBlock?: string | null;
	/**
	 * Search options to start with, e.g. the attributes of the editor block's active variation.
	 */
	initialOptions?: Partial<SearchOptions>;
	/**
	 * Open edit and view links in a new tab (used in the editor, so the user keeps their place).
	 */
	openLinksInNewTab?: boolean;
}

/**
 * Block picker plus results. Self-contained so other hosts (an editor modal, a
 * future Gutenberg dashboard widget) can render it with the same settings.
 *
 * @param props                   Component props.
 * @param props.settings          Widget settings from Dashboard::get_settings().
 * @param props.initialBlock      Block to search for on mount.
 * @param props.initialOptions    Search options to start with.
 * @param props.openLinksInNewTab Open edit and view links in a new tab.
 */
export default function BlockFinder({
	settings,
	initialBlock = null,
	initialOptions = {},
	openLinksInNewTab = false,
}: BlockFinderProps) {
	const [block, setBlock] = useState<string | null>(initialBlock);
	const [view, setView] = useState<View>(DEFAULT_VIEW);
	const [options, setOptions] = useState<SearchOptions>({
		...DEFAULT_SEARCH_OPTIONS,
		...initialOptions,
	});
	const blockFilters = block ? settings.blockFilters?.[block] : undefined;

	/**
	 * Update search options and go back to the first page.
	 *
	 * @param changes Options to change.
	 */
	const updateOptions = (changes: Partial<SearchOptions>) => {
		setOptions(current => ({ ...current, ...changes }));
		setView(current => ({ ...current, page: 1 }));
	};
	const [items, setItems] = useState<UsageItem[]>([]);
	const [total, setTotal] = useState(0);
	const [totalPages, setTotalPages] = useState(0);
	const [isLoading, setIsLoading] = useState(false);
	const [error, setError] = useState<string | null>(null);

	const blockLabel = useMemo(() => {
		const option = settings.blocks.find(b => b.value === block);
		// Strip the "(not in inserter)" suffix the picker adds.
		return option ? option.label.replace(/\s+\(.*\)$/, '') : (block ?? '');
	}, [block, settings.blocks]);

	const query = useMemo(
		() => (block ? viewToQuery(block, view, settings, options) : null),
		[block, view, settings, options]
	);

	useEffect(() => {
		if (!query) {
			return;
		}

		const controller = new AbortController();
		setIsLoading(true);
		setError(null);

		fetchUsage(query, controller.signal)
			.then(result => {
				setItems(result.items);
				setTotal(result.total);
				setTotalPages(result.totalPages);
				speak(
					sprintf(
						/* translators: 1: number of results, 2: block title */
						_n(
							'%1$d result for %2$s.',
							'%1$d results for %2$s.',
							result.total,
							'block-finder'
						),
						result.total,
						blockLabel
					)
				);
			})
			.catch((err: { name?: string; message?: string }) => {
				if (err?.name === 'AbortError') {
					return;
				}
				setItems([]);
				setTotal(0);
				setTotalPages(0);
				setError(err?.message ?? __('The search failed.', 'block-finder'));
			})
			.finally(() => {
				if (!controller.signal.aborted) {
					setIsLoading(false);
				}
			});

		return () => controller.abort();
		// blockLabel only feeds the announcement; it changes together with `query`.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [query]);

	return (
		<div className="block-finder">
			<BlockPicker
				options={settings.blocks}
				value={block}
				onChange={next => {
					setBlock(next);
					// Variations, styles and attributes belong to the previous block.
					updateOptions({
						variation: '',
						style: '',
						attributes: {},
						attributesLabel: '',
					});
				}}
			/>

			{blockFilters &&
				(blockFilters.variations.length > 0 || blockFilters.styles.length > 0) && (
					<div className="block-finder-match">
						{blockFilters.variations.length > 0 && (
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={__('Variation', 'block-finder')}
								value={options.variation}
								options={[
									{ value: '', label: __('Any variation', 'block-finder') },
									...blockFilters.variations,
								]}
								onChange={variation => updateOptions({ variation })}
							/>
						)}
						{blockFilters.styles.length > 0 && (
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={__('Style', 'block-finder')}
								value={options.style}
								options={[
									{ value: '', label: __('Any style', 'block-finder') },
									...blockFilters.styles,
								]}
								onChange={style => updateOptions({ style })}
							/>
						)}
					</div>
				)}

			{Object.keys(options.attributes).length > 0 && (
				<p className="block-finder-attribute-match">
					<span>
						{sprintf(
							/* translators: %s: description of the matched variation, e.g. "YouTube" */
							__('Only uses matching: %s', 'block-finder'),
							options.attributesLabel ||
								Object.entries(options.attributes)
									.map(([key, value]) => `${key} = ${String(value)}`)
									.join(', ')
						)}
					</span>
					<Button
						variant="link"
						onClick={() => updateOptions({ attributes: {}, attributesLabel: '' })}
					>
						{__('Match every variation', 'block-finder')}
					</Button>
				</p>
			)}

			<ToggleControl
				__nextHasNoMarginBottom
				label={__('Include synced patterns, template parts and menus', 'block-finder')}
				help={__(
					'Also find the block where content shows it through a synced pattern, template part or navigation menu.',
					'block-finder'
				)}
				checked={options.followReferences}
				onChange={followReferences => updateOptions({ followReferences })}
			/>

			{error && (
				<Notice status="error" isDismissible={false}>
					{error}
				</Notice>
			)}

			{block ? (
				<Suspense fallback={<Spinner />}>
					<UsageView
						block={block}
						options={options}
						openLinksInNewTab={openLinksInNewTab}
						blockLabel={blockLabel}
						settings={settings}
						items={items}
						total={total}
						totalPages={totalPages}
						isLoading={isLoading}
						view={view}
						onChangeView={setView}
					/>
				</Suspense>
			) : (
				<p className="block-finder-intro">
					{__(
						'Choose a block to see everywhere it is used. Filter by source, status and post type, or export the results as CSV.',
						'block-finder'
					)}
				</p>
			)}
		</div>
	);
}
