import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { scheduleOnce } from '@ember/runloop';
import { task } from 'ember-concurrency';
import returnToList from '../../../utils/return-to-list';
import { describeLength, rentalLength } from '../../../utils/rental-times';

/**
 * A rental, looked at. The header offers the next steps the rental can take and the user
 * may run: confirm a quote, change it, hand the vehicle over and take it back, move the return,
 * close it, cancel it, record a no-show, or delete a quote. Cancelling and no-show ask for a
 * reason in the panel, and moving the return for the new time, before they run.
 */
export default class RentalsIndexDetailsController extends Controller {
    @service hostRouter;
    @service contextBar;
    @service notifications;
    @service intl;
    @service abilities;
    @service rentalActions;

    @tracked overlay;

    @service fetch;

    /** 'cancel' or 'no-show' while the panel asks for a reason. */
    @tracked ending = null;
    @tracked reason = '';

    /** The new return time while the panel asks for it, or null. */
    @tracked extending = null;

    /** The settings' charge presets. */
    @tracked presets = [];

    get rental() {
        return this.model;
    }

    get title() {
        return this.rental?.number ?? this.intl.t('rentals.rentals.quote');
    }

    /** The last crumb, and so the window, names the rental rather than "Details". */
    @action nameCrumb() {
        scheduleOnce('afterRender', this, this.applyCrumb);
    }

    applyCrumb() {
        const crumbs = this.contextBar?.defaultCrumbs ?? [];
        const last = crumbs[crumbs.length - 1];
        if (last && this.title) {
            this.contextBar.setCrumbs([...crumbs.slice(0, -1), { ...last, label: this.title }]);
        }
    }

    get lengthText() {
        return describeLength(this.intl, rentalLength(this.rental?.pickup_at, this.rental?.return_due_at));
    }

    get actionButtons() {
        const rental = this.rental;
        if (!rental) {
            return [];
        }

        const buttons = [];
        if (rental.isReserved) {
            buttons.push({
                id: 'check-out',
                type: 'primary',
                icon: 'key',
                text: this.intl.t('rentals.handover.check-out'),
                permission: 'rentals check-out rental',
                onClick: () => this.rentalActions.transition.checkOut(rental),
            });
        }

        if (rental.isReturned) {
            buttons.push({
                id: 'close-rental',
                type: 'primary',
                icon: 'lock',
                text: this.intl.t('rentals.closing.action'),
                permission: 'rentals close rental',
                onClick: () => this.rentalActions.transition.close(rental),
            });
        }

        if (rental.isActive) {
            buttons.push({
                id: 'extend',
                icon: 'calendar-plus',
                text: this.intl.t('rentals.extend.action'),
                permission: 'rentals extend rental',
                onClick: () => this.startExtending(),
            });
            buttons.push({
                id: 'check-in',
                type: 'primary',
                icon: 'flag-checkered',
                text: this.intl.t('rentals.handover.check-in'),
                permission: 'rentals check-in rental',
                onClick: () => this.rentalActions.transition.checkIn(rental),
            });
        }

        if (rental.isQuote) {
            buttons.push({
                id: 'confirm',
                type: 'primary',
                icon: 'check',
                text: this.intl.t('rentals.rentals.confirm'),
                permission: 'rentals confirm rental',
                onClick: () => this.rentalActions.confirm(rental),
            });
        }

        if (rental.isOpen) {
            buttons.push({
                id: 'edit',
                icon: 'pencil',
                text: this.intl.t('rentals.rentals.edit'),
                permission: 'rentals update rental',
                onClick: () => this.rentalActions.transition.edit(rental),
            });
        }

        const items = [];
        if (rental.isOpen && this.abilities.can('rentals cancel rental')) {
            items.push({ id: 'cancel', icon: 'ban', text: this.intl.t('rentals.rentals.cancel'), fn: () => this.startEnding('cancel') });
        }
        if (rental.isReserved && this.abilities.can('rentals no-show rental')) {
            items.push({ id: 'no-show', icon: 'user-slash', text: this.intl.t('rentals.rentals.no-show'), fn: () => this.startEnding('no-show') });
        }
        if (rental.isQuote && this.abilities.can('rentals delete rental')) {
            if (items.length) {
                items.push({ separator: true });
            }
            items.push({ id: 'delete', icon: 'trash', class: 'text-red-500', text: this.intl.t('rentals.rentals.delete'), fn: () => this.deleteQuote() });
        }

        if (items.length) {
            buttons.push({ id: 'more', icon: 'ellipsis-h', size: 'sm', renderInPlace: true, items });
        }

        return buttons;
    }

    @task *loadPresets() {
        try {
            const response = yield this.fetch.get('settings', {}, { namespace: 'rentals/int/v1' });
            this.presets = response?.settings?.charge_presets ?? [];
        } catch {
            this.presets = [];
        }
    }

    @action startExtending() {
        this.stopEnding();
        this.extending = this.rental?.return_due_at ?? null;
    }

    @action stopExtending() {
        this.extending = null;
    }

    @action setExtending(value) {
        this.extending = value instanceof Date ? value : new Date(value);
    }

    @task *extend() {
        if (!this.extending) {
            return;
        }

        try {
            yield this.fetch.post(
                `rentals/${this.rental.id}/extend`,
                { return_due_at: new Date(this.extending).toISOString() },
                { namespace: 'rentals/int/v1', normalizeToEmberData: true, normalizeModelType: 'rental' }
            );
            this.notifications.success(
                this.intl.t('rentals.extend.done', {
                    reference: this.rental.reference ?? '',
                    date: this.intl.formatDate(this.rental.return_due_at, { dateStyle: 'medium', timeStyle: 'short' }),
                })
            );
            this.extending = null;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action startEnding(step) {
        this.extending = null;
        this.ending = step;
        this.reason = '';
    }

    @action stopEnding() {
        this.ending = null;
        this.reason = '';
    }

    @action setReason(event) {
        this.reason = event?.target?.value ?? '';
    }

    @task *end() {
        const step = this.ending;
        if (!step) {
            return;
        }

        try {
            yield this.rentalActions.runStep.perform(this.rental, step, { reason: this.reason.trim() || null });
            this.notifications.success(this.intl.t(step === 'cancel' ? 'rentals.rentals.cancelled' : 'rentals.rentals.no-show-recorded', { reference: this.rental.reference ?? '' }));
            this.stopEnding();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    deleteQuote() {
        return this.rentalActions.deleteQuote(this.rental, {
            taskOptions: { callback: () => this.close({ refresh: true }) },
        });
    }

    @action close({ refresh = false } = {}) {
        this.stopEnding();
        this.stopExtending();
        this.overlay?.close();
        return returnToList(this.hostRouter, 'console.rentals.rentals.index', { refresh });
    }
}
