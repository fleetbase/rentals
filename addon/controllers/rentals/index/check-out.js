import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import HandoverDraft from '../../../utils/handover-draft';
import returnToList from '../../../utils/return-to-list';
import defaultCurrency from '../../../utils/default-currency';

const NAMESPACE = 'rentals/int/v1';

/**
 * The check-out panel: the form, and sending it. On success the rental's details open, with
 * the signed agreement ready to download. Leaving without saving deletes the photos taken.
 */
export default class RentalsIndexCheckOutController extends Controller {
    @service fetch;
    @service hostRouter;
    @service notifications;
    @service intl;
    @service currentUser;
    @service rentalActions;

    kind = 'check-out';

    @tracked overlay;
    @tracked draft = null;
    @tracked settings = {};
    @tracked record = {};

    get rental() {
        return this.model?.rental;
    }

    get title() {
        return this.intl.t(`rentals.handover.title.${this.kind}`, { reference: this.rental?.reference ?? '' });
    }

    /** The same step as the button under the form, kept in sight in the header. */
    get actionButtons() {
        const out = this.kind === 'check-out';

        return [
            {
                id: 'submit',
                type: 'primary',
                icon: out ? 'key' : 'flag-checkered',
                text: this.intl.t(out ? 'rentals.handover.submit-out' : 'rentals.handover.submit-in'),
                permission: `rentals ${this.kind} rental`,
                isLoading: this.submit.isRunning,
                disabled: !this.draft?.isReady || this.submit.isRunning,
                onClick: () => this.submit.perform(),
            },
        ];
    }

    get currency() {
        return this.rental?.currency || this.settings.default_currency || defaultCurrency(this.currentUser);
    }

    /** The check-out this check-in closes, for its readings. */
    get checkOut() {
        return (this.record?.handovers ?? []).find((handover) => handover.kind === 'check_out') ?? null;
    }

    /** Fleet-Ops keeps the odometer as a decimal; people read whole units. */
    get lastOdometer() {
        const reading = Number(this.record?.vehicle?.odometer);

        return Number.isFinite(reading) && reading > 0 ? Math.round(reading) : null;
    }

    /** Called by the route with what it loaded. */
    start({ rental, settings, record }) {
        this.settings = settings ?? {};
        this.record = record ?? {};
        this.draft = new HandoverDraft(this.kind, {
            checklistItems: this.settings.checklist_items ?? [],
            signerName: rental.renterName ?? rental.customerName ?? '',
            minOdometer: this.kind === 'check-in' ? (this.checkOut?.odometer ?? null) : null,
            hasRenter: Boolean(rental.renter),
            licenceRunsOut: Boolean(rental.licence_warning),
        });
    }

    @task *submit() {
        const draft = this.draft;
        const rental = this.rental;
        if (!draft?.isReady) {
            return;
        }

        try {
            yield this.fetch.post(`rentals/${rental.id}/${this.kind}`, draft.payload(), {
                namespace: NAMESPACE,
                normalizeToEmberData: true,
                normalizeModelType: 'rental',
            });
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        this.notifications.success(this.intl.t(`rentals.handover.done.${this.kind}`, { reference: rental.reference ?? '' }));
        this.draft = null;
        this.overlay?.close();
        yield returnToList(this.hostRouter, 'console.rentals.rentals.index', { refresh: true });
        yield this.rentalActions.transition.view(rental);
    }

    @action editRental() {
        this.discardPhotos();
        return this.rentalActions.transition.edit(this.rental);
    }

    @action cancel() {
        this.discardPhotos();
        this.overlay?.close();
        return this.rentalActions.transition.view(this.rental);
    }

    /** Photos uploaded for a handover that is not saved are deleted again. */
    discardPhotos() {
        const photos = this.draft?.allPhotos ?? [];
        for (const photo of photos) {
            this.fetch.delete(`rentals/${this.rental.id}/photos/${photo.uuid}`, {}, { namespace: NAMESPACE }).catch(() => {});
        }
        this.draft = null;
    }
}
