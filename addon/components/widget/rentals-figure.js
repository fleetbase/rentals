import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

/** Where a figure leads when it is opened, and its icon. */
export const FIGURES = {
    utilisation: { icon: 'gauge-high', route: 'console.rentals.analytics.reports', report: 'utilisation' },
    out: { icon: 'car-side', route: 'console.rentals.today' },
    returns: { icon: 'arrow-rotate-left', route: 'console.rentals.today' },
    revenue: { icon: 'sack-dollar', route: 'console.rentals.analytics.reports', report: 'revenue' },
    length: { icon: 'clock', route: 'console.rentals.analytics.reports', report: 'hire-register' },
    deposits: { icon: 'hand-holding-dollar', route: 'console.rentals.analytics.reports', report: 'overdue-and-deposits' },
};

/**
 * One rental figure on a dashboard: utilisation, vehicles out, returns due, revenue, average
 * rental length or deposits to refund, for the period chosen above the Rentals dashboard (the
 * last 30 days elsewhere).
 *
 * @argument {String} figure a key of FIGURES
 */
export default class WidgetRentalsFigureComponent extends Component {
    @service rentalsAnalytics;
    @service intl;

    get title() {
        return this.intl.t(`rentals.analytics.figures.${this.args.figure}.title`);
    }

    get periodLabel() {
        return this.intl.t(`rentals.analytics.periods.${this.rentalsAnalytics.period}`);
    }

    /** Changes with the period and with a refresh, so the figure loads again. */
    get loadKey() {
        return `${this.rentalsAnalytics.period}:${this.rentalsAnalytics.generation}`;
    }
}
