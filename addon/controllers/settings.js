import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import getCurrency from '@fleetbase/ember-ui/utils/get-currency';
import { distanceUnits } from '../utils/options';
import defaultCurrency from '../utils/default-currency';
import { MANUAL_CHARGE_TYPES } from '../utils/charge-draft';

let presetKey = 0;

/** A quick-add charge being edited. The price input starts from `startingPrice`, as MoneyInput writes back on every key press. */
export class PresetRow {
    @tracked type = 'extra';
    @tracked description = '';
    @tracked unit_price = 0;
    @tracked tax_rate = '';

    constructor(preset = {}) {
        this.key = ++presetKey;
        this.type = preset.type ?? 'extra';
        this.description = preset.description ?? '';
        this.unit_price = Number(preset.unit_price) || 0;
        this.startingPrice = this.unit_price;
        this.tax_rate = preset.tax_rate === null || preset.tax_rate === undefined ? '' : String(preset.tax_rate);
    }

    /** What the server keeps; rows without a description are left out. */
    toJSON() {
        return { type: this.type, description: this.description.trim(), unit_price: this.unit_price, tax_rate: this.tax_rate === '' ? null : Number(this.tax_rate) };
    }
}

/** The settings the form edits, in the order the server returns them. */
export const SETTING_KEYS = [
    'number_prefix',
    'default_currency',
    'default_tax_rate',
    'grace_minutes',
    'turnaround_buffer_minutes',
    'distance_unit',
    'checklist_items',
    'retention_days',
    'sync_vehicle_status',
    'external_contract_mode',
    'agreement_terms',
    'refuel_charge_per_eighth',
    'store_document_files',
    'deposit_refund_days',
    'charge_presets',
    'pickup_reminder_hours',
    'return_reminder_hours',
    'email_customers',
];

export default class SettingsController extends Controller {
    @service fetch;
    @service notifications;
    @service intl;
    @service abilities;
    @service currentUser;

    @tracked number_prefix = '';
    @tracked default_currency = null;
    @tracked default_tax_rate = 0;
    @tracked grace_minutes = 30;
    @tracked turnaround_buffer_minutes = 0;
    @tracked distance_unit = 'km';
    @tracked checklist_items = [];
    @tracked retention_days = 365;
    @tracked sync_vehicle_status = true;
    @tracked external_contract_mode = false;
    @tracked agreement_terms = '';
    @tracked refuel_charge_per_eighth = 0;
    @tracked store_document_files = true;
    @tracked deposit_refund_days = 7;
    @tracked charge_presets = [];
    @tracked pickup_reminder_hours = 24;
    @tracked return_reminder_hours = 3;
    @tracked email_customers = true;

    get chargeTypes() {
        return MANUAL_CHARGE_TYPES.map((value) => ({ value, label: this.intl.t(`rentals.charges.types.${value}`) }));
    }

    @action addPreset() {
        this.charge_presets = [...this.charge_presets, new PresetRow()];
    }

    @action removePreset(row) {
        this.charge_presets = this.charge_presets.filter((preset) => preset !== row);
    }

    @action setPresetField(row, field, event) {
        row[field] = event.target.value;
    }

    @action setPresetType(row, type) {
        row.type = type;
    }

    @action setPresetPrice(row, amount) {
        row.unit_price = Math.max(0, Number(amount) || 0);
    }

    get distanceUnits() {
        return distanceUnits(this.intl);
    }

    currencies = getCurrency();

    /** The currency money settings are entered in: the default currency, else the organisation's. */
    get moneyCurrency() {
        return this.defaultCurrencyData?.code ?? defaultCurrency(this.currentUser);
    }

    /**
     * The refuelling charge as loaded. MoneyInput writes back on every key press, so it is
     * given the amount it started from rather than the live value.
     */
    @tracked startingRefuelCharge = 0;

    @action setRefuelCharge(amount) {
        this.refuel_charge_per_eighth = Math.max(0, Number(amount) || 0);
    }

    @action setTerms(event) {
        this.agreement_terms = event.target.value;
    }

    /**
     * The currency shown as picked. An empty setting means the organisation currency, so the
     * select shows its placeholder (null) rather than a currency of its own choosing.
     */
    get defaultCurrencyData() {
        const code = this.default_currency;
        const currency = typeof code === 'string' && code.length === 3 ? getCurrency(code) : null;

        return currency && !Array.isArray(currency) ? currency : null;
    }

    /** Picking a currency sets it; clearing the select goes back to the organisation currency. */
    @action setDefaultCurrency(currency) {
        this.default_currency = currency?.code ?? null;
    }

    get canUpdate() {
        return this.abilities.can('rentals update settings');
    }

    load(settings = {}) {
        for (const key of SETTING_KEYS) {
            if (key in settings) {
                if (key === 'checklist_items') {
                    this[key] = [...(settings[key] ?? [])];
                } else if (key === 'charge_presets') {
                    this[key] = (settings[key] ?? []).map((preset) => new PresetRow(preset));
                } else {
                    this[key] = settings[key];
                }
            }
        }
        this.startingRefuelCharge = this.refuel_charge_per_eighth;
    }

    get payload() {
        return Object.fromEntries(
            SETTING_KEYS.map((key) => [key, key === 'charge_presets' ? this.charge_presets.map((row) => row.toJSON()).filter((preset) => preset.description !== '') : this[key]])
        );
    }

    @action setNumber(key, event) {
        const value = event.target.value;
        this[key] = value === '' ? 0 : Number(value);
    }

    @action setValue(key, value) {
        this[key] = value;
    }

    /** Saves the form. The canvas settings bar runs it (Save, ⌘S); the classic layout has a Save button. */
    @task *saveSettings() {
        try {
            const { settings } = yield this.fetch.put('settings', { settings: this.payload }, { namespace: 'rentals/int/v1' });
            this.load(settings);
            this.notifications.success(this.intl.t('rentals.settings.saved'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Reloads the saved settings: the canvas settings bar's Discard. */
    @task *getSettings() {
        try {
            const { settings } = yield this.fetch.get('settings', {}, { namespace: 'rentals/int/v1' });
            this.load(settings);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
