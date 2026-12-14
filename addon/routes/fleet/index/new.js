import { newRoute } from '../../../utils/resource-routes';

export default class FleetIndexNewRoute extends newRoute('rentals create rental-vehicle', 'console.rentals.fleet.index') {
    queryParams = { vehicle_uuid: { refreshModel: false } };

    setupController(controller) {
        super.setupController(...arguments);
        controller.prefill();
    }
}
