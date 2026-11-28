import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import BlockFinder from '../components/block-finder';
import type { Settings } from '../types';
import './index.scss';

domReady(() => {
	const root = document.getElementById('block-finder-root');
	if (!root) {
		return;
	}

	const settings = JSON.parse(root.dataset.settings ?? '{}') as Settings;
	createRoot(root).render(<BlockFinder settings={settings} />);

	// Arriving from the "Find block usage" command: focus the block picker once it renders.
	if (window.location.hash === '#block_finder') {
		const observer = new MutationObserver(() => {
			const input = root.querySelector<HTMLInputElement>('input[role="combobox"]');
			if (input) {
				observer.disconnect();
				input.focus();
			}
		});
		observer.observe(root, { childList: true, subtree: true });
		// Stop waiting if the picker never renders.
		window.setTimeout(() => observer.disconnect(), 5000);
	}
});
