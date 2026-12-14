import Model, { attr } from '@ember-data/model';

export const RENTAL_STATUSES = ['quote', 'reserved', 'active', 'returned', 'closed', 'cancelled', 'no_show'];

/**
 * A rental, from quote to closed. A quote holds nothing; confirming it books the vehicle,
 * fixes its rates and gives it a number. Prices are kept in the smallest currency unit.
 *
 * `customer`, `renter` and `vehicle` are read-only summaries the server embeds; change
 * them through their `_uuid` fields.
 */
export default class RentalModel extends Model {
    @attr('string') public_id;
    @attr('string') number;
    @attr('string', { defaultValue: 'quote' }) status;
    @attr('string') customer_uuid;
    @attr('string') customer_type;
    @attr('raw') customer;
    @attr('string') renter_profile_uuid;
    @attr('raw') renter;
    @attr('string') vehicle_uuid;
    @attr('raw') vehicle;
    @attr('string') rate_plan_uuid;
    @attr('string') rate_plan_name;
    @attr('raw') rates;
    @attr('date') pickup_at;
    @attr('date') return_due_at;
    @attr('date') picked_up_at;
    @attr('date') returned_at;
    @attr('string') pickup_place_uuid;
    @attr('string') return_place_uuid;
    @attr('number') included_distance;
    @attr('string') distance_unit;
    @attr('string') currency;
    @attr('raw') charges;
    @attr('number') subtotal;
    @attr('number') tax;
    @attr('number') estimated_total;
    @attr('number') total;
    @attr('number') charges_total;
    @attr('number') unbilled_total;
    @attr('number') deposit_amount;
    @attr('string') deposit_status;
    @attr('string') deposit_method;
    @attr('number') deposit_held;
    @attr('number') deposit_applied;
    @attr('number') deposit_refunded;
    @attr('date') deposit_received_at;
    @attr('date') deposit_refund_due_at;
    @attr('date') deposit_settled_at;
    @attr('date') closed_at;
    @attr('date') paid_at;
    @attr('string') billing;
    @attr('raw') invoices;
    @attr('string') statement_file_uuid;
    @attr('raw') extensions;
    @attr('string') external_contract_ref;
    @attr('string') agreement_file_uuid;
    @attr('string') notes;
    @attr('boolean') licence_warning;
    @attr('date') cancelled_at;
    @attr('string') cancel_reason;
    @attr('raw') meta;
    @attr('date') created_at;
    @attr('date') updated_at;

    get isQuote() {
        return this.status === 'quote';
    }

    get isReserved() {
        return this.status === 'reserved';
    }

    /** Out with the renter: checked out, not yet back. */
    get isActive() {
        return this.status === 'active';
    }

    get isReturned() {
        return this.status === 'returned';
    }

    get isClosed() {
        return this.status === 'closed';
    }

    /** Checked out at some point, so it has handovers to show. */
    get hasHandovers() {
        return ['active', 'returned', 'closed'].includes(this.status);
    }

    get isCancelled() {
        return this.status === 'cancelled' || this.status === 'no_show';
    }

    /** Quotes and reservations can still be changed. */
    get isOpen() {
        return this.isQuote || this.isReserved;
    }

    /** The rental number, or the quote's public id before it has one. */
    get reference() {
        return this.number || this.public_id || null;
    }

    get customerName() {
        return this.customer?.name ?? null;
    }

    get renterName() {
        return this.renter?.name ?? null;
    }

    get vehicleName() {
        return this.vehicle?.display_name ?? null;
    }

    get plateNumber() {
        return this.vehicle?.plate_number ?? null;
    }
}
