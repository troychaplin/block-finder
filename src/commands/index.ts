import { createElement, createRoot } from '@wordpress/element';
import { useCommand } from '@wordpress/commands';
import { __ } from '@wordpress/i18n';
import { search } from '@wordpress/icons';
import domReady from '@wordpress/dom-ready';

declare global {
	interface Window {
		blockFinderDashboardUrl?: string;
	}
}

/**
 * Registers "Find block usage" outside the block editors: it opens the dashboard
 * widget (or focuses it when already on the dashboard).
 */
function FindBlockUsageCommand() {
	useCommand({
		name: 'block-finder/find-block-usage',
		label: __('Find block usage', 'block-finder'),
		icon: search,
		callback: ({ close }: { close: () => void }) => {
			close();
			const widget = document.getElementById('block_finder');
			if (widget) {
				widget.scrollIntoView({ behavior: 'smooth', block: 'start' });
				widget.querySelector<HTMLInputElement>('input[role="combobox"]')?.focus();
				return;
			}
			if (window.blockFinderDashboardUrl) {
				window.location.href = window.blockFinderDashboardUrl;
			}
		},
	});

	return null;
}

domReady(() => {
	const root = document.createElement('div');
	root.hidden = true;
	document.body.appendChild(root);
	createRoot(root).render(createElement(FindBlockUsageCommand));
});
