import { tracked } from '@glimmer/tracking';

/** Fuel is read in eighths of a tank, as on most gauges: 0 is empty, 8 is full. */
export const FUEL_EIGHTHS = [0, 1, 2, 3, 4, 5, 6, 7, 8];
export const SEVERITIES = ['minor', 'moderate', 'major'];

let nextKey = 1;

/** One damage found during a handover. */
export class DamageDraft {
    key = `damage-${nextKey++}`;
    @tracked area = '';
    @tracked description = '';
    @tracked severity = 'minor';
    @tracked estimated_cost = null;
    @tracked chargeable = false;
    @tracked photos = [];

    get isBlank() {
        return !this.area.trim() && !this.description.trim() && !this.photos.length && !this.estimated_cost;
    }

    toJSON() {
        return {
            area: this.area.trim(),
            description: this.description.trim() || null,
            severity: this.severity,
            estimated_cost: this.estimated_cost || null,
            chargeable: Boolean(this.chargeable && this.estimated_cost),
            photo_uuids: this.photos.map((photo) => photo.uuid),
        };
    }
}

/**
 * What is filled in at a check-out or a check-in, before it is sent. The form edits it and
 * says what is still missing; the server checks it all again.
 */
export default class HandoverDraft {
    @tracked odometer = null;
    @tracked fuel_eighths = null;
    @tracked checklist = {};
    @tracked notes = '';
    @tracked photos = [];
    @tracked damages = [];
    @tracked licence_checked = false;
    @tracked signer_name = '';
    @tracked customer_signature = null;
    @tracked staff_signature = null;

    /**
     * @param {String} kind check-out or check-in
     * @param {Object} [options]
     * @param {String[]} [options.checklistItems] the configured checklist
     * @param {String} [options.signerName] who signs for the customer
     * @param {Number} [options.minOdometer] the reading at check-out, which a check-in cannot be below
     * @param {Boolean} [options.hasRenter] whether the rental has a renter (check-out needs one)
     * @param {Boolean} [options.licenceRunsOut] whether the renter's licence runs out before the return
     */
    constructor(kind, { checklistItems = [], signerName = '', minOdometer = null, hasRenter = true, licenceRunsOut = false } = {}) {
        this.kind = kind;
        this.checklistItems = checklistItems;
        this.minOdometer = minOdometer;
        this.hasRenter = hasRenter;
        this.licenceRunsOut = licenceRunsOut;
        this.signer_name = signerName ?? '';
        this.checklist = Object.fromEntries(checklistItems.map((item) => [item, kind === 'check-out']));
    }

    get isCheckOut() {
        return this.kind === 'check-out';
    }

    get odometerBelow() {
        return this.minOdometer !== null && this.odometer !== null && this.odometer < this.minOdometer;
    }

    /** What still has to be done before it can be sent, as translation keys. */
    get missing() {
        const missing = [];
        if (this.isCheckOut && !this.hasRenter) {
            missing.push('renter');
        } else if (this.isCheckOut && this.licenceRunsOut) {
            missing.push('licence-runs-out');
        }
        if (this.odometer === null) {
            missing.push('odometer');
        } else if (this.odometerBelow) {
            missing.push('odometer-below');
        }
        if (this.fuel_eighths === null) {
            missing.push('fuel');
        }
        if (this.damages.some((damage) => !damage.isBlank && !damage.area.trim())) {
            missing.push('damage-area');
        }
        if (this.isCheckOut) {
            if (!this.licence_checked) {
                missing.push('licence');
            }
            if (!this.signer_name.trim()) {
                missing.push('signer');
            }
            if (!this.customer_signature) {
                missing.push('customer-signature');
            }
            if (!this.staff_signature) {
                missing.push('staff-signature');
            }
        } else if (this.customer_signature && !this.signer_name.trim()) {
            missing.push('signer');
        }

        return missing;
    }

    get isReady() {
        return this.missing.length === 0;
    }

    setChecklist(item, value) {
        this.checklist = { ...this.checklist, [item]: Boolean(value) };
    }

    addDamage() {
        const damage = new DamageDraft();
        this.damages = [...this.damages, damage];

        return damage;
    }

    removeDamage(damage) {
        this.damages = this.damages.filter((candidate) => candidate !== damage);
    }

    /** Every photo taken so far, on the handover and on its damages. */
    get allPhotos() {
        return [...this.photos, ...this.damages.flatMap((damage) => damage.photos)];
    }

    /** The damages worth sending: rows left empty are dropped. */
    get filledDamages() {
        return this.damages.filter((damage) => !damage.isBlank);
    }

    /** The body for the check-in preview: only what changes the charges. */
    previewPayload() {
        return {
            odometer: this.odometer,
            fuel_eighths: this.fuel_eighths,
            damages: this.filledDamages.filter((damage) => damage.area.trim()).map((damage) => damage.toJSON()),
        };
    }

    payload() {
        const body = {
            odometer: this.odometer,
            fuel_eighths: this.fuel_eighths,
            checklist: this.checklist,
            notes: this.notes.trim() || null,
            photo_uuids: this.photos.map((photo) => photo.uuid),
            damages: this.filledDamages.map((damage) => damage.toJSON()),
            signer_name: this.signer_name.trim() || null,
            customer_signature: this.customer_signature,
            staff_signature: this.staff_signature,
        };

        if (this.isCheckOut) {
            body.licence_checked = this.licence_checked;
        }

        return body;
    }
}
