import { useMemo, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import type { Action, Field, View } from '@wordpress/dataviews/wp';
import { __, _n, sprintf } from '@wordpress/i18n';
import { download, external, pencil } from '@wordpress/icons';
import type { Instance, Option, ReferenceType, SearchOptions, Settings, UsageItem } from '../types';
import { viewToQuery } from '../query';

const DEFAULT_LAYOUTS = { table: {}, list: {} };

const REFERENCE_LABELS: Record<ReferenceType, string> = {
	pattern: __('pattern', 'block-finder'),
	wp_block: __('synced pattern', 'block-finder'),
	wp_template_part: __('template part', 'block-finder'),
	wp_navigation: __('navigation menu', 'block-finder'),
};
import { fetchAllUsage } from '../api';
import { downloadCsv, toCsv } from '../csv';

/**
 * Distinct ancestor paths for an item, e.g. "Group › Columns › Column".
 *
 * @param instances Block instances.
 * @return Paths, with "Top level" for instances that have no ancestors.
 */
export function getLocations(instances: Instance[]): string[] {
	const paths = instances.map(instance => {
		const path = instance.parent_chain.length
			? instance.parent_chain.map(block => block.title).join(' › ')
			: __('Top level', 'block-finder');

		if (!instance.via) {
			return path;
		}

		return sprintf(
			/* translators: 1: ancestor path, e.g. "Group › Columns", 2: reference kind, e.g. "Synced pattern", 3: its title */
			__('%1$s (in %2$s “%3$s”)', 'block-finder'),
			path,
			REFERENCE_LABELS[instance.via.type],
			instance.via.title || __('(no title)', 'block-finder')
		);
	});
	return Array.from(new Set(paths));
}

function labelFor(options: Option[], value: string): string {
	return options.find(option => option.value === value)?.label ?? value;
}

function Locations({ item }: { item: UsageItem }) {
	const locations = getLocations(item.instances);
	const shown = locations.slice(0, 3);
	const more = locations.length - shown.length;

	return (
		<ul className="block-finder-locations">
			{shown.map(location => (
				<li key={location}>{location}</li>
			))}
			{more > 0 && (
				<li className="block-finder-locations__more">
					{sprintf(
						/* translators: %d: number of further locations not shown */
						_n('+%d more', '+%d more', more, 'block-finder'),
						more
					)}
				</li>
			)}
		</ul>
	);
}

interface UsageViewProps {
	block: string;
	options: SearchOptions;
	openLinksInNewTab?: boolean;
	blockLabel: string;
	settings: Settings;
	items: UsageItem[];
	total: number;
	totalPages: number;
	isLoading: boolean;
	view: View;
	onChangeView: (view: View) => void;
}

export default function UsageView({
	block,
	options,
	openLinksInNewTab = false,
	blockLabel,
	settings,
	items,
	total,
	totalPages,
	isLoading,
	view,
	onChangeView,
}: UsageViewProps) {
	const [isExporting, setIsExporting] = useState(false);

	const sourceLabels = settings.sources;

	const fields = useMemo<Field<UsageItem>[]>(
		() => [
			{
				id: 'title',
				type: 'text',
				label: __('Title', 'block-finder'),
				enableHiding: false,
				enableGlobalSearch: true,
				// Title matching goes through the search box (the `search` query arg).
				filterBy: false,
				render: ({ item }) => (
					<a
						href={item.edit_link}
						className="block-finder-title"
						{...(openLinksInNewTab
							? { target: '_blank', rel: 'noopener noreferrer' }
							: {})}
					>
						{item.title || __('(no title)', 'block-finder')}
					</a>
				),
			},
			{
				id: 'source',
				type: 'text',
				label: __('Source', 'block-finder'),
				elements: sourceLabels,
				filterBy: { operators: ['isAny'] },
				enableSorting: false,
				getValue: ({ item }) => item.source,
				render: ({ item }) => labelFor(sourceLabels, item.source),
			},
			{
				id: 'post_type',
				type: 'text',
				label: __('Post type', 'block-finder'),
				description: __('Only applies to posts.', 'block-finder'),
				elements: settings.postTypes,
				filterBy: { operators: ['is'] },
				enableSorting: false,
				render: ({ item }) => labelFor(settings.postTypes, item.post_type),
			},
			{
				id: 'status',
				type: 'text',
				label: __('Status', 'block-finder'),
				elements: settings.statuses,
				filterBy: { operators: ['isAny'] },
				enableSorting: false,
				render: ({ item }) => labelFor(settings.statuses, item.status),
			},
			{
				id: 'count',
				type: 'integer',
				label: __('Uses', 'block-finder'),
				enableHiding: false,
				filterBy: false,
				render: ({ item }) =>
					sprintf(
						/* translators: %d: number of times the block is used */
						_n('%d use', '%d uses', item.count, 'block-finder'),
						item.count
					),
			},
			{
				id: 'nested',
				type: 'text',
				label: __('Nested', 'block-finder'),
				description: __('How many uses are inside another block.', 'block-finder'),
				elements: [
					{ value: 'yes', label: __('Nested inside another block', 'block-finder') },
				],
				filterBy: { operators: ['is'] },
				enableSorting: false,
				getValue: ({ item }) => (item.nested_count > 0 ? 'yes' : 'no'),
				render: ({ item }) =>
					item.nested_count > 0
						? sprintf(
								/* translators: %d: number of uses nested inside another block */
								_n('%d nested', '%d nested', item.nested_count, 'block-finder'),
								item.nested_count
							)
						: '',
			},
			{
				id: 'location',
				type: 'text',
				label: __('Location', 'block-finder'),
				enableSorting: false,
				filterBy: false,
				render: ({ item }) => <Locations item={item} />,
			},
		],
		[sourceLabels, settings.postTypes, settings.statuses, openLinksInNewTab]
	);

	const actions = useMemo<Action<UsageItem>[]>(
		() => [
			{
				id: 'edit',
				label: __('Edit', 'block-finder'),
				icon: pencil,
				isPrimary: true,
				callback: ([item]) => {
					if (openLinksInNewTab) {
						window.open(item.edit_link, '_blank', 'noopener');
					} else {
						window.location.href = item.edit_link;
					}
				},
			},
			{
				id: 'view',
				label: __('View', 'block-finder'),
				icon: external,
				isEligible: item => !!item.view_link,
				callback: ([item]) => {
					window.open(item.view_link, '_blank', 'noopener');
				},
			},
		],
		[openLinksInNewTab]
	);

	async function exportCsv() {
		setIsExporting(true);
		try {
			const all = await fetchAllUsage(viewToQuery(block, view, settings, options));
			const rows: Array<Array<string | number>> = [
				[
					__('Title', 'block-finder'),
					__('Source', 'block-finder'),
					__('Post type', 'block-finder'),
					__('Status', 'block-finder'),
					__('Uses', 'block-finder'),
					__('Nested', 'block-finder'),
					__('Location', 'block-finder'),
					__('Edit link', 'block-finder'),
					__('View link', 'block-finder'),
				],
				...all.map(item => [
					item.title,
					labelFor(sourceLabels, item.source),
					item.post_type,
					item.status,
					item.count,
					item.nested_count,
					getLocations(item.instances).join('; '),
					item.edit_link,
					item.view_link,
				]),
			];
			downloadCsv(`block-finder-${block.replace(/[^a-z0-9-]+/g, '-')}.csv`, toCsv(rows));
		} finally {
			setIsExporting(false);
		}
	}

	return (
		<DataViews<UsageItem>
			data={items}
			fields={fields}
			view={view}
			onChangeView={onChangeView}
			actions={actions}
			getItemId={item => `${item.source}:${item.id}`}
			isLoading={isLoading}
			paginationInfo={{ totalItems: total, totalPages }}
			defaultLayouts={DEFAULT_LAYOUTS}
			config={{ perPageSizes: [10, 20, 50, 100] }}
			searchLabel={__('Filter by title', 'block-finder')}
			header={
				<Button
					size="compact"
					icon={download}
					label={__('Export all results as CSV', 'block-finder')}
					showTooltip
					onClick={exportCsv}
					isBusy={isExporting}
					disabled={isExporting || total === 0}
				/>
			}
			empty={
				<p className="block-finder-empty">
					{sprintf(
						/* translators: %s: block title or name */
						__('No uses of %s match these filters.', 'block-finder'),
						blockLabel
					)}
				</p>
			}
		/>
	);
}
