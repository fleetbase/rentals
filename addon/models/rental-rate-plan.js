import Model, { attr } from '@ember-data/model';

/** The rate units a plan can charge by, smallest first. */
export const RATE_UNITS = ['hourly_rate', 'daily_rate', 'weekly_rate', 'monthly_rate'];

/**
 * The prices a rentable vehicle is let at. Amounts are integers in the currency's minor
 * unit (cents for USD); MoneyInput reads and writes them in that unit.
 */
export default class RentalRatePlanModel extends Model {
    @attr('string') public_id;
    @attr('string') company_uuid;
    @attr('string') name;
    @attr('string') description;
    @attr('string', { defaultValue: 'USD' }) currency;
    @attr('number') hourly_rate;
    @attr('number') daily_rate;
    @attr('number') weekly_rate;
    @attr('number') monthly_rate;
    @attr('number') included_distance_per_day;
    @attr('string', { defaultValue: 'km' }) distance_unit;
    @attr('number') excess_distance_rate;
    @attr('number', { defaultValue: 0 }) deposit_amount;
    @attr('number', { defaultValue: 0 }) tax_rate;
    @attr('number') grace_minutes;
    @attr('number') late_fee_per_hour;
    @attr('string', { defaultValue: 'active' }) status;
    @attr('raw') meta;
    @attr('date') created_at;
    @attr('date') updated_at;

    /** The rate units this plan has a price for. */
    get pricedUnits() {
        return RATE_UNITS.filter((unit) => this[unit] !== null && this[unit] !== undefined);
    }

    get hasPrice() {
        return this.pricedUnits.length > 0;
    }

    get isActive() {
        return this.status === 'active';
    }
}
