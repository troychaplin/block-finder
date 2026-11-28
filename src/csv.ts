/**
 * Build a CSV string. Cells starting with characters spreadsheets treat as
 * formulas are prefixed with an apostrophe (CSV injection).
 *
 * @param rows Rows of cell values, header row first.
 * @return CSV text.
 */
export function toCsv(rows: Array<Array<string | number>>): string {
	return rows
		.map(row =>
			row
				.map(value => {
					let cell = String(value);
					if (/^[=+\-@\t\r]/.test(cell)) {
						cell = `'${cell}`;
					}
					return /[",\n\r]/.test(cell) ? `"${cell.replace(/"/g, '""')}"` : cell;
				})
				.join(',')
		)
		.join('\r\n');
}

/**
 * Trigger a download of text content as a file.
 *
 * @param filename File name.
 * @param content  File content.
 */
export function downloadCsv(filename: string, content: string): void {
	// The BOM lets Excel detect UTF-8.
	const blob = new Blob(['﻿', content], { type: 'text/csv;charset=utf-8' });
	const url = URL.createObjectURL(blob);
	const link = document.createElement('a');
	link.href = url;
	link.download = filename;
	document.body.appendChild(link);
	link.click();
	link.remove();
	URL.revokeObjectURL(url);
}
