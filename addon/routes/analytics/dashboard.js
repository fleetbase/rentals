import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** The Rentals dashboard: the rental figures, for people who may see rental reports. */
export default class AnalyticsDashboardRoute extends Route {
    @service abilities;
    @service notifications;
    @service intl;
    @service hostRouter;

    beforeModel() {
        if (this.abilities.cannot('rentals view report')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.rentals.today');
        }
    }
}
