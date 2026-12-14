import RentalsApplicationSerializer from './rentals-application';

export default class RentalBookingSerializer extends RentalsApplicationSerializer {
    /** Kind and status are decided by the server. */
    attrs = {
        kind: { serialize: false },
        status: { serialize: false },
        rental_uuid: { serialize: false },
        rental: { serialize: false },
    };
}
