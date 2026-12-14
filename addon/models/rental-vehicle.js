import Model, { attr } from '@ember-data/model';

/**
 * A Fleet-Ops vehicle in the rental fleet. `vehicle` and `rate_plan` are read-only
 * summaries the server embeds; change the plan through `rate_plan_uuid`.
 */
export default class RentalVehicleModel extends Model {
    @attr('string') public_id;
    @attr('string') company_uuid;
    @attr('string') vehicle_uuid;
    @attr('string') class;
    @attr('string') rate_plan_uuid;
    @attr('boolean', { defaultValue: true }) active;
    @attr('string') notes;
    @attr('raw') vehicle;
    @attr('raw') rate_plan;
    @attr('raw') meta;
    @attr('date') created_at;
    @attr('date') updated_at;

    /** The vehicle's name, or null when the Fleet-Ops vehicle has been deleted. */
    get name() {
        return this.vehicle?.display_name ?? null;
    }

    get plateNumber() {
        return this.vehicle?.plate_number ?? null;
    }

    get ratePlanName() {
        return this.rate_plan?.name ?? null;
    }
}
