import Model, { attr } from '@ember-data/model';

export const ID_DOCUMENT_TYPES = ['passport', 'national_id', 'residence_permit', 'other'];

/**
 * The licence and identity details of a person who drives a rental vehicle, kept against
 * a Fleet-Ops contact. The identity number is write-only: the server returns a masked copy
 * to those allowed to see documents, and nothing to anyone else.
 */
export default class RentalRenterProfileModel extends Model {
    @attr('string') public_id;
    @attr('string') contact_uuid;
    @attr('raw') contact;
    @attr('string') licence_number;
    @attr('string') licence_country;
    @attr('string') licence_class;
    @attr('string') licence_expires_at;
    @attr('boolean') licence_expired;
    @attr('string') date_of_birth;
    @attr('string') id_document_type;
    @attr('string') id_number;
    @attr('string') id_number_masked;
    @attr('boolean') has_id_number;
    @attr('boolean', { defaultValue: false }) verified;
    @attr('date') verified_at;
    @attr('number') documents_count;
    @attr('boolean') can_view_documents;
    @attr('string') notes;
    @attr('date') purge_after;
    @attr('raw') meta;
    @attr('date') created_at;
    @attr('date') updated_at;

    get name() {
        return this.contact?.name ?? null;
    }

    get email() {
        return this.contact?.email ?? null;
    }

    get phone() {
        return this.contact?.phone ?? null;
    }
}
