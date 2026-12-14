import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { FIGURES } from './rentals-figure';

/**
 * A figure's value, loaded when it is created. The widget around it creates it again when the
 * period changes. Every figure shares one request per period.
 *
 * @argument {String} figure a key of FIGURES
 * @argument {String} title
 */
export default class WidgetRentalsFigureBodyComponent extends Component {
    @service rentalsAnalytics;
    @service intl;
    @service hostRouter;

    @tracked data = null;
    @tracked error = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get figure() {
        return FIGURES[this.args.figure] ?? FIGURES.out;
    }

    get primaryRevenue() {
        return this.data?.revenue?.[0] ?? null;
    }

    get otherRevenue() {
        return (this.data?.revenue ?? []).slice(1);
    }

    get primaryDeposit() {
        return this.data?.deposits?.amounts?.[0] ?? null;
    }

    @task({ restartable: true }) *load() {
        try {
            this.data = yield this.rentalsAnalytics.metrics();
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? this.intl.t('rentals.analytics.failed');
        }
    }

    @action open() {
        const { route, report } = this.figure;
        return this.hostRouter.transitionTo(route, report ? { queryParams: { report } } : undefined);
    }
}
