import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import closingFigures from '../../../utils/closing';
import returnToList from '../../../utils/return-to-list';

/**
 * The close panel: a last look at the charges, the decision about a held deposit, and what the
 * invoice will come to. Closing raises the invoice (or the statement without Ledger) and locks
 * the rental.
 */
export default class RentalsIndexCloseController extends Controller {
    @service fetch;
    @service hostRouter;
    @service notifications;
    @service intl;
    @service rentalActions;

    @tracked overlay;
    @tracked settings = {};
    @tracked ledger = null;
    /** refund, apply or hold: asked only while a deposit is held. */
    @tracked deposit = null;

    get rental() {
        return this.model?.rental;
    }

    get title() {
        return this.intl.t('rentals.closing.title', { reference: this.rental?.reference ?? '' });
    }

    get figures() {
        return closingFigures(this.rental, this.deposit);
    }

    get isReady() {
        return !this.figures.needsDecision || Boolean(this.deposit);
    }

    get decisions() {
        const figures = closingFigures(this.rental, 'apply');
        const money = (amount) => this.money(amount);

        return ['apply', 'refund', 'hold'].map((value) => ({
            value,
            title: this.intl.t(`rentals.closing.deposit.${value}.title`),
            body: this.intl.t(`rentals.closing.deposit.${value}.body`, {
                applied: money(figures.applied),
                left: money(figures.held - figures.applied),
                held: money(figures.held),
            }),
            active: this.deposit === value,
        }));
    }

    get submitText() {
        if (this.figures.invoice <= 0) {
            return this.intl.t('rentals.closing.submit-nothing');
        }

        return this.intl.t(this.ledger === false ? 'rentals.closing.submit-statement' : 'rentals.closing.submit');
    }

    get actionButtons() {
        return [
            {
                id: 'close-rental',
                type: 'primary',
                icon: 'lock',
                text: this.submitText,
                permission: 'rentals close rental',
                isLoading: this.submit.isRunning,
                disabled: !this.isReady || this.submit.isRunning,
                onClick: () => this.submit.perform(),
            },
        ];
    }

    /** Called by the route with what it loaded. */
    start({ settings, ledger, rental }) {
        this.settings = settings ?? {};
        this.ledger = ledger;
        this.deposit = rental?.deposit_held > 0 ? 'apply' : null;
    }

    @action setDeposit(value) {
        this.deposit = value;
    }

    @task *submit() {
        const rental = this.rental;
        if (!this.isReady) {
            return;
        }

        let closed;
        try {
            closed = yield this.fetch.post(`rentals/${rental.id}/close`, this.deposit ? { deposit: this.deposit } : {}, {
                namespace: 'rentals/int/v1',
                normalizeToEmberData: true,
                normalizeModelType: 'rental',
            });
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        const invoice = closed?.invoices?.[0]?.number ?? null;
        this.notifications.success(
            invoice ? this.intl.t('rentals.closing.done-invoice', { reference: rental.reference ?? '', invoice }) : this.intl.t('rentals.closing.done', { reference: rental.reference ?? '' })
        );
        this.overlay?.close();
        yield returnToList(this.hostRouter, 'console.rentals.rentals.index', { refresh: true });
        yield this.rentalActions.transition.view(rental);
    }

    @action cancel() {
        this.overlay?.close();
        return this.rentalActions.transition.view(this.rental);
    }

    money(amount) {
        try {
            return new Intl.NumberFormat(this.intl.primaryLocale ?? 'en-us', { style: 'currency', currency: this.rental?.currency ?? 'USD' }).format((Number(amount) || 0) / 100);
        } catch {
            return String((Number(amount) || 0) / 100);
        }
    }
}
