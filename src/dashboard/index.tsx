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
});
