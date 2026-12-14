import RentalsApplicationSerializer from './rentals-application';

export default class RentalVehicleSerializer extends RentalsApplicationSerializer {
    /** The vehicle and rate plan summaries are read-only. */
    attrs = {
        vehicle: { serialize: false },
        rate_plan: { serialize: false },
    };
}
