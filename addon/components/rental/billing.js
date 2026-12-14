import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const OPTIONS = { namespace: 'rentals/int/v1', normalizeToEmberData: true, normalizeModelType: 'rental' };

/** Where Ledger shows an invoice in the console. */
export const LEDGER_INVOICE_ROUTE = 'console.ledger.billing.invoices.index.details';

/** Badge colours for Ledger's invoice statuses. */
export const INVOICE_BADGES = { draft: 'default', sent: 'info', viewed: 'info', partial: 'warning', paid: 'success', overdue: 'danger', void: 'default', cancelled: 'default' };

/**
 * How the rental is billed: its Ledger invoices with what is paid and owed, or its charges
 * statement when Ledger is not installed, and invoicing the charges so far before the close.
 *
 * @argument {RentalModel} rental
 */
export default class RentalBillingComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;
    @service abilities;
    @service modalsManager;
    @service hostRouter;

    @tracked ledger = null;

    constructor() {
        super(...arguments);
        this.loadCapabilities.perform();
    }

    get rental() {
        return this.args.rental;
    }

    get invoices() {
        return (this.rental?.invoices ?? []).map((invoice) => ({
            ...invoice,
            badge: INVOICE_BADGES[invoice.status] ?? 'default',
            statusLabel: this.intl.exists(`rentals.billing.invoice-statuses.${invoice.status}`) ? this.intl.t(`rentals.billing.invoice-statuses.${invoice.status}`) : invoice.status,
        }));
    }

    get outstanding() {
        return this.invoices.reduce((sum, invoice) => sum + (Number(invoice.balance) || 0), 0);
    }

    get isStatement() {
        return this.rental?.billing === 'statement';
    }

    get canInvoiceNow() {
        return this.ledger === true && ['reserved', 'active', 'returned'].includes(this.rental?.status) && this.rental?.unbilled_total > 0 && this.abilities.can('rentals invoice rental');
    }

    @task *loadCapabilities() {
        try {
            const capabilities = yield this.fetch.get('capabilities', {}, { namespace: 'rentals/int/v1' });
            this.ledger = Boolean(capabilities?.ledger);
        } catch {
            this.ledger = null;
        }
    }

    @action openInvoice(invoice) {
        try {
            return this.hostRouter.transitionTo(LEDGER_INVOICE_ROUTE, invoice.uuid);
        } catch {
            this.notifications.warning(this.intl.t('rentals.billing.ledger-unavailable'));
        }
    }

    @task *openStatement() {
        try {
            const { url } = yield this.fetch.get(`rentals/${this.rental.id}/statement`, {}, { namespace: 'rentals/int/v1' });
            window.open(url, '_blank', 'noopener');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action invoiceNow() {
        return this.modalsManager.confirm({
            title: this.intl.t('rentals.billing.invoice-now-title'),
            body: this.intl.t('rentals.billing.invoice-now-body', { amount: this.money(this.rental.unbilled_total) }),
            acceptButtonText: this.intl.t('rentals.billing.invoice-now'),
            acceptButtonIcon: 'file-invoice-dollar',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.fetch.post(`rentals/${this.rental.id}/invoice`, {}, OPTIONS);
                    modal.done();
                    this.notifications.success(this.intl.t('rentals.billing.invoiced'));
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    money(amount) {
        try {
            return new Intl.NumberFormat(this.intl.primaryLocale ?? 'en-us', { style: 'currency', currency: this.rental.currency ?? 'USD' }).format((Number(amount) || 0) / 100);
        } catch {
            return String((Number(amount) || 0) / 100);
        }
    }
}
