import { inject as service } from '@ember/service';
import { editRoute } from '../../../utils/resource-routes';

/** A rental, looked at: its customer, vehicle, dates, charges, deposit and billing, with the steps it can take next. */
export default class RentalsIndexDetailsRoute extends editRoute('rental', 'rentals view rental', 'console.rentals.rentals.index') {
    @service fetch;

    model({ id }) {
        return this.store.findRecord('rental', id, { reload: true });
    }

    /** The charge presets, for adding charges from the details. Not needed to show the rental. */
    setupController(controller) {
        super.setupController(...arguments);
        controller.loadPresets.perform();
    }
}
