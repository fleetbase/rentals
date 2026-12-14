import { newRoute } from '../../../utils/resource-routes';

/**
 * A new quote. `for_vehicle`, `pickup_at` and `return_at` prefill it, e.g. from the calendar.
 * Not `vehicle`: the list above already filters by that key, and Ember allows one per URL.
 */
export default class RentalsIndexNewRoute extends newRoute('rentals create rental', 'console.rentals.rentals.index') {
    queryParams = {
        for_vehicle: { refreshModel: false },
        pickup_at: { refreshModel: false },
        return_at: { refreshModel: false },
    };

    setupController(controller) {
        super.setupController(...arguments);
        controller.start();
    }
}
