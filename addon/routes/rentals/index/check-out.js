import { inject as service } from '@ember/service';
import { editRoute } from '../../../utils/resource-routes';

const NAMESPACE = 'rentals/int/v1';

/**
 * Handing the vehicle over. Loads the rental, the settings (checklist, terms) and what is
 * already recorded about the vehicle, and sends a rental that cannot take this step back
 * to its details.
 */
export function handoverRoute(kind, permission, status) {
    return class extends editRoute('rental', permission, 'console.rentals.rentals.index') {
        @service fetch;

        async model({ id }) {
            const rental = await this.store.findRecord('rental', id, { reload: true });
            const [settings, record] = await Promise.all([
                this.fetch.get('settings', {}, { namespace: NAMESPACE }).then(
                    (response) => response?.settings ?? {},
                    () => ({})
                ),
                this.fetch.get(`rentals/${rental.id}/handovers`, {}, { namespace: NAMESPACE }).catch(() => ({})),
            ]);

            return { rental, settings, record };
        }

        afterModel({ rental }) {
            if (rental.status !== status) {
                this.notifications.warning(
                    this.intl.t(`rentals.handover.wrong-status.${kind}`, { reference: rental.reference ?? '', status: this.intl.t(`rentals.rentals.statuses.${rental.status}`) })
                );
                return this.hostRouter.transitionTo('console.rentals.rentals.index.details', rental.id);
            }
        }

        setupController(controller, model) {
            super.setupController(...arguments);
            controller.start(model);
        }
    };
}

export default class RentalsIndexCheckOutRoute extends handoverRoute('check-out', 'rentals check-out rental', 'reserved') {}
