import { useState } from '@wordpress/element';
import { ComboboxControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import type { Option } from '../types';

/**
 * Mirrors Search_Service::TARGET_PATTERN: `namespace/name` or `namespace/*`.
 */
export const BLOCK_TARGET = /^[a-z0-9-]+\/(?:[a-z0-9-]+|\*)$/;

/**
 * Options for the block combobox, adding one for a typed block name or wildcard.
 *
 * ComboboxControl only matches typed text against labels, so a typed name gets its own
 * option whose label contains it: the registered block's title when the name is known,
 * otherwise a "Search for" option (blocks from deactivated plugins, `namespace/*`).
 *
 * @param options  Registered block options.
 * @param filter   Text typed into the combobox.
 * @param selected Currently selected value.
 * @return Options to render.
 */
export function getBlockOptions(
	options: Option[],
	filter: string,
	selected: string | null
): Option[] {
	const extra: Option[] = [];
	const exclude = new Set<string>();

	const addTarget = (target: string, isTyped: boolean) => {
		if (exclude.has(target)) {
			return;
		}
		const registered = options.find(option => option.value === target);
		if (registered) {
			extra.push({ value: target, label: `${registered.label} (${target})` });
		} else {
			extra.push({
				value: target,
				// Once picked, show the plain name rather than the "Search for" prompt.
				label:
					isTyped && target !== selected
						? /* translators: %s: typed block name or wildcard, e.g. my-plugin/* */
							sprintf(__('Search for “%s”', 'block-finder'), target)
						: target,
			});
		}
		exclude.add(target);
	};

	const typed = filter.trim().toLowerCase();
	if (BLOCK_TARGET.test(typed)) {
		addTarget(typed, true);
	}

	// Keep a typed selection in the list after the input text changes, so it stays displayed.
	if (selected && !options.some(option => option.value === selected)) {
		addTarget(selected, false);
	}

	return [...extra, ...options.filter(option => !exclude.has(option.value))];
}

interface BlockPickerProps {
	options: Option[];
	value: string | null;
	onChange: (value: string | null) => void;
}

export default function BlockPicker({ options, value, onChange }: BlockPickerProps) {
	const [filter, setFilter] = useState('');

	return (
		<ComboboxControl
			__next40pxDefaultSize
			label={__('Block', 'block-finder')}
			help={__(
				'Pick a block, or type a block name such as my-plugin/my-block, or my-plugin/* for every block in a namespace.',
				'block-finder'
			)}
			placeholder={__('Search blocks…', 'block-finder')}
			value={value}
			onChange={next => onChange(next ?? null)}
			onFilterValueChange={setFilter}
			options={getBlockOptions(options, filter, value)}
		/>
	);
}
