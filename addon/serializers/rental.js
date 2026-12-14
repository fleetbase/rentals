import RentalsApplicationSerializer from './rentals-application';

/**
 * A rental sends only what a person chooses: customer, renter, vehicle, rate plan, dates,
 * places, deposit, contract reference and notes. Everything else (number, status, prices,
 * charges and the embedded summaries) is worked out by the server.
 */
export default class RentalSerializer extends RentalsApplicationSerializer {
    attrs = {
        number: { serialize: false },
        status: { serialize: false },
        customer: { serialize: false },
        renter: { serialize: false },
        vehicle: { serialize: false },
        rate_plan_name: { serialize: false },
        rates: { serialize: false },
        picked_up_at: { serialize: false },
        returned_at: { serialize: false },
        included_distance: { serialize: false },
        distance_unit: { serialize: false },
        currency: { serialize: false },
        charges: { serialize: false },
        subtotal: { serialize: false },
        tax: { serialize: false },
        estimated_total: { serialize: false },
        total: { serialize: false },
        deposit_status: { serialize: false },
        licence_warning: { serialize: false },
        cancelled_at: { serialize: false },
        cancel_reason: { serialize: false },
        created_at: { serialize: false },
        updated_at: { serialize: false },
    };

    /**
     * The deposit is sent only when someone changed it: an untouched deposit follows the
     * rate plan, while one sent is kept as set by hand.
     */
    serialize(snapshot, options) {
        const json = super.serialize(snapshot, options);

        if (!('deposit_amount' in (snapshot.changedAttributes?.() ?? {}))) {
            delete json.deposit_amount;
        }

        return json;
    }
}
