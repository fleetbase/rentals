import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** Saved custom reports built on the rental tables. */
export default class AnalyticsCustomReportsIndexRoute extends Route {
    @service store;
    @service abilities;
    @service notifications;
    @service intl;
    @service hostRouter;

    queryParams = Object.fromEntries(['page', 'limit', 'sort', 'query', 'public_id', 'title', 'created_at'].map((param) => [param, { refreshModel: true }]));

    beforeModel() {
        if (this.abilities.cannot('iam list report')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.rentals.analytics.dashboard');
        }
    }

    model(params) {
        return this.store.query('report', { type: 'rentals', ...params });
    }
}
