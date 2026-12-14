import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { untrack } from '@glimmer/validator';
import { RATE_UNITS } from '../../models/rental-rate-plan';
import { distanceUnits, ratePlanStatuses } from '../../utils/options';

export const MONEY_FIELDS = [...RATE_UNITS, 'deposit_amount', 'excess_distance_rate', 'late_fee_per_hour'];

const startingAmountsByRecord = new WeakMap();

/**
 * The money amounts a record had when the form first showed it, kept per record. Read untracked:
 * otherwise the snapshot would depend on the live amounts, and every change would push it back
 * into the fields again.
 */
function startingAmountsOf(resource) {
    if (!startingAmountsByRecord.has(resource)) {
        startingAmountsByRecord.set(
            resource,
            untrack(() => Object.fromEntries(MONEY_FIELDS.map((key) => [key, resource[key]])))
        );
    }

    return startingAmountsByRecord.get(resource);
}

/**
 * The fields of a rate plan. Each rate unit can be switched on or off: off means the plan
 * does not charge by that unit (null), which is different from a price of zero.
 *
 * Money fields get the amount the record started with, not its live value: MoneyInput writes
 * a changed @value straight into its formatted field, so feeding the stored cents back while
 * someone types garbles the amount. Edits reach the record through @onChange alone.
 */
export default class RentalRatePlanFormComponent extends Component {
    @service intl;

    get startingAmounts() {
        return startingAmountsOf(this.args.resource);
    }

    statuses = ratePlanStatuses(this.intl);
    distanceUnits = distanceUnits(this.intl);

    /** One row per rate unit. Built once, so a changing amount never rebuilds a row's fields. */
    units = RATE_UNITS.map((key) => ({ key, label: this.intl.t(`rentals.rate-plans.fields.${key}`) }));

    /** Which units the plan charges by: a unit is offered when it has an amount, zero included. */
    get offered() {
        const resource = this.args.resource;
        return Object.fromEntries(RATE_UNITS.map((key) => [key, resource[key] !== null && resource[key] !== undefined]));
    }

    get noPrice() {
        return Object.values(this.offered).every((offered) => !offered);
    }

    @action toggleUnit(key, offered) {
        const amount = offered ? 0 : null;
        // The amount field is created afresh when a unit is switched on, so it starts from here.
        this.startingAmounts[key] = amount;
        this.args.resource[key] = amount;
    }

    @action setAmount(key, amount) {
        this.args.resource[key] = amount;
    }

    @action setNumber(key, event) {
        const value = event.target.value;
        this.args.resource[key] = value === '' ? null : Number(value);
    }

    @action setCurrency(code) {
        this.args.resource.currency = code;
    }
}
