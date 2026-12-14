import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task, timeout } from 'ember-concurrency';
import { fleetStatusWarning } from '../../utils/calendar';
import { statusLabel } from '../../utils/calendar-views';
import defaultCurrency from '../../utils/default-currency';
import { QUICK_DURATIONS, addHours, describeLength, isValidPeriod, matchingDuration, rentalLength } from '../../utils/rental-times';

const NAMESPACE = 'rentals/int/v1';

/** How long to wait after a change before asking the server again. */
export const REFRESH_DELAY = 300;

/**
 * The fields of a quote: who rents, when, which vehicle, at which plan, and the price.
 *
 * Choosing the dates lists the rental fleet with what is free in that period; choosing a
 * vehicle prices the rental live with the server's own calculator. A quote holds nothing:
 * the vehicle is only booked when the quote is confirmed.
 *
 * A reserved rental can still move to other dates or another vehicle, but keeps the rates
 * it was confirmed at, so its rate plan cannot be changed here.
 */
export default class RentalRentalFormComponent extends Component {
    @service fetch;
    @service store;
    @service intl;
    @service currentUser;

    /** The rental fleet for the chosen dates, with `available` and `conflict` per vehicle. */
    @tracked fleet = [];
    @tracked fleetError = null;

    /** The live price: { lines, subtotal, tax, total, deposit, currency }. */
    @tracked price = null;
    @tracked priceError = null;

    @tracked ratePlans = [];
    @tracked selectedCustomer = null;
    @tracked selectedRenter = null;

    /** The chosen pick-up and return places, by field. */
    @tracked places = {};

    /** Bumped to rebuild a date field after its value was set from outside it. */
    @tracked pickupKey = 0;
    @tracked returnKey = 0;

    /** The deposit field is rebuilt when the plan's deposit changes, until someone edits it. */
    @tracked depositKey = 'plan';
    depositEdited = false;

    renterChosen = false;
    ratePlanChosen = false;

    constructor() {
        super(...arguments);

        const rental = this.args.resource;
        this.selectedCustomer = rental?.customer ? { ...rental.customer, customer_type: rental.customer_type } : null;
        this.selectedRenter = rental?.renter ?? null;
        this.renterChosen = Boolean(rental?.renter_profile_uuid);
        this.depositEdited = Boolean(rental?.meta?.deposit_set);
        this.depositKey = this.depositEdited ? 'set' : 'plan';

        this.loadRatePlans.perform();
        this.loadPlaces.perform();
        this.refresh(0);
    }

    get rental() {
        return this.args.resource;
    }

    /** A reserved rental keeps its confirmed rates. */
    get ratesLocked() {
        return this.rental?.isReserved === true;
    }

    get hasPeriod() {
        return isValidPeriod(this.rental?.pickup_at, this.rental?.return_due_at);
    }

    get length() {
        return rentalLength(this.rental?.pickup_at, this.rental?.return_due_at);
    }

    get lengthText() {
        return describeLength(this.intl, this.length);
    }

    get durations() {
        const active = matchingDuration(this.rental?.pickup_at, this.rental?.return_due_at);

        return QUICK_DURATIONS.map((duration) => ({ ...duration, label: this.intl.t(`rentals.form.durations.${duration.id}`), active: duration.id === active }));
    }

    /** The chosen vehicle's row in the fleet list. */
    get chosenVehicle() {
        return this.fleet.find((row) => row.vehicle_uuid === this.rental?.vehicle_uuid) ?? null;
    }

    /** The chosen vehicle is taken in the new period: say so before it is saved. */
    get chosenVehicleWarning() {
        const row = this.chosenVehicle;
        if (!row) {
            return null;
        }

        if (row.available) {
            const status = fleetStatusWarning(row);

            return status ? this.intl.t('rentals.form.vehicle-status', { status: statusLabel(status) }) : null;
        }

        return row.conflict ? this.intl.t('rentals.form.vehicle-taken', { conflict: row.conflict }) : this.intl.t('rentals.form.vehicle-paused');
    }

    get vehicleRows() {
        return this.fleet.map((row) => ({
            ...row,
            name: row.vehicle?.display_name || row.vehicle?.plate_number || this.intl.t('rentals.fleet.vehicle-removed'),
            plate: row.vehicle?.plate_number ?? null,
            planName: row.rate_plan?.name ?? null,
            selected: row.vehicle_uuid === this.rental?.vehicle_uuid,
            reason: row.available ? null : row.conflict ? this.intl.t('rentals.form.booked', { conflict: row.conflict }) : this.intl.t('rentals.fleet.paused'),
            statusNote: row.available && fleetStatusWarning(row) ? this.intl.t('rentals.form.fleet-status', { status: statusLabel(fleetStatusWarning(row)) }) : null,
        }));
    }

    get availableCount() {
        return this.fleet.filter((row) => row.available).length;
    }

    /** The plan the vehicle brings, shown when none is chosen. */
    get ratePlanPlaceholder() {
        const planName = this.chosenVehicle?.rate_plan?.name;

        return planName ? this.intl.t('rentals.form.vehicle-plan', { name: planName }) : this.intl.t('rentals.form.choose-plan');
    }

    get selectedRatePlan() {
        if (!this.ratePlanChosen && !this.ratesLocked) {
            return null;
        }

        return this.ratePlans.find((plan) => plan.id === this.rental?.rate_plan_uuid) ?? null;
    }

    /** The price's currency, else the chosen plan's or the vehicle's plan's, else the organisation's. */
    get currency() {
        return this.price?.currency ?? this.rental?.currency ?? this.selectedRatePlan?.currency ?? this.chosenVehicle?.rate_plan?.currency ?? defaultCurrency(this.currentUser);
    }

