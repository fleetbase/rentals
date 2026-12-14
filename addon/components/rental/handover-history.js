import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';
import { formatSize } from './renter-documents';

const NAMESPACE = 'rentals/int/v1';

/** Signed links to photos and the agreement work for five minutes; reload a little before. */
export const LINK_LIFETIME_MS = 4 * 60 * 1000;

/**
 * What was recorded when the vehicle went out and came back: readings, checklist, damage,
 * photos, signatures, and the signed agreement. Files open through short-lived links, so
 * opening one after a while asks the server for fresh links first.
 */
export default class RentalHandoverHistoryComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;

    @tracked record = null;
    @tracked error = null;
    loadedAt = 0;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get rentalId() {
        return this.args.rental?.id;
    }

    get handovers() {
        return (this.record?.handovers ?? []).map((handover) => ({
            ...handover,
            title: this.intl.t(`rentals.handover.kinds.${handover.kind}`),
            checklistRows: Object.entries(handover.checklist ?? {}).map(([item, present]) => ({ item, present })),
        }));
    }

    get agreement() {
        const agreement = this.record?.agreement;

        return agreement ? { ...agreement, sizeText: formatSize(agreement.size) } : null;
    }

    @task *load() {
        if (!this.rentalId) {
            return;
        }

        try {
            this.record = yield this.fetch.get(`rentals/${this.rentalId}/handovers`, {}, { namespace: NAMESPACE });
            this.loadedAt = Date.now();
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? this.intl.t('rentals.handover.history.failed');
        }
    }

    /**
     * Open a stored file in a new tab. The tab opens inside the click, so the browser allows
     * it, and is pointed at the file once a fresh link is at hand.
     *
     * @param {Function} pick finds the file in the record, e.g. (record) => record.agreement
     */
    @task *open(pick) {
        const tab = window.open('', '_blank');

        try {
            if (Date.now() - this.loadedAt > LINK_LIFETIME_MS) {
                yield this.load.perform();
            }
            const url = pick(this.record)?.url;
            if (!url) {
                throw new Error(this.intl.t('rentals.handover.history.file-gone'));
            }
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

    openAgreement = () => this.open.perform((record) => record?.agreement);

    openPhoto = (photo) => this.open.perform((record) => findPhoto(record, photo.uuid));
}

/** A photo anywhere in the record: on a handover or on one of its damages. */
export function findPhoto(record, uuid) {
    for (const handover of record?.handovers ?? []) {
        const photos = [...(handover.photos ?? []), ...(handover.damages ?? []).flatMap((damage) => damage.photos ?? [])];
        const photo = photos.find((candidate) => candidate.uuid === uuid);
        if (photo) {
            return photo;
        }
    }

    return null;
}
