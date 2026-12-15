import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { debounce } from '@ember/runloop';
import { htmlSafe } from '@ember/template';
import { task } from 'ember-concurrency';
import { fleetResources, bookingEvents, rangeFromSelection, rangeFromEvent, findConflict, isValidRange, isRentable, fleetStatusWarning } from '../utils/calendar';
import { CALENDAR_VIEWS, DEFAULT_VIEW, VIEW_IDS, baseOptions, dayRange, fittedSlotWidth, periodLabel, statusLabel } from '../utils/calendar-views';
import { describeLength, rentalLength } from '../utils/rental-times';

/**
 * The availability calendar: one row per rental fleet vehicle, one bar per booking.
 *
 * Drag across a vehicle's row to choose a period: the side panel then offers to start a
 * rental for it or to block the vehicle. Drag or stretch a block to move or extend it, and
 * click it to change its times or reason, or remove it. A rental's bar follows the rental:
 * clicking it opens the rental.
 *
 * The server checks every change under the vehicle's lock; the same check runs here first
 * so a change that cannot succeed is refused at once.
 */
export default class CalendarController extends Controller {
    @service store;
    @service fetch;
    @service intl;
    @service notifications;
    @service abilities;
    @service hostRouter;

    queryParams = ['view'];
    @tracked view = DEFAULT_VIEW;

    /** Bookings in the visible period. */
    @tracked bookings = [];

    /** A period being chosen: { vehicle_uuid, starts_at, ends_at }. */
    @tracked draft = null;

    /** The block being looked at, and its times while they are changed. */
    @tracked selected = null;
    @tracked selectedRange = null;

    @tracked reason = '';

    /** The visible period, as the calendar gave it. */
    @tracked period = null;

    /** Bumped to rebuild the panel's time fields after they were set from outside. */
    @tracked panelKey = 0;

    calendar = null;
    resizeHandler = null;

    /** No toolbar of its own: the page header holds the controls. Kept as one object, see `calendarOptions`. */
    headerToolbar = baseOptions().headerToolbar;

    /**
     * The options for the period shown. The calendar re-applies every option whenever any
     * argument changes, and a new object resets its view: so each period's options are built
     * once and reused.
     */
    get calendarOptions() {
        return this.optionsByView[CALENDAR_VIEWS[this.view] ? this.view : DEFAULT_VIEW];
    }

    optionsByView = Object.fromEntries(VIEW_IDS.map((id) => [id, { ...baseOptions(), ...CALENDAR_VIEWS[id].options }]));

    get viewConfig() {
        return CALENDAR_VIEWS[this.view] ?? CALENDAR_VIEWS[DEFAULT_VIEW];
    }

    get calendarView() {
        return this.viewConfig.view;
    }

    get viewChoices() {
        return VIEW_IDS.map((id) => ({ id, label: this.intl.t(`rentals.calendar.views.${id}`), active: id === (CALENDAR_VIEWS[this.view] ? this.view : DEFAULT_VIEW) }));
    }

    get periodText() {
        return this.period ? periodLabel(this.period.currentStart ?? this.period.start, this.period.currentEnd ?? this.period.end, this.intl.primaryLocale) : '';
    }

    get vehicles() {
        return Array.from(this.model?.vehicles ?? []);
    }

    get bufferMinutes() {
        return Number(this.model?.settings?.turnaround_buffer_minutes) || 0;
    }

    get canBlock() {
        return this.abilities.can('rentals block rental-booking');
    }

    get canChange() {
        return this.abilities.can('rentals update rental-booking');
    }

    get canRent() {
        return this.abilities.can('rentals create rental');
    }

    get canSelect() {
        return this.canBlock || this.canRent;
    }

    /** How many vehicle rows there are, so each row keeps its height and the space left stays empty. */
    get calendarRowStyle() {
        return htmlSafe(`--rentals-calendar-rows: ${Math.max(1, this.vehicles.length)};`);
    }

    /** Why a vehicle cannot be rented (paused), or what to check first (its Fleet-Ops status). */
    vehicleNotice(rentalVehicle) {
        if (rentalVehicle?.active === false) {
            return this.intl.t('rentals.calendar.paused');
        }

        const status = fleetStatusWarning(rentalVehicle);

        return status ? this.intl.t('rentals.calendar.not-available', { status: statusLabel(status) }) : null;
    }

