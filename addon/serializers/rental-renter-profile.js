import RentalsApplicationSerializer from './rentals-application';

/**
 * A renter profile never receives its identity number back, only a masked copy; it sends
 * `id_number` only when someone typed a new one.
 */
export default class RentalRenterProfileSerializer extends RentalsApplicationSerializer {
    attrs = {
        contact: { serialize: false },
        licence_expired: { serialize: false },
        id_number_masked: { serialize: false },
        has_id_number: { serialize: false },
        verified_at: { serialize: false },
        documents_count: { serialize: false },
        can_view_documents: { serialize: false },
        purge_after: { serialize: false },
        created_at: { serialize: false },
        updated_at: { serialize: false },
    };

    /** What comes back never holds the number: forget the one typed, so it is not sent again. */
    normalize(modelClass, hash, prop) {
        return super.normalize(modelClass, { ...hash, id_number: null }, prop);
    }

    serialize(snapshot, options) {
        const json = super.serialize(snapshot, options);

        if (!json.id_number) {
            delete json.id_number;
        }

        return json;
    }
}
