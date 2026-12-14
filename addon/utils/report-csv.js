/**
 * A report table as CSV, with the same columns and values as on screen: money in major units
 * with its currency, dates as ISO times, yes/no for flags. The first row is the column names.
 *
 * @param {Array<{key: String, type: String, label: String}>} columns
 * @param {Array<Object>} rows
 * @param {Function} [format] (value, column, row) → the cell text; defaults to plain values
 */
export function toCsv(columns, rows, format = plainValue) {
    const lines = [columns.map((column) => escape(column.label ?? column.key))];
    for (const row of rows) {
        lines.push(columns.map((column) => escape(format(row[column.key], column, row))));
    }
    return lines.map((line) => line.join(',')).join('\r\n');
}

export function plainValue(value, column, row) {
    if (value === null || value === undefined) {
        return '';
    }
    switch (column.type) {
        case 'money':
            return `${(Number(value) / 100).toFixed(2)}${row?.currency ? ' ' + row.currency : ''}`;
        case 'boolean':
            return value ? 'Yes' : 'No';
        default:
            return String(value);
    }
}

/** Quote a cell when it holds a comma, quote or line break; neutralise spreadsheet formulas. */
export function escape(value) {
    let text = String(value ?? '');
    if (/^[=+\-@\t\r]/.test(text) && !/^-?\d+(\.\d+)?( [A-Z]{3})?$/.test(text)) {
        text = `'${text}`;
    }
    return /[",\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

/** Offer the CSV as a download. */
export function downloadCsv(filename, csv) {
    const blob = new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}