    get resources() {
        return fleetResources(this.vehicles);
    }

    /** The bars, plus a band marking the period chosen in the panel while it is open. */
    get events() {
        const events = bookingEvents(this.bookings, (booking) => this.labelFor(booking));
        const draft = this.draft;

        if (draft && isValidRange(draft)) {
            events.push({
                id: 'rentals-draft',
                resourceIds: [draft.vehicle_uuid],
                start: new Date(draft.starts_at),
                end: new Date(draft.ends_at),
                display: 'background',
                // The day-column views only draw all-day background events: there it marks the days.
                allDay: !this.viewConfig.slotsPerDay,
                classNames: ['rentals-draft'],
            });
        }

        return events;
    }

    get panelOpen() {
        return Boolean(this.draft || this.selected);
    }

    /** The panel's sheet title: a new period, or the block that is open. */
    get panelTitle() {
        return this.intl.t(this.draft ? 'rentals.calendar.panel.new-title' : 'rentals.calendar.panel.block-title');
    }

    /** The times the panel shows: the chosen period, or the block's (as being changed). */
    get panelRange() {
        return this.draft ?? this.selectedRange;
    }

    get panelLength() {
        const range = this.panelRange;
        return describeLength(this.intl, range ? rentalLength(range.starts_at, range.ends_at) : null);
    }

    /** The rental fleet vehicle the panel is about. */
    get panelVehicle() {
        const vehicleUuid = this.panelRange?.vehicle_uuid;

        return this.vehicles.find((vehicle) => vehicle.vehicle_uuid === vehicleUuid) ?? null;
    }

    get panelVehicleName() {
        const vehicle = this.panelVehicle?.vehicle;

        return vehicle?.display_name || vehicle?.plate_number || '';
    }

    /** What to know about the vehicle of a newly chosen period. Not shown for an existing block. */
    get panelWarning() {
        return this.draft ? this.vehicleNotice(this.panelVehicle) : null;
    }

    /** A rental can be started for the chosen period. */
    get canStartRental() {
        return this.canRent && Boolean(this.draft) && isRentable(this.panelVehicle) && isValidRange(this.draft);
    }

    /** What the panel's times clash with, if anything. */
    get panelConflict() {
        const range = this.panelRange;
        if (!range || !isValidRange(range)) {
            return null;
        }

        const conflict = findConflict(this.bookings, { ...range, id: this.selected?.id }, this.bufferMinutes);

        return conflict ? this.conflictMessage(conflict) : null;
    }

    get panelInvalid() {
        return !isValidRange(this.panelRange ?? {});
    }

    labelFor(booking) {
        if (booking.kind === 'block') {
            return booking.reason || this.intl.t('rentals.calendar.blocked');
        }

        const number = booking.rental?.number;
        const customer = booking.rental?.customer_name;
        if (number || customer) {
            return [number, customer].filter(Boolean).join(' · ');
        }

        return this.intl.t('rentals.calendar.rental');
    }

    conflictMessage(conflict) {
        return this.intl.t('rentals.calendar.conflict', { booking: this.labelFor(conflict) });
    }

    @action setCalendar(calendar) {
        this.calendar = calendar;
        this.fitSlots();

        if (!this.resizeHandler && typeof window !== 'undefined') {
            this.resizeHandler = () => debounce(this, this.fitSlots, 120);
            window.addEventListener('resize', this.resizeHandler);
        }
    }

    /** Stop listening for window resizes. Called by the route on exit. */
    teardown() {
        if (this.resizeHandler) {
            window.removeEventListener('resize', this.resizeHandler);
            this.resizeHandler = null;
        }
        this.calendar = null;
    }

    /** Stretch the week's time columns over the width the calendar has. */
    fitSlots() {
        const slotsPerDay = this.viewConfig.slotsPerDay;
        if (!this.calendar || !slotsPerDay || typeof document === 'undefined') {
            return;
        }

        const body = document.querySelector('[data-test-rentals-calendar-body]');
        if (!body?.clientWidth) {
            return;
        }

        this.calendar.setOption?.('slotWidth', fittedSlotWidth(body.clientWidth, 7, slotsPerDay));
    }

