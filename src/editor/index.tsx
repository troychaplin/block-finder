import { useState } from '@wordpress/element';
import { Modal } from '@wordpress/components';
import { registerPlugin } from '@wordpress/plugins';
import { PluginBlockSettingsMenuItem } from '@wordpress/editor';
import { useCommand, useCommandLoader } from '@wordpress/commands';
import { useSelect, select } from '@wordpress/data';
import { store as blocksStore } from '@wordpress/blocks';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { __, sprintf } from '@wordpress/i18n';
import { search } from '@wordpress/icons';
import BlockFinder from '../components/block-finder';
import type { SearchOptions, Settings } from '../types';
import { getVariationOptions } from './variation';
import './index.scss';

declare global {
	interface Window {
		blockFinderSettings?: Settings;
	}
}

interface OpenState {
	block: string | null;
	options: Partial<SearchOptions>;
}

/**
 * The block to search for, plus its active variation, for the current selection.
 *
 * @return What to open the finder with, or null when no block is selected.
 */
function getSelectionTarget(): OpenState | null {
	const block = select(blockEditorStore).getSelectedBlock() as {
		name: string;
		attributes: Record<string, unknown>;
	} | null;

	if (!block) {
		return null;
	}

	const variation = (
		select(blocksStore) as unknown as {
			getActiveBlockVariation: (name: string, attributes: object) => any;
		}
	).getActiveBlockVariation(block.name, block.attributes);

	return { block: block.name, options: getVariationOptions(block, variation) };
}

/**
 * Commands for the selected block, shown in the command palette's block context.
 *
 * @param open Opens the finder.
 * @return Command loader hook.
 */
function makeSelectionCommands(open: (state: OpenState) => void) {
	return function useSelectionCommands() {
		const title = useSelect(sel => {
			const block = sel(blockEditorStore).getSelectedBlock() as {
				name: string;
				attributes: Record<string, unknown>;
			} | null;
			if (!block) {
				return null;
			}
			// Name the active variation, like the editor's breadcrumb ("YouTube Embed").
			const blocks = sel(blocksStore) as any;
			const variation = blocks.getActiveBlockVariation(block.name, block.attributes);
			return variation?.title ?? blocks.getBlockType(block.name)?.title ?? block.name;
		}, []);

		if (!title) {
			return { isLoading: false, commands: [] };
		}

		return {
			isLoading: false,
			commands: [
				{
					name: 'block-finder/find-selected-block',
					/* translators: %s: block title */
					label: sprintf(__('Find other uses of %s', 'block-finder'), title),
					icon: search,
					category: 'command' as const,
					callback: ({ close }: { close: () => void }) => {
						close();
						const target = getSelectionTarget();
						if (target) {
							open(target);
						}
					},
				},
			],
		};
	};
}

function EditorIntegration() {
	const [state, setState] = useState<OpenState | null>(null);
	const settings = window.blockFinderSettings;

	useCommand({
		name: 'block-finder/find-block-usage',
		label: __('Find block usage', 'block-finder'),
		icon: search,
		callback: ({ close }: { close: () => void }) => {
			close();
			setState({ block: null, options: {} });
		},
	});

	const [selectionCommands] = useState(() => makeSelectionCommands(setState));
	useCommandLoader({
		name: 'block-finder/selection',
		hook: selectionCommands,
		context: 'block-selection-edit',
	});

	if (!settings) {
		return null;
	}

	return (
		<>
			<PluginBlockSettingsMenuItem
				icon={search}
				label={__('Find other uses of this block', 'block-finder')}
				onClick={() => {
					const target = getSelectionTarget();
					if (target) {
						setState(target);
					}
				}}
			/>
			{state && (
				<Modal
					title={__('Block Finder', 'block-finder')}
					size="large"
					className="block-finder-modal"
					onRequestClose={() => setState(null)}
				>
					<BlockFinder
						settings={settings}
						initialBlock={state.block}
						initialOptions={state.options}
						openLinksInNewTab
					/>
				</Modal>
			)}
		</>
	);
}

registerPlugin('block-finder', { render: EditorIntegration });
