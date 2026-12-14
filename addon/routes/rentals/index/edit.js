import { editRoute } from '../../../utils/resource-routes';

export default class RentalsIndexEditRoute extends editRoute('rental', 'rentals update rental', 'console.rentals.rentals.index') {
    setupController(controller) {
        super.setupController(...arguments);
        controller.start();
    }
}
