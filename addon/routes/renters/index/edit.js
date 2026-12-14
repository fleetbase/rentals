import { editRoute } from '../../../utils/resource-routes';

export default class RentersIndexEditRoute extends editRoute('rental-renter-profile', 'rentals update rental-renter-profile', 'console.rentals.renters.index') {
    model({ id }) {
        return this.store.findRecord('rental-renter-profile', id, { reload: true });
    }

    setupController(controller) {
        super.setupController(...arguments);
        controller.loadSettings.perform();
    }
}
