import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { plainValue } from '../../utils/report-csv';

const NUMERIC = ['number', 'days', 'percent', 'money', 'hours'];

/** Where a cell's label comes from, for the typed columns that hold a code. */
const LABELS = {
    status: 'rentals.rentals.statuses',
    'charge-type': 'rentals.charges.types',
    severity: 'rentals.handover.severity',
};

/**
 * A report cell as text: on screen, and (with `plain`) in the CSV, so the export says what
 * the screen says. Money uses the row's currency.
 */
export function formatCell(intl, value, column, row = {}, { plain = false } = {}) {
    if (value === null || value === undefined || value === '') {
        return plain ? '' : '—';
    }
    switch (column.type) {
        case 'money':
            return plain ? plainValue(value, column, row) : formatMoney(value, row.currency);
        case 'percent':
            return `${Number(value).toLocaleString(undefined, { maximumFractionDigits: 1 })}%`;
        case 'days':
            return intl.t('rentals.analytics.cells.days', { days: Number(value) });
        case 'hours':
            return intl.t('rentals.analytics.cells.hours', { hours: Number(value) });
        case 'number':
            return plain ? String(value) : Number(value).toLocaleString();
        case 'datetime':
            return plain ? value : intl.formatDate(value, { dateStyle: 'medium', timeStyle: 'short' });
        case 'boolean':
            return intl.t(value ? 'rentals.analytics.cells.yes' : 'rentals.analytics.cells.no');
        default: {
            const prefix = LABELS[column.type];
            const key = prefix ? `${prefix}.${value}` : null;
            return key && intl.exists(key) ? intl.t(key) : String(value);
        }
    }
}

function formatMoney(minor, currency) {
    const amount = Number(minor) / 100;
    if (!currency) {
        return amount.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    try {
        return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(amount);
    } catch {
        return `${amount.toFixed(2)} ${currency}`;
    }
}

/**
 * One table of a report, as the server sent it: columns typed, rows of plain values,
 * totals when they add up. A rental number opens the rental.
 *
 * @argument {Object} table { id, columns, rows, totals }
 * @argument {Function} onOpenRental (uuid)
 * @argument {Function} onExport (table)
 */
export default class AnalyticsReportTableComponent extends Component {
    @service intl;

    get title() {
        return this.intl.t(`rentals.analytics.tables.${this.args.table.id}`);
    }

    get columns() {
        return this.args.table.columns.map((column) => ({
            ...column,
            label: this.intl.t(`rentals.analytics.columns.${column.key}`),
            numeric: NUMERIC.includes(column.type),
        }));
    }

    get rows() {
        return this.args.table.rows.map((row) => ({
            uuid: row.rental_uuid ?? null,
            late: row.refund_late === true,
            cells: this.columns.map((column) => ({
                key: column.key,
                text: formatCell(this.intl, row[column.key], column, row),
                numeric: column.numeric,
                link: column.key === 'number' && row.rental_uuid ? row.rental_uuid : null,
                warn: (column.key === 'refund_late' && row.refund_late) || column.key === 'hours_late',
            })),
        }));
    }

    /** The totals row, when the server sent one: blank where a column does not add up. */
    get totals() {
        const totals = this.args.table.totals;
        if (!totals) {
            return null;
        }
        return this.columns.map((column, index) => {
            if (index === 0) {
                return { key: column.key, text: this.intl.t('rentals.analytics.total'), numeric: false };
            }
            const value = totals[column.key];
            return { key: column.key, text: value === undefined ? '' : formatCell(this.intl, value, column, totals), numeric: column.numeric };
        });
    }

    @action open(uuid, event) {
        event?.preventDefault();
        this.args.onOpenRental?.(uuid);
    }
}
