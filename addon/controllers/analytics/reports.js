import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task, timeout } from 'ember-concurrency';
import { periodBounds, dateInputValue, parseDateInput, PERIODS } from '../../utils/analytics-period';
import { toCsv, downloadCsv } from '../../utils/report-csv';
import { formatCell } from '../../components/analytics/report-table';

export const REPORTS = ['utilisation', 'revenue', 'hire-register', 'damage-and-charges', 'overdue-and-deposits'];
export const REVENUE_GROUPS = ['type', 'vehicle', 'class', 'customer'];

/** Reports that show the position now, so the period does not apply. */
const NOW_REPORTS = ['overdue-and-deposits'];

/** The fixed reports: pick one and a period, narrow it, read it, export what is shown. */
export default class AnalyticsReportsController extends Controller {
    @service fetch;
    @service intl;
    @service store;
    @service notifications;
    @service hostRouter;
    @service abilities;

    queryParams = ['report', 'from', 'to', 'class', 'vehicle', 'customer', 'group'];

    @tracked report = 'utilisation';
    @tracked from = null;
    @tracked to = null;
    @tracked class = null;
    @tracked vehicle = null;
    @tracked customer = null;
    @tracked group = 'type';

    @tracked result = null;
    @tracked error = null;
    @tracked classes = [];
    @tracked selectedVehicle = null;
    @tracked selectedCustomer = null;

    /** Fill in a missing period, load the class list and the chosen filters, and run the report. */
    start() {
        if (!REPORTS.includes(this.report)) {
            this.report = 'utilisation';
        }
        if (!parseDateInput(this.from) || !parseDateInput(this.to)) {
            const { from, to } = periodBounds('30d');
            this.from = dateInputValue(from);
            this.to = dateInputValue(new Date(to.getTime() - 1));
        }
        this.loadFilters.perform();
        this.run.perform();
    }

    get reports() {
        return REPORTS.map((id) => ({
            id,
            label: this.intl.t(`rentals.analytics.reports.${id}.title`),
            description: this.intl.t(`rentals.analytics.reports.${id}.description`),
            active: id === this.report,
        }));
    }

    get current() {
        return this.reports.find((report) => report.active);
    }

    get periods() {
        return PERIODS.map((id) => ({ id, label: this.intl.t(`rentals.analytics.periods.${id}`) }));
    }

    get groups() {
        return REVENUE_GROUPS.map((id) => ({ id, label: this.intl.t(`rentals.analytics.groups.${id}`) }));
    }

    get isRevenue() {
        return this.report === 'revenue';
    }

    get usesPeriod() {
        return !NOW_REPORTS.includes(this.report);
    }

    get today() {
        return dateInputValue(new Date());
    }

    get periodError() {
        const from = parseDateInput(this.from);
        const to = parseDateInput(this.to);
        if (!from || !to) {
            return this.intl.t('rentals.analytics.errors.dates');
        }
        if (to < from) {
            return this.intl.t('rentals.analytics.errors.order');
        }
        if ((to - from) / 86400000 >= 400) {
            return this.intl.t('rentals.analytics.errors.length');
        }
        return null;
    }

    /** Exporting is its own permission (Rental Manager has it). */
    get canExport() {
        return this.abilities.can('rentals export report');
    }

    get hasFilters() {
        return Boolean(this.class || this.vehicle || this.customer);
    }

    get isEmpty() {
        return this.result && this.result.tables.every((table) => table.rows.length === 0);
    }

    /** The query the server is asked; `to` is the day after the last day chosen. */
    get params() {
        const from = parseDateInput(this.from);
        const last = parseDateInput(this.to);
        const params = { from: from?.toISOString(), to: last ? new Date(last.getFullYear(), last.getMonth(), last.getDate() + 1).toISOString() : undefined };
        for (const key of ['class', 'vehicle', 'customer']) {
            if (this[key]) {
                params[key] = this[key];
            }
        }
        if (this.isRevenue) {
            params.group = this.group;
        }
        return params;
    }

    @task({ restartable: true }) *run() {
        if (this.usesPeriod && this.periodError) {
            this.result = null;
            return;
        }
        yield timeout(150);
        try {
            this.result = yield this.fetch.get(`analytics/reports/${this.report}`, this.params, { namespace: 'rentals/int/v1' });
            this.error = null;
        } catch (error) {
            this.result = null;
            this.error = error?.message ?? this.intl.t('rentals.analytics.failed');
        }
    }

    @task *loadFilters() {
        try {
            const rentables = yield this.store.query('rental-vehicle', { limit: 500 });
            this.classes = [...new Set(rentables.map((rentable) => rentable.class).filter(Boolean))].sort();
            if (this.vehicle) {
                this.selectedVehicle = rentables.find((rentable) => rentable.vehicle_uuid === this.vehicle) ?? null;
            }
            if (this.customer && !this.selectedCustomer) {
                this.selectedCustomer = yield this.store.findRecord('customer', this.customer).catch(() => null);
            }
        } catch {
            this.classes = [];
        }
    }

    @action chooseReport(report) {
        this.report = report.id;
        this.result = null;
        this.run.perform();
    }

    @action choosePeriod(event) {
        const id = event.target.value;
        if (!id) {
            return;
        }
        const { from, to } = periodBounds(id);
        this.from = dateInputValue(from);
        this.to = dateInputValue(new Date(to.getTime() - 1));
        event.target.value = '';
        this.run.perform();
    }

    @action setDate(key, event) {
        this[key] = event.target.value;
        this.run.perform();
    }

    @action setClass(event) {
        this.class = event.target.value || null;
        this.run.perform();
    }

    @action setVehicle(rentable) {
        this.selectedVehicle = rentable ?? null;
        this.vehicle = rentable?.vehicle_uuid ?? null;
        this.run.perform();
    }

    @action setCustomer(customer) {
        this.selectedCustomer = customer ?? null;
        this.customer = customer?.id ?? null;
        this.run.perform();
    }

    @action setGroup(group) {
        this.group = REVENUE_GROUPS.includes(group) ? group : 'type';
        this.run.perform();
    }

    @action clearFilters() {
        this.class = null;
        this.vehicle = null;
        this.customer = null;
        this.selectedVehicle = null;
        this.selectedCustomer = null;
        this.run.perform();
    }

    @action openRental(uuid) {
        return this.hostRouter.transitionTo('console.rentals.rentals.index.details', uuid);
    }

    /** One CSV per table, with the same columns and values as the screen. */
    @action exportTable(table) {
        const columns = table.columns.map((column) => ({ ...column, label: this.intl.t(`rentals.analytics.columns.${column.key}`) }));
        const csv = toCsv(columns, table.rows, (value, column, row) => formatCell(this.intl, value, column, row, { plain: true }));
        const period = this.usesPeriod ? `-${this.from}-to-${this.to}` : `-${this.today}`;
        downloadCsv(`${this.report}-${table.id}${period}.csv`, csv);
    }
}
