import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const OPTIONS = { namespace: 'rentals/int/v1', normalizeToEmberData: true, normalizeModelType: 'rental' };

export const DEPOSIT_METHODS = ['cash', 'card', 'bank_transfer', 'other'];

/** Today as YYYY-MM-DD in the browser's time zone, for a date input. */
export function today(now = new Date()) {
    const pad = (value) => String(value).padStart(2, '0');
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

/**
 * The deposit: how much, where it stands and what happened to it, with recording it as received
 * and recording the refund. Nothing is charged to a card: these record what happened at the desk.
 *
 * @argument {RentalModel} rental
 */
export default class RentalDepositComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;
    @service abilities;
    @service modalsManager;

    @tracked receiving = false;
    @tracked method = 'cash';
    @tracked receivedOn = today();

    get rental() {
        return this.args.rental;
    }

    get state() {
        return this.rental?.deposit_status ?? null;
    }

    get badgeType() {
        return { due: 'warning', held: 'info', applied: 'success', refunded: 'success' }[this.state] ?? 'default';
    }

    get canUpdate() {
        return this.abilities.can('rentals update rental');
    }

    get canReceive() {
        return this.canUpdate && this.state === 'due' && ['reserved', 'active', 'returned'].includes(this.rental?.status);
    }

    get canRefund() {
        return this.canUpdate && this.rental?.deposit_held > 0;
    }

    /** A held deposit whose refund date has passed. */
    get refundOverdue() {
        const due = this.rental?.deposit_refund_due_at;
        return Boolean(due && this.rental?.deposit_held > 0 && new Date(due) < new Date());
    }

    get methods() {
        return DEPOSIT_METHODS.map((value) => ({ value, label: this.intl.t(`rentals.deposit.methods.${value}`) }));
    }

    get methodLabel() {
        const method = this.rental?.deposit_method;
        return method ? this.intl.t(`rentals.deposit.methods.${method}`) : null;
    }

    get maxDate() {
        return today();
    }

    @action startReceiving() {
        this.method = 'cash';
        this.receivedOn = today();
        this.receiving = true;
    }

    @action stopReceiving() {
        this.receiving = false;
    }

    @action setMethod(method) {
        this.method = method;
    }

    @action setReceivedOn(event) {
        this.receivedOn = event.target.value;
    }

    @action submit(event) {
        event?.preventDefault?.();
        return this.receive.perform();
    }

    @task *receive() {
        try {
            // Midday local time, so the day stays the same in any time zone the server shows it in.
            const receivedAt = this.receivedOn ? new Date(`${this.receivedOn}T12:00:00`) : new Date();
            const at = receivedAt > new Date() ? new Date() : receivedAt;
            yield this.fetch.post(`rentals/${this.rental.id}/deposit/receive`, { method: this.method, received_at: at.toISOString() }, OPTIONS);
            this.notifications.success(this.intl.t('rentals.deposit.received-done'));
            this.receiving = false;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action refund() {
        const amount = this.rental.deposit_held;
        return this.modalsManager.confirm({
            title: this.intl.t('rentals.deposit.refund-title'),
            body: this.intl.t('rentals.deposit.refund-body', { amount: this.formatAmount(amount), customer: this.rental.customerName ?? this.intl.t('rentals.deposit.the-customer') }),
            acceptButtonText: this.intl.t('rentals.deposit.refund'),
            acceptButtonIcon: 'rotate-left',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.fetch.post(`rentals/${this.rental.id}/deposit/refund`, {}, OPTIONS);
                    modal.done();
                    this.notifications.success(this.intl.t('rentals.deposit.refunded-done'));
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    formatAmount(amount) {
        try {
            return new Intl.NumberFormat(this.intl.primaryLocale ?? 'en-us', { style: 'currency', currency: this.rental.currency ?? 'USD' }).format((Number(amount) || 0) / 100);
        } catch {
            return String((Number(amount) || 0) / 100);
        }
    }
}
