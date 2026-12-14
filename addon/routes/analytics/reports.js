import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** The five fixed rental reports; the choice and the period live in the URL so a report can be shared. */
export default class AnalyticsReportsRoute extends Route {
    @service abilities;
    @service notifications;
    @service intl;
    @service hostRouter;

    queryParams = {
        report: { refreshModel: false },
        from: { refreshModel: false },
        to: { refreshModel: false },
        class: { refreshModel: false },
        vehicle: { refreshModel: false },
        customer: { refreshModel: false },
        group: { refreshModel: false },
    };

    beforeModel() {
        if (this.abilities.cannot('rentals view report')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.rentals.today');
        }
    }

    setupController(controller) {
        super.setupController(...arguments);
        controller.start();
    }
}
