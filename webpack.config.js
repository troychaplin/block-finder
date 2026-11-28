const defaultConfig = require('@wordpress/scripts/config/webpack.config');
const path = require('path');

module.exports = {
	...defaultConfig,
	entry: {
		'block-finder': [path.resolve(__dirname, 'src/dashboard/index.tsx')],
		'block-finder-editor': [path.resolve(__dirname, 'src/editor/index.tsx')],
		'block-finder-commands': [path.resolve(__dirname, 'src/commands/index.ts')],
	},
	output: {
		path: path.resolve(__dirname, 'build'),
		filename: '[name].js',
		// Lazy chunks (DataViews) aren't enqueued by WordPress, so they get content
		// hashes for cache busting instead of a ?ver= query.
		chunkFilename: '[name].[contenthash:8].js',
		clean: true,
	},
};
