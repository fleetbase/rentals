import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * The fields of a rental fleet vehicle. A new one picks a Fleet-Ops vehicle; once added,
 * which vehicle it is cannot change.
 */
export default class RentalVehicleFormComponent extends Component {
    @service store;

    @tracked selectedVehicle = null;
    @tracked ratePlans = [];

    constructor() {
        super(...arguments);
        this.loadRatePlans.perform();
        this.loadChosenVehicle.perform();
    }

    /** A new one that arrives with its vehicle chosen (from the vehicle's Rentals tab) shows it. */
    @task *loadChosenVehicle() {
        const uuid = this.args.resource?.vehicle_uuid;
        if (!uuid || !this.args.resource.isNew || this.selectedVehicle) {
            return;
        }
        try {
            this.selectedVehicle = yield this.store.findRecord('vehicle', uuid);
        } catch {
            this.selectedVehicle = null;
        }
    }

    get selectedRatePlan() {
        return this.ratePlans.find((plan) => plan.id === this.args.resource.rate_plan_uuid) ?? null;
    }

    @task *loadRatePlans() {
        const plans = yield this.store.query('rental-rate-plan', { limit: 200, sort: 'name' });
        this.ratePlans = plans.toArray?.() ?? [...plans];
    }

    @action selectVehicle(vehicle) {
        this.selectedVehicle = vehicle;
        this.args.resource.vehicle_uuid = vehicle?.id ?? null;
    }

    @action selectRatePlan(plan) {
        this.args.resource.rate_plan_uuid = plan?.id ?? null;
    }

    @action setActive(active) {
        this.args.resource.active = active;
    }
}
