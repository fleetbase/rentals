import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import returnToList from '../../../utils/return-to-list';

export default class FleetIndexNewController extends Controller {
    @service store;
    @service hostRouter;
    @service notifications;
    @service intl;

    queryParams = ['vehicle_uuid'];

    @tracked overlay;
    @tracked vehicle_uuid = null;
    @tracked vehicle = this.newVehicle();

    /** Offered from a Fleet-Ops vehicle's Rentals tab: start with that vehicle chosen. */
    prefill() {
        if (this.vehicle_uuid && this.vehicle.isNew && !this.vehicle.vehicle_uuid) {
            this.vehicle.vehicle_uuid = this.vehicle_uuid;
        }
    }

    newVehicle() {
        return this.store.createRecord('rental-vehicle', { active: true });
    }

    @task *save(vehicle) {
        try {
            yield vehicle.save();
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        this.overlay?.close();
        this.notifications.success(this.intl.t('rentals.fleet.added', { name: vehicle.name }));
        this.vehicle_uuid = null;
        yield returnToList(this.hostRouter, 'console.rentals.fleet.index', { refresh: true });
        this.vehicle = this.newVehicle();
    }

    @action cancel() {
        this.vehicle.rollbackAttributes();
        this.vehicle = this.newVehicle();
        this.vehicle_uuid = null;
        return returnToList(this.hostRouter, 'console.rentals.fleet.index');
    }
}
