import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import returnToList from '../../../utils/return-to-list';

export default class FleetIndexEditController extends Controller {
    @service hostRouter;
    @service notifications;
    @service intl;
    @service rentalVehicleActions;

    @tracked overlay;

    @task *save(vehicle) {
        try {
            yield vehicle.save();
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        this.overlay?.close();
        this.notifications.success(this.intl.t('rentals.fleet.updated', { name: vehicle.name }));
        yield returnToList(this.hostRouter, 'console.rentals.fleet.index');
    }

    @action cancel() {
        if (this.model.hasDirtyAttributes) {
            return this.rentalVehicleActions.confirmContinueWithUnsavedChanges(this.model, {
                confirm: async () => {
                    this.model.rollbackAttributes();
                    await returnToList(this.hostRouter, 'console.rentals.fleet.index');
                },
            });
        }
        return returnToList(this.hostRouter, 'console.rentals.fleet.index');
    }
}
