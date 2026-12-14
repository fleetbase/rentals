import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

export default class AnalyticsCustomReportsIndexDetailsRoute extends Route {
    @service store;
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    @action error(error) {
        this.notifications.serverError(error);
        return this.hostRouter.transitionTo('console.rentals.analytics.custom-reports.index');
    }

    beforeModel() {
        if (this.abilities.cannot('iam view report')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.rentals.analytics.custom-reports.index');
        }
    }

    model({ public_id }) {
        return this.store.queryRecord('report', { public_id, single: true });
    }
}
