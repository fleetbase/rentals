import ResourceActionService from '@fleetbase/ember-core/services/resource-action';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * Actions on rentals: the standard ones, and the lifecycle steps (confirm, cancel,
 * no-show), which the server runs as one transaction each and answers with the rental.
 */
export default class RentalActionsService extends ResourceActionService {
    constructor() {
        super(...arguments);
        this.initialize('rental', {
            permissionPrefix: 'rentals',
            mountPrefix: 'console.rentals',
            modelNamePath: 'reference',
        });
    }

    transition = {
        create: (queryParams = {}) => this.transitionTo('rentals.index.new', { queryParams }),
        view: (rental) => this.transitionTo('rentals.index.details', rental),
        edit: (rental) => this.transitionTo('rentals.index.edit', rental),
        checkOut: (rental) => this.transitionTo('rentals.index.check-out', rental.id),
        checkIn: (rental) => this.transitionTo('rentals.index.check-in', rental.id),
        close: (rental) => this.transitionTo('rentals.index.close', rental.id),
        index: () => this.transitionTo('rentals.index'),
    };

    /**
     * Run a lifecycle step on the server and update the rental in the store.
     *
     * @param {RentalModel} rental
     * @param {String} step confirm, cancel or no-show
     * @param {Object} [body] e.g. { reason }
     */
    @task *runStep(rental, step, body = {}) {
        return yield this.fetch.post(`rentals/${rental.id}/${step}`, body, {
            namespace: 'rentals/int/v1',
            normalizeToEmberData: true,
            normalizeModelType: 'rental',
        });
    }

    /** Ask, then confirm a quote: the vehicle is booked, the rates fixed and a number given. */
    @action confirm(rental, { onDone } = {}) {
        return this.modalsManager.confirm({
            title: this.intl.t('rentals.rentals.confirm-title'),
            body: this.intl.t('rentals.rentals.confirm-body', { vehicle: rental.vehicleName ?? '', customer: rental.customerName ?? '' }),
            acceptButtonText: this.intl.t('rentals.rentals.confirm'),
            acceptButtonIcon: 'check',
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    const confirmed = await this.runStep.perform(rental, 'confirm');
                    modal.done();
                    this.notifications.success(this.intl.t('rentals.rentals.confirmed', { number: confirmed?.number ?? rental.number ?? '' }));
                    await onDone?.(confirmed);
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /** Delete a quote. Confirmed rentals are cancelled instead, so their history stays. */
    @action deleteQuote(rental, options = {}) {
        return this.delete(rental, {
            title: this.intl.t('rentals.rentals.delete-title', { reference: rental.reference ?? '' }),
            body: this.intl.t('rentals.rentals.delete-body'),
            ...options,
        });
    }
}
