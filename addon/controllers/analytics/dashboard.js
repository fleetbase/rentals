import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { PERIODS } from '../../utils/analytics-period';

/** The Rentals dashboard: its widgets, and the period they show. */
export default class AnalyticsDashboardController extends Controller {
    @service rentalsAnalytics;
    @service intl;

    get periods() {
        return PERIODS.map((id) => ({ id, label: this.intl.t(`rentals.analytics.periods.${id}`), active: id === this.rentalsAnalytics.period }));
    }

    @action setPeriod(period) {
        this.rentalsAnalytics.setPeriod(period.id);
    }

    @action refresh() {
        this.rentalsAnalytics.reload();
    }
}
