import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/** Change a quote, or the dates, vehicle, customer or deposit of a reservation. */
export default class RentalsIndexEditController extends Controller {
    @service hostRouter;
    @service notifications;
    @service intl;
    @service fetch;
    @service rentalActions;

    @tracked overlay;
    @tracked settings = {};

    /** Called by the route. */
    start() {
        this.loadSettings.perform();
    }

    @task *loadSettings() {
        try {
            const { settings } = yield this.fetch.get('settings', {}, { namespace: 'rentals/int/v1' });
            this.settings = settings ?? {};
        } catch {
            this.settings = {};
        }
    }

    @task *save(rental) {
        try {
            yield rental.save();
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        this.overlay?.close();
        this.notifications.success(this.intl.t('rentals.rentals.updated', { reference: rental.reference ?? '' }));
        yield this.rentalActions.transition.view(rental);
    }

    @action cancel() {
        const rental = this.model;
        const back = () => this.rentalActions.transition.view(rental);

        if (rental.hasDirtyAttributes) {
            return this.rentalActions.confirmContinueWithUnsavedChanges(rental, {
                confirm: async () => {
                    rental.rollbackAttributes();
                    await back();
                },
            });
        }

        return back();
    }
}
