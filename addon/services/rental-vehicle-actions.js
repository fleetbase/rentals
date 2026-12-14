import ResourceActionService from '@fleetbase/ember-core/services/resource-action';

export default class RentalVehicleActionsService extends ResourceActionService {
    constructor() {
        super(...arguments);
        this.initialize('rental-vehicle', {
            permissionPrefix: 'rentals',
            mountPrefix: 'console.rentals',
            modelNamePath: 'name',
        });
    }

    transition = {
        create: () => this.transitionTo('fleet.index.new'),
        edit: (vehicle) => this.transitionTo('fleet.index.edit', vehicle),
        index: () => this.transitionTo('fleet.index'),
    };
}
