import ResourceActionService from '@fleetbase/ember-core/services/resource-action';

export default class RentalRenterProfileActionsService extends ResourceActionService {
    constructor() {
        super(...arguments);
        this.initialize('rental-renter-profile', {
            permissionPrefix: 'rentals',
            mountPrefix: 'console.rentals',
            modelNamePath: 'name',
        });
    }

    transition = {
        create: () => this.transitionTo('renters.index.new'),
        edit: (profile) => this.transitionTo('renters.index.edit', profile),
        index: () => this.transitionTo('renters.index'),
    };
}