    @action renderResourceLabel({ resource }) {
        const props = resource.extendedProps ?? {};
        const wrapper = document.createElement('div');
        wrapper.className = `rentals-calendar-vehicle${props.paused ? ' is-unrentable' : ''}`;

        const name = document.createElement('span');
        name.className = 'rentals-calendar-vehicle-name';
        name.textContent = resource.title ?? '';
        name.title = resource.title ?? '';
        wrapper.appendChild(name);

        const details = [props.plate, props.class].filter(Boolean);
        if (details.length) {
            const detail = document.createElement('span');
            detail.className = 'rentals-calendar-vehicle-meta';
            detail.textContent = details.join(' · ');
            wrapper.appendChild(detail);
        }

        if (props.paused || props.statusWarning) {
            const flag = document.createElement('span');
            flag.className = 'rentals-calendar-vehicle-flag';
            flag.textContent = props.paused ? this.intl.t('rentals.calendar.paused-short') : this.intl.t('rentals.calendar.unavailable-short', { status: statusLabel(props.statusWarning) });
            flag.title = this.vehicleNotice({ active: !props.paused, vehicle: { status: props.statusWarning } });
            wrapper.appendChild(flag);
        }

        return { domNodes: [wrapper] };
    }

    /** A bar shows its rental number and customer, or the block's reason, with its times. */
    @action renderEvent({ event, timeText }) {
        if (event.display === 'background') {
            return { domNodes: [] };
        }

        // Day columns show the days a bar covers; the week view shows its times.
        const when = this.viewConfig.slotsPerDay ? timeText : dayRange(event.start, event.end, this.intl.primaryLocale) || timeText;
        const props = event.extendedProps ?? {};
        const wrapper = document.createElement('div');
        wrapper.className = 'rentals-calendar-bar';

        const title = document.createElement('span');
        title.className = 'rentals-calendar-bar-title';
        title.textContent = event.title ?? '';
        wrapper.appendChild(title);

        if (when) {
            const time = document.createElement('span');
            time.className = 'rentals-calendar-bar-time';
            time.textContent = when;
            wrapper.appendChild(time);
        }

        wrapper.title = [props.kind === 'block' ? this.intl.t('rentals.calendar.blocked') : this.intl.t('rentals.calendar.rental'), event.title, when].filter(Boolean).join(' — ');

        return { domNodes: [wrapper] };
    }

    /** The calendar moved to another period: load its bookings. */
    @action changePeriod(info) {
        const { start, end, view } = info ?? {};
        const current = this.period;
        if (current && current.start?.getTime?.() === start?.getTime?.() && current.end?.getTime?.() === end?.getTime?.()) {
            return;
        }

        this.period = { start, end, currentStart: view?.currentStart ?? start, currentEnd: view?.currentEnd ?? end };
        this.fitSlots();
        this.loadBookings.perform();
    }

    @action previous() {
        this.calendar?.prev?.();
    }

    @action next() {
        this.calendar?.next?.();
    }

    @action today() {
        this.calendar?.setOption?.('date', new Date());
    }

    /** Switch the period shown. The calendar follows its `@view` and `@options`. */
    @action showView(id) {
        if (CALENDAR_VIEWS[id]) {
            this.view = id;
        }
    }

