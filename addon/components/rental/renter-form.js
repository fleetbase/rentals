import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { ID_DOCUMENT_TYPES } from '../../models/rental-renter-profile';

/**
 * The fields of a renter profile: the person (a Fleet-Ops contact), their driving licence,
 * their identity document and whether someone has checked them. The identity number is
 * never shown back in full: a stored one shows masked, and typing a new one replaces it.
 */
export default class RentalRenterFormComponent extends Component {
    @service intl;
    @service abilities;

    @tracked selectedContact = null;

    constructor() {
        super(...arguments);
        this.selectedContact = this.args.resource?.contact ?? null;
    }

    get profile() {
        return this.args.resource;
    }

    get idDocumentTypes() {
        return ID_DOCUMENT_TYPES.map((value) => ({ value, label: this.intl.t(`rentals.renters.id-types.${value}`) }));
    }

    get idNumberPlaceholder() {
        if (this.profile?.has_id_number) {
            return this.intl.t('rentals.renters.placeholders.id_number_stored');
        }

        return this.intl.t('rentals.renters.placeholders.id_number');
    }

    get canSeeDocuments() {
        return !this.profile?.isNew && this.profile?.can_view_documents === true;
    }

    get canUpload() {
        return this.args.storeDocumentFiles !== false && this.abilities.can('rentals view-documents rental-renter-profile');
    }

    @action setContact(contact) {
        this.selectedContact = contact ?? null;
        this.profile.contact_uuid = contact?.id ?? null;
    }

    @action setCountry(code) {
        this.profile.licence_country = code;
    }

    @action setDate(field, event) {
        this.profile[field] = event?.target?.value || null;
    }

    @action setVerified(verified) {
        this.profile.verified = verified;
    }

    @action setDocumentsCount(count) {
        this.profile.documents_count = count;
    }
}
