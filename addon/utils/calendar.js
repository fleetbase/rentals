/**
 * Mapping between rental bookings and the availability calendar (ember-ui's <EventCalendar>).
 *
 * A booking here is a rental-booking record or a plain object with the same fields:
 * { id, vehicle_uuid, starts_at, ends_at, kind, status, reason }. Times are Dates or ISO
 * strings. A booking occupies [starts_at, ends_at): one that ends at 10:00 does not clash
 * with one that starts at 10:00.
 *
 * The server decides availability (it holds the lock). `findConflict` is the same rule run
 * in the browser so a drag that cannot succeed is refused at once.
 */

const MINUTE = 60 * 1000;

const time = (value) => (value instanceof Date ? value : new Date(value)).getTime();

/**
 * A calendar row for each vehicle in the rental fleet, keyed by its Fleet-Ops vehicle.
 *
 * @param {Array} rentalVehicles rental-vehicle records or plain objects
 * @returns {Array}
 */
export function fleetResources(rentalVehicles = []) {
    return Array.from(rentalVehicles ?? [])
        .filter((rentalVehicle) => rentalVehicle?.vehicle_uuid)
        .map((rentalVehicle) => {
            const vehicle = rentalVehicle.vehicle ?? {};

            return {
                id: rentalVehicle.vehicle_uuid,
                title: vehicle.display_name || vehicle.plate_number || vehicle.public_id || '',
                extendedProps: {
                    plate: vehicle.plate_number ?? null,
                    class: rentalVehicle.class ?? null,
                    status: vehicle.status ?? null,
                    paused: rentalVehicle.active === false,
                    rentable: isRentable(rentalVehicle),
                    statusWarning: fleetStatusWarning(rentalVehicle),
                },
            };
        });
}

/**
 * Whether a vehicle may be rented: it is in the rental fleet and not paused there. The
 * server refuses the same.
 *
 * @param {Object} rentalVehicle
 * @returns {Boolean}
 */
export function isRentable(rentalVehicle) {
    return Boolean(rentalVehicle) && rentalVehicle.active !== false;
}

/**
 * The vehicle's Fleet-Ops status when it is not "available" (e.g. `maintenance`), or null.
 * Only a warning: a vehicle in use today can still be rented next week.
 *
 * @param {Object} rentalVehicle
 * @returns {String|null}
 */
export function fleetStatusWarning(rentalVehicle) {
    const status = rentalVehicle?.vehicle?.status;

    return status && status !== 'available' ? status : null;
}

/**
 * A calendar bar for each booking that still holds its vehicle. Only blocks can be dragged;
 * a rental's booking follows the rental.
 *
 * @param {Array} bookings
 * @param {Function} [label] the text for a booking's bar
 * @returns {Array}
 */
export function bookingEvents(bookings = [], label = (booking) => booking.reason ?? '') {
    return Array.from(bookings ?? [])
        .filter((booking) => booking.status !== 'released' && !booking.isDeleted)
        .map((booking) => {
            const kind = booking.kind ?? 'rental';

            // startEditable and durationEditable, not editable: the calendar's own
            // eventStartEditable option outranks an event's `editable`.
            const editable = kind === 'block';

            return {
                id: booking.id,
                resourceIds: [booking.vehicle_uuid],
                start: new Date(time(booking.starts_at)),
                end: new Date(time(booking.ends_at)),
                title: label(booking) ?? '',
                editable,
                startEditable: editable,
                durationEditable: editable,
                classNames: [`rentals-booking-${kind}`],
                extendedProps: {
                    kind,
                    reason: booking.reason ?? null,
                    rentalId: booking.rental?.id ?? booking.rental_uuid ?? null,
                    number: booking.rental?.number ?? null,
                    customer: booking.rental?.customer_name ?? null,
                },
            };
        });
}

/**
 * The booking range a drag-to-select on the calendar describes.
 *
 * @param {Object} info the calendar's `select` callback argument
 * @returns {Object} { vehicle_uuid, starts_at, ends_at }
 */
export function rangeFromSelection(info) {
    return {
        vehicle_uuid: info?.resource?.id ?? null,
        starts_at: info?.start ?? null,
        ends_at: info?.end ?? null,
    };
}

/**
 * The booking range a moved or resized bar now describes.
 *
 * @param {Object} info the calendar's `eventDrop` or `eventResize` callback argument
 * @returns {Object} { id, vehicle_uuid, starts_at, ends_at }
 */
export function rangeFromEvent(info) {
    const event = info?.event ?? {};

    return {
        id: event.id ?? null,
        vehicle_uuid: info?.newResource?.id ?? event.resourceIds?.[0] ?? null,
        starts_at: event.start ?? null,
        ends_at: event.end ?? null,
    };
}

/**
 * The first booking that clashes with a range on the same vehicle, if any. Released and
 * deleted bookings do not count.
 *
 * @param {Array} bookings existing bookings
 * @param {Object} range { id?, vehicle_uuid, starts_at, ends_at }; a booking with the same id is ignored
 * @param {Number} [bufferMinutes] turnaround time kept free on both sides of every booking
 * @returns {Object|null}
 */
export function findConflict(bookings = [], range = {}, bufferMinutes = 0) {
    const buffer = Math.max(0, Number(bufferMinutes) || 0) * MINUTE;
    const start = time(range.starts_at) - buffer;
    const end = time(range.ends_at) + buffer;

    return (
        Array.from(bookings ?? []).find((booking) => {
            if (booking.vehicle_uuid !== range.vehicle_uuid || booking.status === 'released' || booking.isDeleted) {
                return false;
            }

            if (range.id !== undefined && range.id !== null && booking.id === range.id) {
                return false;
            }

            return time(booking.starts_at) < end && time(booking.ends_at) > start;
        }) ?? null
    );
}

/**
 * Whether a range is one a booking can take: a vehicle, and an end after its start.
 *
 * @param {Object} range
 * @returns {Boolean}
 */
export function isValidRange(range = {}) {
    if (!range.vehicle_uuid || !range.starts_at || !range.ends_at) {
        return false;
    }

    return time(range.ends_at) > time(range.starts_at);
}
