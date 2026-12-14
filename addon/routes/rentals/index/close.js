import { inject as service } from '@ember/service';
import { editRoute } from '../../../utils/resource-routes';

const NAMESPACE = 'rentals/int/v1';

/**
 * Closing a returned rental. Loads the rental, the charge presets and whether Ledger is
 * installed, and sends a rental that is not back yet to its details.
 */
export default class RentalsIndexCloseRoute extends editRoute('rental', 'rentals close rental', 'console.rentals.rentals.index') {
    @service fetch;

    async model({ id }) {
        const rental = await this.store.findRecord('rental', id, { reload: true });
        const [settings, capabilities] = await Promise.all([
            this.fetch.get('settings', {}, { namespace: NAMESPACE }).then(
                (response) => response?.settings ?? {},
                () => ({})
            ),
            this.fetch.get('capabilities', {}, { namespace: NAMESPACE }).catch(() => ({})),
        ]);

        return { rental, settings, ledger: capabilities?.ledger ?? null };
    }

    afterModel({ rental }) {
        if (rental.status !== 'returned') {
            this.notifications.warning(this.intl.t('rentals.closing.wrong-status', { reference: rental.reference ?? '', status: this.intl.t(`rentals.rentals.statuses.${rental.status}`) }));
            return this.hostRouter.transitionTo('console.rentals.rentals.index.details', rental.id);
        }
    }

    setupController(controller, model) {
        super.setupController(...arguments);
        controller.start(model);
    }
}
