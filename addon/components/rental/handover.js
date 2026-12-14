import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task, timeout } from 'ember-concurrency';
import { postFile } from '../../utils/upload-document';
import { FUEL_EIGHTHS, SEVERITIES } from '../../utils/handover-draft';

const NAMESPACE = 'rentals/int/v1';
export const PHOTO_ACCEPT = 'image/jpeg,image/png,image/webp,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.heic,.heif';
export const MAX_PHOTO_BYTES = 15 * 1024 * 1024;

/**
 * The check-out or check-in form: readings, checklist, photos, damage and signatures. It
 * edits a HandoverDraft; the panel around it sends the draft. At check-in it also shows
 * the charges the return adds, worked out by the server as the readings are entered.
 */
export default class RentalHandoverComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;

    @tracked preview = null;
    @tracked previewError = null;

    constructor() {
        super(...arguments);
        if (!this.isCheckOut) {
            this.refreshPreview.perform();
        }
    }

    get draft() {
        return this.args.draft;
    }

    get rental() {
        return this.args.rental;
    }

    get isCheckOut() {
        return this.draft?.isCheckOut;
    }

    get photoAccept() {
        return PHOTO_ACCEPT;
    }

    get fuelChoices() {
        return FUEL_EIGHTHS.map((eighths) => ({
            value: eighths,
            label: fuelLabel(this.intl, eighths, true),
            title: fuelLabel(this.intl, eighths),
            active: this.draft.fuel_eighths === eighths,
        }));
    }

    get severities() {
        return SEVERITIES.map((value) => ({ value, label: this.intl.t(`rentals.handover.severity.${value}`) }));
    }

    get checklist() {
        return this.draft.checklistItems.map((item) => ({ item, checked: Boolean(this.draft.checklist[item]) }));
    }

    /** The check-out readings a check-in is compared with. */
    get checkOut() {
        return this.args.checkOut ?? null;
    }

    get knownDamage() {
        return this.args.knownDamage ?? [];
    }

    get renter() {
        return this.rental?.renter ?? null;
    }

    get missingText() {
        return this.draft.missing.map((key) => this.intl.t(`rentals.handover.missing.${key}`, { reading: formatNumber(this.draft.minOdometer) }));
    }

    get terms() {
        const terms = this.args.settings?.agreement_terms;

        return typeof terms === 'string' && terms.trim() ? terms.trim() : null;
    }

    /** What the return adds, tax included. */
    get previewTotal() {
        return (this.preview?.subtotal ?? 0) + (this.preview?.tax ?? 0);
    }

    get agreementOff() {
        return Boolean(this.args.settings?.external_contract_mode);
    }

    @action setOdometer(event) {
        const value = event.target.value.replace(/[^\d]/g, '');
        this.draft.odometer = value === '' ? null : Number(value);
        this.refreshPreview.perform();
    }

    @action setFuel(eighths) {
        this.draft.fuel_eighths = eighths;
        this.refreshPreview.perform();
    }

    @action setChecklist(item, event) {
        this.draft.setChecklist(item, event.target.checked);
    }

    @action setText(key, event) {
        this.draft[key] = event.target.value;
    }

    @action setLicenceChecked(event) {
        this.draft.licence_checked = event.target.checked;
    }

    @action setSignature(key, dataUrl) {
        this.draft[key] = dataUrl || null;
    }

    @action addDamage() {
        this.draft.addDamage();
    }

    @action removeDamage(damage) {
        this.deletePhotos(damage.photos);
        this.draft.removeDamage(damage);
        this.refreshPreview.perform();
    }

    @action setDamage(damage, key, event) {
        damage[key] = event.target.value;
        if (key === 'area') {
            this.refreshPreview.perform();
        }
    }

    @action setSeverity(damage, value) {
        damage.severity = value;
    }

    @action setDamageCost(damage, amount) {
        damage.estimated_cost = Number(amount) > 0 ? Number(amount) : null;
        if (damage.estimated_cost && !damage.chargeable) {
            damage.chargeable = true;
        }
        this.refreshPreview.perform();
    }

    @action setChargeable(damage, event) {
        damage.chargeable = event.target.checked;
        this.refreshPreview.perform();
    }

    /** Photos chosen for the handover, or for one damage when `damage` is given. */
    @action choosePhotos(damage, event) {
        const input = event.target;
        const files = Array.from(input.files ?? []);
        input.value = '';

        const tooBig = files.filter((file) => file.size > MAX_PHOTO_BYTES);
        if (tooBig.length) {
            this.notifications.warning(this.intl.t('rentals.handover.photos.too-big', { count: tooBig.length }));
        }

        const accepted = files.filter((file) => file.size <= MAX_PHOTO_BYTES);
        if (accepted.length) {
            return this.uploadPhotos.perform(accepted, damage);
        }
    }

    @task({ enqueue: true }) *uploadPhotos(files, damage = null) {
        for (const file of files) {
            try {
                const { photo } = yield postFile(this.fetch, `rentals/${this.rental.id}/photos`, file);
                if (damage) {
                    damage.photos = [...damage.photos, photo];
                } else {
                    this.draft.photos = [...this.draft.photos, photo];
                }
            } catch (error) {
                this.notifications.serverError(error);
            }
        }
    }

    @action removePhoto(photo, damage = null) {
        if (damage) {
            damage.photos = damage.photos.filter((candidate) => candidate.uuid !== photo.uuid);
        } else {
            this.draft.photos = this.draft.photos.filter((candidate) => candidate.uuid !== photo.uuid);
        }
        this.deletePhotos([photo]);
    }

    /** Photos not kept are deleted on the server too; failures leave them for the clean-up. */
    deletePhotos(photos) {
        for (const photo of photos) {
            this.fetch.delete(`rentals/${this.rental.id}/photos/${photo.uuid}`, {}, { namespace: NAMESPACE }).catch(() => {});
        }
    }

    /** At check-in, ask the server what the return adds, once the readings settle. */
    @task({ restartable: true }) *refreshPreview() {
        if (this.isCheckOut) {
            return;
        }

        if (this.draft.odometer === null || this.draft.fuel_eighths === null || this.draft.odometerBelow) {
            this.preview = null;
            this.previewError = null;
            return;
        }

        yield timeout(350);

        try {
            this.preview = yield this.fetch.post(`rentals/${this.rental.id}/check-in/preview`, this.draft.previewPayload(), { namespace: NAMESPACE });
            this.previewError = null;
        } catch (error) {
            this.preview = null;
            this.previewError = error?.message ?? this.intl.t('rentals.handover.charges.failed');
        }
    }
}

/** "Full", "Empty" or "3/8", short for the gauge buttons. */
export function fuelLabel(intl, eighths, short = false) {
    if (eighths === null || eighths === undefined) {
        return '—';
    }
    if (eighths === 0) {
        return intl.t(short ? 'rentals.handover.fuel.empty-short' : 'rentals.handover.fuel.empty');
    }
    if (eighths === 8) {
        return intl.t(short ? 'rentals.handover.fuel.full-short' : 'rentals.handover.fuel.full');
    }

    return `${eighths}/8`;
}

export function formatNumber(value) {
    return value === null || value === undefined ? '' : Number(value).toLocaleString();
}
