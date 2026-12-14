import Model, { attr } from '@ember-data/model';

/**
 * Time a vehicle is held, by a rental or by a manual block. A booking occupies
 * [starts_at, ends_at). Only blocks are changed from the calendar; a rental's booking
 * follows the rental.
 */
export default class RentalBookingModel extends Model {
    @attr('string') public_id;
    @attr('string') vehicle_uuid;
    @attr('date') starts_at;
    @attr('date') ends_at;
    @attr('string', { defaultValue: 'block' }) kind;
    @attr('string', { defaultValue: 'held' }) status;
    @attr('string') rental_uuid;
    @attr('raw') rental;
    @attr('string') reason;
    @attr('raw') meta;
    @attr('date') created_at;
    @attr('date') updated_at;

    get isBlock() {
        return this.kind === 'block';
    }

    /** Whether the booking still keeps its vehicle from being booked. */
    get isHolding() {
        return this.status !== 'released' && !this.isDeleted;
    }
}
