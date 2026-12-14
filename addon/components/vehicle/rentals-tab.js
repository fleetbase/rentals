import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * The Rentals tab on a Fleet-Ops vehicle: whether the vehicle is offered for rent, the rental
 * it is on now, the next one, its recent rentals and its utilisation over the last 30 days.
 *
 * @argument {VehicleModel} resource the Fleet-Ops vehicle
 */
export default class VehicleRentalsTabComponent extends Component {
    @service fetch;
    @service intl;
    @service hostRouter;
    @service abilities;

    @tracked summary = null;
    @tracked error = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get vehicleId() {
        return this.args.resource?.id ?? this.args.vehicle?.id ?? null;
    }

    get canCreate() {
        return this.abilities.can('rentals create rental');
    }

    get canManageFleet() {
        return this.abilities.can('rentals update rental-vehicle');
    }

    @task *load() {
        if (!this.vehicleId) {
            return;
        }
        try {
            this.summary = yield this.fetch.get(`analytics/vehicles/${this.vehicleId}`, {}, { namespace: 'rentals/int/v1' });
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? this.intl.t('rentals.vehicle-tab.failed');
        }
    }

    @action openRental(rental, event) {
        event?.preventDefault();
        return this.hostRouter.transitionTo('console.rentals.rentals.index.details', rental.uuid);
    }

    @action newRental() {
        return this.hostRouter.transitionTo('console.rentals.rentals.index.new', { queryParams: { for_vehicle: this.vehicleId } });
    }

    @action allRentals() {
        return this.hostRouter.transitionTo('console.rentals.rentals.index', { queryParams: { vehicle: this.vehicleId } });
    }

    @action addToRentals() {
        return this.hostRouter.transitionTo('console.rentals.fleet.index.new', { queryParams: { vehicle_uuid: this.vehicleId } });
    }

    @action editRentable() {
        return this.hostRouter.transitionTo('console.rentals.fleet.index.edit', this.summary.rentable.uuid);
    }
}
