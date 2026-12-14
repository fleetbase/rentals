import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import uploadDocument from '../../utils/upload-document';

const NAMESPACE = 'rentals/int/v1';

export const DOCUMENT_LABELS = ['licence_front', 'licence_back', 'id_document', 'other'];
export const ACCEPT = '.jpg,.jpeg,.png,.webp,.heic,.pdf,image/jpeg,image/png,image/webp,image/heic,application/pdf';
export const MAX_BYTES = 10 * 1024 * 1024;

/**
 * The licence and ID scans of a renter. Scans are stored privately: opening one asks the
 * server for a link that works for a few minutes, and every opening is logged on the
 * profile. Only people with the "view documents" permission see this section at all.
 */
export default class RentalRenterDocumentsComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;
    @service modalsManager;

    @tracked documents = [];
    @tracked label = 'licence_front';
    @tracked error = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get profileId() {
        return this.args.profile?.id;
    }

    get labels() {
        return DOCUMENT_LABELS.map((value) => ({ value, label: this.intl.t(`rentals.renters.documents.labels.${value}`) }));
    }

    get accept() {
        return ACCEPT;
    }

    get rows() {
        return this.documents.map((document) => ({
            ...document,
            labelText: document.label ? this.intl.t(`rentals.renters.documents.labels.${document.label}`) : this.intl.t('rentals.renters.documents.labels.other'),
            sizeText: formatSize(document.size),
            icon: document.content_type === 'application/pdf' ? 'file-pdf' : 'file-image',
        }));
    }

    @task *load() {
        if (!this.profileId) {
            return;
        }

        try {
            const response = yield this.fetch.get(`renter-profiles/${this.profileId}/documents`, {}, { namespace: NAMESPACE });
            this.documents = response?.documents ?? [];
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? this.intl.t('rentals.renters.documents.load-failed');
        }
    }

    @action setLabel(value) {
        this.label = value;
    }

    @action choose(event) {
        const input = event.target;
        const file = input.files?.[0];
        input.value = '';

        if (!file) {
            return;
        }

        if (file.size > MAX_BYTES) {
            this.notifications.warning(this.intl.t('rentals.renters.documents.too-big'));
            return;
        }

        return this.upload.perform(file);
    }

    @task *upload(file) {
        try {
            const document = yield uploadDocument(this.fetch, this.profileId, file, this.label);
            this.documents = [document, ...this.documents];
            this.notifications.success(this.intl.t('rentals.renters.documents.uploaded'));
            this.args.onChange?.(this.documents.length);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * Open a scan in a new tab. The tab is opened at once, inside the click, so the browser
     * does not block it, and pointed at the short-lived link when it arrives.
     */
    @task *view(document) {
        const tab = window.open('', '_blank');

        try {
            const { url } = yield this.fetch.get(`renter-profiles/${this.profileId}/documents/${document.uuid}`, {}, { namespace: NAMESPACE });
            if (tab) {
                tab.opener = null;
                tab.location.href = url;
            } else {
                window.location.assign(url);
            }
        } catch (error) {
            tab?.close();
            this.notifications.serverError(error);
        }
    }

    @action remove(document) {
        return this.modalsManager.confirm({
            title: this.intl.t('rentals.renters.documents.delete-title'),
            body: this.intl.t('rentals.renters.documents.delete-body', { name: document.name ?? '' }),
            acceptButtonText: this.intl.t('rentals.renters.documents.delete'),
            acceptButtonType: 'danger',
            acceptButtonIcon: 'trash',
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await this.fetch.delete(`renter-profiles/${this.profileId}/documents/${document.uuid}`, {}, { namespace: NAMESPACE });
                    this.documents = this.documents.filter((candidate) => candidate.uuid !== document.uuid);
                    this.args.onChange?.(this.documents.length);
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }
}

/** A file size people can read, e.g. "1.2 MB". */
export function formatSize(bytes) {
    const size = Number(bytes) || 0;
    if (size < 1024) {
        return `${size} B`;
    }
    if (size < 1024 * 1024) {
        return `${Math.round(size / 1024)} KB`;
    }

    return `${(size / (1024 * 1024)).toFixed(1)} MB`;
}
