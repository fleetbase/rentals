import { tracked } from '@glimmer/tracking';

/** The lines staff add by hand. A discount takes money off; its price is entered without a sign. */
export const MANUAL_CHARGE_TYPES = ['extra', 'damage', 'cleaning', 'fine', 'toll', 'discount'];

/** Statuses in which a rental's charges can still change. */
export const CHARGES_OPEN = ['quote', 'reserved', 'active', 'returned'];

/**
 * A line being added or changed by hand. Prices are minor units; the tax rate is a percentage,
 * left empty to use the rental's own rate.
 */
export default class ChargeDraft {
    @tracked type = 'extra';
    @tracked description = '';
    @tracked quantity = '1';
    @tracked unit_price = 0;
    @tracked tax_rate = '';

    /** The line changed, or null for a new one. */
    uuid = null;

    constructor(values = {}) {
        Object.assign(this, values);
    }

    /** A draft for an existing line: its price without the discount's minus sign. */
    static from(line) {
        return new ChargeDraft({
            uuid: line.uuid,
            type: line.type,
            description: line.description ?? '',
            quantity: String(line.quantity ?? 1),
            unit_price: Math.abs(Number(line.unit_price) || 0),
            tax_rate: line.tax_rate === null || line.tax_rate === undefined ? '' : String(line.tax_rate),
        });
    }

    /** A draft started from a settings preset. */
    static fromPreset(preset) {
        return new ChargeDraft({
            type: preset.type,
            description: preset.description ?? '',
            unit_price: Number(preset.unit_price) || 0,
            tax_rate: preset.tax_rate === null || preset.tax_rate === undefined ? '' : String(preset.tax_rate),
        });
    }

    get isNew() {
        return !this.uuid;
    }

    get quantityNumber() {
        const quantity = Number(this.quantity);
        return Number.isFinite(quantity) ? quantity : NaN;
    }

    /** What is still needed before it can be saved: price, quantity or tax. */
    get problems() {
        const problems = [];
        if (!(Number(this.unit_price) > 0)) {
            problems.push('price');
        }
        if (!(this.quantityNumber > 0)) {
            problems.push('quantity');
        }
        if (this.tax_rate !== '' && !(Number(this.tax_rate) >= 0 && Number(this.tax_rate) <= 100)) {
            problems.push('tax');
        }
        return problems;
    }

    get isValid() {
        return this.problems.length === 0;
    }

    /** The line's amount before tax, below zero for a discount. */
    get amount() {
        const amount = Math.round((this.quantityNumber || 0) * (Number(this.unit_price) || 0));
        return this.type === 'discount' ? -amount : amount;
    }

    toJSON() {
        return {
            type: this.type,
            description: this.description.trim() || null,
            quantity: this.quantityNumber,
            unit_price: Number(this.unit_price) || 0,
            tax_rate: this.tax_rate === '' ? null : Number(this.tax_rate),
        };
    }
}
