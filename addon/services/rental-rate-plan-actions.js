import ResourceActionService from '@fleetbase/ember-core/services/resource-action';

export default class RentalRatePlanActionsService extends ResourceActionService {
    constructor() {
        super(...arguments);
        this.initialize('rental-rate-plan', {
            permissionPrefix: 'rentals',
            mountPrefix: 'console.rentals',
        });
    }

    transition = {
        create: () => this.transitionTo('rate-plans.index.new'),
        edit: (plan) => this.transitionTo('rate-plans.index.edit', plan),
        index: () => this.transitionTo('rate-plans.index'),
    };
}
