import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { periodBounds, endOfToday } from '../utils/analytics-period';

/**
 * The period the analytics dashboard shows, and its figures. The dashboard's widgets each ask
 * for the figures; one request per period answers them all. On the Fleet-Ops and console
 * dashboards, where there is no period picker, the widgets show the last 30 days.
 */
export default class RentalsAnalyticsService extends Service {
    @service fetch;

    @tracked period = '30d';

    /** Bumped to make every widget load again. */
    @tracked generation = 0;

    #requests = new Map();

    get bounds() {
        return periodBounds(this.period);
    }

    setPeriod(period) {
        this.period = period;
    }

    reload() {
        this.#requests.clear();
        this.generation++;
    }

    /** The figures for the current period, shared by every widget that asks. */
    metrics() {
        const { from, to } = this.bounds;
        const key = `${this.period}:${from.toISOString()}:${this.generation}`;
        if (!this.#requests.has(key)) {
            const request = this.fetch.get('analytics/metrics', { from: from.toISOString(), to: to.toISOString(), day_end: endOfToday().toISOString() }, { namespace: 'rentals/int/v1' });
            request.catch(() => this.#requests.delete(key));
            this.#requests.set(key, request);
        }
        return this.#requests.get(key);
    }
}
