import { Suspense, lazy, useEffect, useMemo, useState } from '@wordpress/element';
import type { FormEvent } from 'react';
import { Button, CheckboxControl, Notice, SelectControl, Spinner } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import type { View } from '@wordpress/dataviews/wp';
import { __, _n, sprintf } from '@wordpress/i18n';
import type { SearchCriteria, SearchOptions, Settings, UsageItem } from '../types';
import { DEFAULT_SEARCH_OPTIONS } from '../types';
import { fetchUsage } from '../api';
import BlockPicker from './block-picker';
import { DEFAULT_VIEW, criteriaToQuery, getDefaultCriteria, statusesApply } from '../query';

// DataViews is large; only download it once someone actually searches.
const UsageView = lazy(() => import(/* webpackChunkName: "usage-view" */ './usage-view'));

type SubmittedCriteria = SearchCriteria & { block: string };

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
 * Toggle a value in a list.
 *
 * @param list    Current values.
 * @param value   Value to add or remove.
 * @param checked Whether it should be in the list.
 * @return New list.
 */
function toggle(list: string[], value: string, checked: boolean): string[] {
	return checked
		? [...list.filter(item => item !== value), value]
		: list.filter(item => item !== value);
}

/**
 * Search form plus results. Self-contained so other hosts (an editor modal, a
 * future Gutenberg dashboard widget) can render it with the same settings.
 *
 * Results only change when the form is submitted, so adjusting the form never
 * throws away the results you are looking at.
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
	const [initial] = useState<SearchCriteria>(() => ({
		...getDefaultCriteria(settings, initialBlock),
		options: { ...DEFAULT_SEARCH_OPTIONS, ...initialOptions },
	}));
	const [form, setForm] = useState<SearchCriteria>(initial);
	// Opened with a block (editor): search straight away.
	const [submitted, setSubmitted] = useState<SubmittedCriteria | null>(
		initial.block ? (initial as SubmittedCriteria) : null
	);
	const [view, setView] = useState<View>(DEFAULT_VIEW);
	const [items, setItems] = useState<UsageItem[]>([]);
	const [total, setTotal] = useState(0);
	const [totalPages, setTotalPages] = useState(0);
	const [isLoading, setIsLoading] = useState(false);
	const [error, setError] = useState<string | null>(null);

	const blockFilters = form.block ? settings.blockFilters?.[form.block] : undefined;
	const hasVariationFilters =
		!!blockFilters && (blockFilters.variations.length > 0 || blockFilters.styles.length > 0);

	const searchesPosts = form.sources.includes('post');
	const showStatuses = statusesApply(form.sources);
	const canSubmit =
		!!form.block && form.sources.length > 0 && (!showStatuses || form.statuses.length > 0);

	const updateForm = (changes: Partial<SearchCriteria>) =>
		setForm(current => ({ ...current, ...changes }));
	const updateOptions = (changes: Partial<SearchOptions>) =>
		setForm(current => ({ ...current, options: { ...current.options, ...changes } }));

	const blockLabel = useMemo(() => {
		const option = settings.blocks.find(b => b.value === submitted?.block);
		// Strip the "(not in inserter)" suffix the picker adds.
		return option ? option.label.replace(/\s+\(.*\)$/, '') : (submitted?.block ?? '');
	}, [submitted, settings.blocks]);

	const query = useMemo(
		() => (submitted ? criteriaToQuery(submitted, view) : null),
		[submitted, view]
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

	function handleSubmit(event: FormEvent) {
		event.preventDefault();
		if (!canSubmit || !form.block) {
			return;
		}
		setSubmitted({ ...form, block: form.block });
		setView(current => ({ ...current, page: 1 }));
	}

	return (
		<div className="block-finder">
			<form className="block-finder-form" onSubmit={handleSubmit}>
				<BlockPicker
					options={settings.blocks}
					value={form.block}
					onChange={block =>
						// Variations, styles and attributes belong to the previous block.
						setForm(current => ({
							...current,
							block,
							options: {
								...current.options,
								variation: '',
								style: '',
								attributes: {},
								attributesLabel: '',
							},
						}))
					}
				/>

				{blockFilters && hasVariationFilters && (
					<div className="block-finder-match">
						{blockFilters.variations.length > 0 && (
							<SelectControl
								label={__('Block variation', 'block-finder')}
								help={__(
									'Only find uses of this variation of the block.',
									'block-finder'
								)}
								value={form.options.variation}
								options={[
									{ value: '', label: __('Any variation', 'block-finder') },
									...blockFilters.variations,
								]}
								onChange={variation => updateOptions({ variation })}
							/>
						)}
						{blockFilters.styles.length > 0 && (
							<SelectControl
								label={__('Block style', 'block-finder')}
								help={__(
									"Only find uses with this style, as chosen in the block's Styles panel in the editor.",
									'block-finder'
								)}
								value={form.options.style}
								options={[
									{ value: '', label: __('Any style', 'block-finder') },
									...blockFilters.styles,
								]}
								onChange={style => updateOptions({ style })}
							/>
						)}
					</div>
				)}

				<fieldset className="block-finder-fieldset">
					<legend>{__('Search in', 'block-finder')}</legend>
					<div className="block-finder-checkboxes">
						{settings.sources.map(source => (
							<CheckboxControl
								key={source.value}
								label={source.label}
								checked={form.sources.includes(source.value)}
								onChange={checked =>
									updateForm({
										sources: toggle(form.sources, source.value, checked),
									})
								}
							/>
						))}
					</div>
					<div className="block-finder-indirect">
						<CheckboxControl
							label={__('Include indirect uses', 'block-finder')}
							help={__(
								'If the block is inside a synced pattern or template part, list the posts and templates that use it.',
								'block-finder'
							)}
							checked={form.options.followReferences}
							onChange={followReferences => updateOptions({ followReferences })}
						/>
					</div>
				</fieldset>

				{searchesPosts && (
					<SelectControl
						label={__('Post type', 'block-finder')}
						value={form.postType}
						options={[
							{ value: 'all', label: __('All post types', 'block-finder') },
							...settings.postTypes,
						]}
						onChange={postType => updateForm({ postType })}
					/>
				)}

				{showStatuses && (
					<fieldset className="block-finder-fieldset">
						<legend>{__('Post status', 'block-finder')}</legend>
						<div className="block-finder-checkboxes">
							{settings.statuses.map(status => (
								<CheckboxControl
									key={status.value}
									label={status.label}
									checked={form.statuses.includes(status.value)}
									onChange={checked =>
										updateForm({
											statuses: toggle(form.statuses, status.value, checked),
										})
									}
								/>
							))}
						</div>
					</fieldset>
				)}

				{Object.keys(form.options.attributes).length > 0 && (
					<p className="block-finder-attribute-match">
						<span>
							{sprintf(
								/* translators: %s: description of the matched variation, e.g. "YouTube" */
								__('Only uses matching: %s', 'block-finder'),
								form.options.attributesLabel ||
									Object.entries(form.options.attributes)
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

				<div>
					<Button
						variant="primary"
						type="submit"
						accessibleWhenDisabled
						disabled={!canSubmit}
						isBusy={isLoading}
					>
						{__('Find Block', 'block-finder')}
					</Button>
				</div>
			</form>

			{error && (
				<Notice status="error" isDismissible={false}>
					{error}
				</Notice>
			)}

			{submitted && (
				<Suspense fallback={<Spinner />}>
					<UsageView
						criteria={submitted}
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
			)}
		</div>
	);
}
