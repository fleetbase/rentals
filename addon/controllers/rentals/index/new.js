import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import returnToList from '../../../utils/return-to-list';
import { addHours, nextPickup, parseTime } from '../../../utils/rental-times';

/**
 * A new quote. It opens with sensible times (the next whole hour, for a day), or with the
 * vehicle and times chosen on the calendar. Saving keeps it as a quote; "Create and
 * confirm" books the vehicle at once.
 */
export default class RentalsIndexNewController extends Controller {
    @service store;
    @service hostRouter;
    @service notifications;
    @service intl;
    @service fetch;
    @service rentalActions;

    queryParams = ['for_vehicle', 'pickup_at', 'return_at'];
    @tracked for_vehicle = null;
    @tracked pickup_at = null;
    @tracked return_at = null;

    @tracked overlay;
    @tracked rental = null;
    @tracked settings = {};

    /** Start a fresh quote from the query params. Called by the route. */
    start() {
        if (this.rental?.isNew) {
            this.rental.rollbackAttributes();
        }

        const pickup = parseTime(this.pickup_at) ?? nextPickup();
        const returnAt = parseTime(this.return_at);

        this.rental = this.store.createRecord('rental', {
            vehicle_uuid: this.for_vehicle || null,
            pickup_at: pickup,
            return_due_at: returnAt && returnAt > pickup ? returnAt : addHours(pickup, 24),
        });
        this.loadSettings.perform();
    }

    get actionButtons() {
        return [
            {
                id: 'create-and-confirm',
                text: this.intl.t('rentals.rentals.create-and-confirm'),
                icon: 'check-double',
                permission: 'rentals confirm rental',
                isLoading: this.saveAndConfirm.isRunning,
                disabled: this.save.isRunning || this.saveAndConfirm.isRunning,
                onClick: () => this.saveAndConfirm.perform(),
            },
        ];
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

        this.notifications.success(this.intl.t('rentals.rentals.quote-saved'));
        yield this.open(rental);
    }

    @task *saveAndConfirm() {
        const rental = this.rental;

        try {
            yield rental.save();
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        try {
            const confirmed = yield this.rentalActions.runStep.perform(rental, 'confirm');
            this.notifications.success(this.intl.t('rentals.rentals.confirmed', { number: confirmed?.number ?? '' }));
        } catch (error) {
            // The quote is kept: it can be confirmed once the problem is solved.
            this.notifications.serverError(error);
        }

        yield this.open(rental);
    }

    /** Close the form and show the rental just made. */
    async open(rental) {
        this.overlay?.close();
        this.resetQueryParams();
        await returnToList(this.hostRouter, 'console.rentals.rentals.index', { refresh: true });
        await this.rentalActions.transition.view(rental);
    }

    resetQueryParams() {
        this.for_vehicle = null;
        this.pickup_at = null;
        this.return_at = null;
    }

    @action cancel() {
        this.rental?.rollbackAttributes();
        this.rental = null;
        this.resetQueryParams();
        return returnToList(this.hostRouter, 'console.rentals.rentals.index');
    }
}
