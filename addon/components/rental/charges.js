import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import ChargeDraft, { CHARGES_OPEN, MANUAL_CHARGE_TYPES } from '../../utils/charge-draft';

const OPTIONS = { namespace: 'rentals/int/v1', normalizeToEmberData: true, normalizeModelType: 'rental' };

/**
 * A rental's charges: every line with its tax and amount, and, while the rental is open, adding
 * lines by hand (with the presets from the settings), changing and removing them, and waiving
 * any line. The server answers each change with the rental, which updates it in the store.
 *
 * @argument {RentalModel} rental
 * @argument {Array} [presets] settings' charge presets
 * @argument {Boolean} [readOnly]
 */
export default class RentalChargesComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;
    @service abilities;
    @service modalsManager;

    /** The line being added or changed, or null. */
    @tracked draft = null;

    get rental() {
        return this.args.rental;
    }

    get currency() {
        return this.rental?.currency;
    }

    get lines() {
        return this.rental?.charges ?? [];
    }

    get isOpen() {
        return !this.args.readOnly && CHARGES_OPEN.includes(this.rental?.status);
    }

    get canAdd() {
        return this.isOpen && this.abilities.can('rentals create rental-charge');
    }

    get canEdit() {
        return this.isOpen && this.abilities.can('rentals update rental-charge');
    }

    get canRemove() {
        return this.isOpen && this.abilities.can('rentals delete rental-charge');
    }

    get canWaive() {
        return this.isOpen && this.abilities.can('rentals waive rental-charge');
    }

    get presets() {
        return this.args.presets ?? [];
    }

    get types() {
        return MANUAL_CHARGE_TYPES.map((value) => ({ value, label: this.intl.t(`rentals.charges.types.${value}`) }));
    }

    /** The rental's own tax rate, used when a line leaves its rate empty. */
    get defaultTaxRate() {
        return this.rental?.rates?.tax_rate ?? null;
    }

    get hasInvoiced() {
        return this.lines.some((line) => line.invoiced);
    }

    rows = (lines) =>
        lines.map((line) => ({
            line,
            typeLabel: this.intl.t(`rentals.charges.types.${line.type}`),
            showQuantity: Number(line.quantity) !== 1 || line.source === 'manual',
            canEdit: this.canEdit && line.editable,
            canRemove: this.canRemove && line.editable,
            canWaive: this.canWaive && !line.invoiced,
        }));

    get rowsList() {
        return this.rows(this.lines);
    }

    @action startAdd(preset = null) {
        this.draft = preset ? ChargeDraft.fromPreset(preset) : new ChargeDraft();
    }

    @action startEdit(line) {
        this.draft = ChargeDraft.from(line);
    }

    @action cancel() {
        this.draft = null;
    }

    @action setType(type) {
        this.draft.type = type;
    }

    @action setField(field, event) {
        this.draft[field] = event.target.value;
    }

    @action setPrice(amount) {
        this.draft.unit_price = Number(amount) || 0;
    }

    @action submit(event) {
        event?.preventDefault?.();
        return this.save.perform();
    }

    @task *save() {
        const draft = this.draft;
        if (!draft?.isValid) {
            return;
        }

        try {
            if (draft.isNew) {
                yield this.fetch.post(`rentals/${this.rental.id}/charges`, draft.toJSON(), OPTIONS);
            } else {
                yield this.fetch.put(`rentals/${this.rental.id}/charges/${draft.uuid}`, draft.toJSON(), OPTIONS);
            }
            this.notifications.success(this.intl.t(draft.isNew ? 'rentals.charges.added' : 'rentals.charges.saved'));
            this.draft = null;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action remove(line) {
        return this.modalsManager.confirm({
            title: this.intl.t('rentals.charges.remove-title'),
            body: this.intl.t('rentals.charges.remove-body', { line: line.description }),
            acceptButtonText: this.intl.t('rentals.charges.remove'),
            acceptButtonIcon: 'trash',
            acceptButtonScheme: 'danger',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.fetch.delete(`rentals/${this.rental.id}/charges/${line.uuid}`, {}, OPTIONS);
                    modal.done();
                    this.notifications.success(this.intl.t('rentals.charges.removed'));
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    @task *toggleWaive(line) {
        try {
            yield this.fetch.post(`rentals/${this.rental.id}/charges/${line.uuid}/waive`, { waived: !line.waived }, OPTIONS);
            this.notifications.success(this.intl.t(line.waived ? 'rentals.charges.restored' : 'rentals.charges.waived-done'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