    /** What the deposit field starts from: the amount set by hand, or the plan's. */
    get depositStart() {
        if (this.depositEdited) {
            return this.rental?.deposit_amount ?? 0;
        }

        return this.price?.deposit ?? this.rental?.deposit_amount ?? 0;
    }

    /** Ask the server again for the free vehicles and the price, after a short pause. */
    refresh(delay = REFRESH_DELAY) {
        this.loadFleet.perform(delay);
        this.loadPrice.perform(delay);
    }

    @task *loadRatePlans() {
        try {
            const plans = yield this.store.query('rental-rate-plan', { limit: -1, sort: 'name' });
            this.ratePlans = Array.from(plans).filter((plan) => plan.status !== 'inactive' || plan.id === this.rental?.rate_plan_uuid);
        } catch {
            this.ratePlans = [];
        }
    }

    /** The places a saved rental names, so their fields show them. */
    @task *loadPlaces() {
        const places = {};

        for (const field of ['pickup_place_uuid', 'return_place_uuid']) {
            const uuid = this.rental?.[field];
            if (!uuid) {
                continue;
            }

            try {
                places[field] = yield this.store.findRecord('place', uuid);
            } catch {
                places[field] = null;
            }
        }

        this.places = places;
    }

    @task({ restartable: true }) *loadFleet(delay = REFRESH_DELAY) {
        if (!this.hasPeriod) {
            this.fleet = [];
            this.fleetError = null;
            return;
        }

        yield timeout(delay);

        const query = { starts_at: new Date(this.rental.pickup_at).toISOString(), ends_at: new Date(this.rental.return_due_at).toISOString() };
        if (!this.rental.isNew && this.rental.id) {
            query.except_rental = this.rental.id;
        }

        try {
            const response = yield this.fetch.get('rental-vehicles/available', query, { namespace: NAMESPACE });
            this.fleet = response?.rental_vehicles ?? [];
            this.fleetError = null;
        } catch (error) {
            this.fleet = [];
            this.fleetError = errorMessage(error, this.intl.t('rentals.form.fleet-failed'));
        }
    }

    @task({ restartable: true }) *loadPrice(delay = REFRESH_DELAY) {
        if (!this.hasPeriod || !this.rental?.vehicle_uuid) {
            this.price = null;
            this.priceError = null;
            return;
        }

        yield timeout(delay);

        const body = {
            vehicle_uuid: this.rental.vehicle_uuid,
            pickup_at: new Date(this.rental.pickup_at).toISOString(),
            return_due_at: new Date(this.rental.return_due_at).toISOString(),
        };
        if (this.rental.rate_plan_uuid) {
            body.rate_plan_uuid = this.rental.rate_plan_uuid;
        }

        try {
            const response = yield this.fetch.post('rentals/price', { rental: body }, { namespace: NAMESPACE });
            this.price = response?.price ?? null;
            this.priceError = null;
            if (!this.depositEdited) {
                this.depositKey = `plan-${this.price?.deposit ?? 0}-${this.price?.currency ?? ''}`;
            }
        } catch (error) {
            this.price = null;
            this.priceError = errorMessage(error, this.intl.t('rentals.form.price-failed'));
        }
    }

    @action setCustomer(customer) {
        this.selectedCustomer = customer ?? null;
        this.rental.customer_uuid = customer?.id ?? customer?.uuid ?? null;
        this.rental.customer_type = customer?.customer_type ?? null;

        // A renter picked for the last customer belongs to them: the server picks the new
        // customer's own profile when none is chosen.
        if (!this.renterChosen) {
            this.selectedRenter = null;
            this.rental.renter_profile_uuid = null;
        }
    }

    @action setRenter(profile) {
        this.selectedRenter = profile ?? null;
        this.rental.renter_profile_uuid = profile?.id ?? null;
        this.renterChosen = Boolean(profile);
    }

    /** A new pick-up keeps the rental's length. */
    @action setPickup(date) {
        const length = this.hasPeriod ? new Date(this.rental.return_due_at) - new Date(this.rental.pickup_at) : null;

        this.rental.pickup_at = date;
        if (length !== null) {
            this.rental.return_due_at = new Date(date.getTime() + length);
            this.returnKey++;
        }

        this.refresh();
    }

    @action setReturn(date) {
        this.rental.return_due_at = date;
        this.refresh();
    }

    @action applyDuration(duration) {
        if (!this.rental.pickup_at) {
            return;
        }

        this.rental.return_due_at = addHours(this.rental.pickup_at, duration.hours);
        this.returnKey++;
        this.refresh(0);
    }

    @action selectVehicle(row) {
        if (!row?.available) {
            return;
        }

        this.rental.vehicle_uuid = row.vehicle_uuid;
        if (!this.ratesLocked && !this.ratePlanChosen) {
            this.rental.rate_plan_uuid = null;
        }

        this.loadPrice.perform(0);
    }

    @action setRatePlan(plan) {
        this.rental.rate_plan_uuid = plan?.id ?? null;
        this.ratePlanChosen = Boolean(plan);
        this.loadPrice.perform(0);
    }

    @action setDeposit(amount) {
        if (!this.depositEdited) {
            this.depositEdited = true;
        }

        this.rental.deposit_amount = amount;
    }

    @action setPlace(field, place) {
        this.rental[field] = place?.id ?? null;
        this.places = { ...this.places, [field]: place ?? null };
    }
}

/** The first message the server gave, or a fallback. */
export function errorMessage(error, fallback) {
    const errors = error?.errors ?? error?.payload?.errors;
    if (Array.isArray(errors) && errors.length) {
        const first = errors[0];
        return typeof first === 'string' ? first : (first?.detail ?? first?.message ?? fallback);
    }

    return error?.message || fallback;
}