    @task({ restartable: true }) *loadBookings() {
        if (!this.period) {
            return;
        }

        try {
            const bookings = yield this.store.query('rental-booking', { from: this.period.start.toISOString(), to: this.period.end.toISOString(), limit: -1 });
            this.bookings = Array.from(bookings);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** A period was dragged out on a row: offer to rent or block it. */
    @action selectRange(info) {
        const range = rangeFromSelection(info);
        this.calendar?.unselect?.();

        if (!isValidRange(range) || !this.canSelect) {
            return;
        }

        const conflict = findConflict(this.bookings, range, this.bufferMinutes);
        if (conflict) {
            this.notifications.warning(this.conflictMessage(conflict));
            return;
        }

        this.selected = null;
        this.selectedRange = null;
        this.reason = '';
        this.draft = range;
        this.panelKey++;
    }

    /** A block opens in the panel; a rental's bar opens the rental. */
    @action openBooking({ event }) {
        const booking = this.bookings.find((candidate) => candidate.id === event?.id);
        if (!booking) {
            return;
        }

        if (!booking.isBlock) {
            const rentalId = booking.rental?.id ?? booking.rental_uuid;
            if (rentalId && this.abilities.can('rentals view rental')) {
                this.hostRouter.transitionTo('console.rentals.rentals.index.details', rentalId);
            }
            return;
        }

        this.draft = null;
        this.selected = booking;
        this.selectedRange = { vehicle_uuid: booking.vehicle_uuid, starts_at: booking.starts_at, ends_at: booking.ends_at };
        this.reason = booking.reason ?? '';
        this.panelKey++;
    }

    @action closePanel() {
        this.draft = null;
        this.selected = null;
        this.selectedRange = null;
        this.reason = '';
    }

    @action setReason(event) {
        this.reason = event?.target?.value ?? '';
    }

    /** One of the panel's times was changed. */
    @action setPanelTime(field, date) {
        if (this.draft) {
            this.draft = { ...this.draft, [field]: date };
        } else if (this.selectedRange) {
            this.selectedRange = { ...this.selectedRange, [field]: date };
        }
    }

    @action newRental() {
        return this.hostRouter.transitionTo('console.rentals.rentals.index.new');
    }

    @action addVehicle() {
        return this.hostRouter.transitionTo('console.rentals.fleet.index.new');
    }

    /** Open the new-rental form for the chosen vehicle and period. */
    @action startRental() {
        const draft = this.draft;
        if (!this.canStartRental) {
            return;
        }

        this.closePanel();
        return this.hostRouter.transitionTo('console.rentals.rentals.index.new', {
            queryParams: { for_vehicle: draft.vehicle_uuid, pickup_at: new Date(draft.starts_at).toISOString(), return_at: new Date(draft.ends_at).toISOString() },
        });
    }

    @task *placeBlock() {
        const draft = this.draft;
        if (!draft || !isValidRange(draft)) {
            return;
        }

        try {
            const booking = yield this.fetch.post(
                'rental-bookings/block',
                { rental_booking: { vehicle_uuid: draft.vehicle_uuid, starts_at: draft.starts_at.toISOString(), ends_at: draft.ends_at.toISOString(), reason: this.reason || null } },
                { namespace: 'rentals/int/v1', normalizeToEmberData: true, normalizeModelType: 'rental_booking' }
            );
            this.bookings = [...this.bookings, booking];
            this.closePanel();
            this.notifications.success(this.intl.t('rentals.calendar.blocked-success'));
        } catch (error) {
            this.notifications.serverError(error);
            yield this.loadBookings.perform();
        }
    }

    /** A block was dragged or stretched. Rentals cannot be: the calendar does not let them move. */
    @action moveBooking(info) {
        const range = rangeFromEvent(info);
        const booking = this.bookings.find((candidate) => candidate.id === range.id);

        if (!booking?.isBlock || !this.canChange || !isValidRange(range)) {
            info?.revert?.();
            return;
        }

        const conflict = findConflict(this.bookings, range, this.bufferMinutes);
        if (conflict) {
            this.notifications.warning(this.conflictMessage(conflict));
            info?.revert?.();
            return;
        }

        return this.saveMove.perform(booking, range, info);
    }

    @task *saveMove(booking, range, info) {
        booking.setProperties({ vehicle_uuid: range.vehicle_uuid, starts_at: range.starts_at, ends_at: range.ends_at });

        try {
            yield booking.save();
        } catch (error) {
            booking.rollbackAttributes();
            info?.revert?.();
            this.notifications.serverError(error);
            yield this.loadBookings.perform();
        }
    }

    /** Save the open block's reason and times. */
    @task *saveBlock() {
        const booking = this.selected;
        const range = this.selectedRange;
        if (!booking || !range || !isValidRange(range)) {
            return;
        }

        booking.setProperties({ reason: this.reason || null, starts_at: range.starts_at, ends_at: range.ends_at });

        try {
            yield booking.save();
            this.closePanel();
            this.notifications.success(this.intl.t('rentals.calendar.saved-success'));
        } catch (error) {
            booking.rollbackAttributes();
            this.notifications.serverError(error);
        }
    }

    @task *removeBlock() {
        const booking = this.selected;
        if (!booking) {
            return;
        }

        try {
            yield booking.destroyRecord();
            this.bookings = this.bookings.filter((candidate) => candidate !== booking);
            this.closePanel();
            this.notifications.success(this.intl.t('rentals.calendar.removed-success'));
        } catch (error) {
            booking.rollbackAttributes();
            this.notifications.serverError(error);
        }
    }
}
