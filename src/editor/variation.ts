import type { SearchOptions } from '../types';

type Scalar = string | number | boolean;

interface BlockVariation {
	name: string;
	title: string;
	attributes?: Record<string, unknown>;
	isActive?: string[] | ((...args: unknown[]) => boolean);
}

interface Block {
	name: string;
	attributes: Record<string, unknown>;
}

/**
 * Read a value by dot path.
 *
 * @param data Object to read from.
 * @param path Key or dot path, e.g. `layout.type`.
 * @return The value, or undefined.
 */
function getPath(data: unknown, path: string): unknown {
	return path.split('.').reduce<unknown>((value, key) => {
		if (value && typeof value === 'object' && key in (value as Record<string, unknown>)) {
			return (value as Record<string, unknown>)[key];
		}
		return undefined;
	}, data);
}

/**
 * Search options that narrow results to the block's active variation, e.g. YouTube
 * embeds rather than every embed.
 *
 * Mirrors how the editor detects an active variation: the attribute names in an
 * array `isActive`, otherwise the attributes the variation sets. Only scalar values
 * are sent, which covers how variations are identified in practice.
 *
 * @param block     Selected block.
 * @param variation Its active variation, from `getActiveBlockVariation()`.
 * @return Options to start the search with; empty when nothing identifies the variation.
 */
export function getVariationOptions(
	block: Block,
	variation: BlockVariation | undefined
): Partial<SearchOptions> {
	if (!variation) {
		return {};
	}

	const keys = Array.isArray(variation.isActive)
		? variation.isActive
		: Object.keys(variation.attributes ?? {});

	const attributes: Record<string, Scalar> = {};
	for (const key of keys) {
		const value = getPath(block.attributes, key);
		if (['string', 'number', 'boolean'].includes(typeof value)) {
			attributes[key] = value as Scalar;
		}
	}

	if (!Object.keys(attributes).length) {
		return {};
	}

	return { attributes, attributesLabel: variation.title };
}
