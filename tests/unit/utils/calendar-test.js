import { module, test } from 'qunit';
import { fleetResources, isRentable, fleetStatusWarning, bookingEvents, rangeFromSelection, rangeFromEvent, findConflict, isValidRange } from '@fleetbase/rentals-engine/utils/calendar';

const at = (day, hour = 0) => new Date(Date.UTC(2027, 0, day, hour));
const booking = (id, vehicle, start, end, extra = {}) => ({ id, vehicle_uuid: vehicle, starts_at: start, ends_at: end, ...extra });

module('Unit | Utility | calendar', function () {
    test('fleetResources makes one row per rental fleet vehicle, keyed by its Fleet-Ops vehicle', function (assert) {
        const resources = fleetResources([
            { vehicle_uuid: 'v1', active: true, vehicle: { display_name: 'Toyota Hilux', plate_number: 'ABC 123', status: 'available' } },
            { vehicle_uuid: 'v2', active: false, vehicle: { plate_number: 'XYZ 9' } },
            { vehicle_uuid: 'v3', vehicle: { public_id: 'vehicle_abc' } },
            { vehicle_uuid: 'v4', vehicle: null },
            { vehicle_uuid: null },
            null,
        ]);

        assert.deepEqual(
            resources.map((r) => [r.id, r.title, r.extendedProps.plate, r.extendedProps.status, r.extendedProps.paused]),
            [
                ['v1', 'Toyota Hilux', 'ABC 123', 'available', false],
                ['v2', 'XYZ 9', 'XYZ 9', null, true],
                ['v3', 'vehicle_abc', null, null, false],
                ['v4', '', null, null, false],
            ]
        );
        assert.deepEqual(fleetResources(), []);
        assert.deepEqual(fleetResources(null), []);
    });

    test('isRentable needs a vehicle not paused in the rental fleet; its Fleet-Ops status is only a warning', function (assert) {
        assert.true(isRentable({ active: true, vehicle: { status: 'available' } }));
        assert.true(isRentable({ active: true }));
        assert.true(isRentable({ active: true, vehicle: { status: 'in_service' } }), 'in use today can be rented later');
        assert.false(isRentable({ active: false, vehicle: { status: 'available' } }), 'paused');
        assert.false(isRentable(null));

        assert.strictEqual(fleetStatusWarning({ vehicle: { status: 'maintenance' } }), 'maintenance');
        assert.strictEqual(fleetStatusWarning({ vehicle: { status: 'available' } }), null);
        assert.strictEqual(fleetStatusWarning({ vehicle: { status: null } }), null);
        assert.strictEqual(fleetStatusWarning(null), null);
    });

    test('bookingEvents makes one bar per holding booking; only blocks can be dragged', function (assert) {
        const [rental, block] = bookingEvents([
            { id: 'b1', vehicle_uuid: 'v1', starts_at: at(4, 9).toISOString(), ends_at: at(6, 9), kind: 'rental', reason: null },
            { id: 'b2', vehicle_uuid: 'v2', starts_at: at(7), ends_at: at(8), kind: 'block', reason: 'Service' },
            { id: 'b3', vehicle_uuid: 'v2', starts_at: at(9), ends_at: at(10), kind: 'block', status: 'released' },
            { id: 'b4', vehicle_uuid: 'v2', starts_at: at(9), ends_at: at(10), kind: 'block', isDeleted: true },
        ]);

        assert.strictEqual(rental.id, 'b1');
        assert.deepEqual(rental.resourceIds, ['v1']);
        assert.strictEqual(rental.start.getTime(), at(4, 9).getTime());
        assert.strictEqual(rental.end.getTime(), at(6, 9).getTime());
        assert.strictEqual(rental.title, '');
        assert.false(rental.editable);
        assert.false(rental.startEditable);
        assert.false(rental.durationEditable);
        assert.deepEqual(rental.classNames, ['rentals-booking-rental']);
        assert.strictEqual(rental.extendedProps.kind, 'rental');

        assert.strictEqual(block.title, 'Service');
        assert.true(block.editable);
        assert.true(block.startEditable);
        assert.true(block.durationEditable);
        assert.deepEqual(block.classNames, ['rentals-booking-block']);

        assert.deepEqual(bookingEvents(), []);
        assert.deepEqual(bookingEvents(null), []);
    });

    test('bookingEvents takes the bar text from the label given, and a booking without a kind is a rental', function (assert) {
        const [event] = bookingEvents([{ id: 'b1', vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(5) }], (booking) => `#${booking.id}`);
        const [unlabelled] = bookingEvents([{ id: 'b1', vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(5) }], () => undefined);

        assert.strictEqual(event.title, '#b1');
        assert.strictEqual(event.extendedProps.kind, 'rental');
        assert.false(event.editable);
        assert.strictEqual(unlabelled.title, '');
    });

    test('rangeFromSelection reads the vehicle and times of a drag-to-select', function (assert) {
        assert.deepEqual(rangeFromSelection({ resource: { id: 'v1' }, start: at(4), end: at(6) }), { vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(6) });
        assert.deepEqual(rangeFromSelection(), { vehicle_uuid: null, starts_at: null, ends_at: null });
    });

    test('rangeFromEvent reads a moved bar, taking the new row when it changed rows', function (assert) {
        const event = { id: 'b1', resourceIds: ['v1'], start: at(4), end: at(6) };

        assert.deepEqual(rangeFromEvent({ event }), { id: 'b1', vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(6) });
        assert.deepEqual(rangeFromEvent({ event, newResource: { id: 'v2' } }), { id: 'b1', vehicle_uuid: 'v2', starts_at: at(4), ends_at: at(6) });
        assert.deepEqual(rangeFromEvent(), { id: null, vehicle_uuid: null, starts_at: null, ends_at: null });
    });

    test('findConflict refuses an overlap on the same vehicle', function (assert) {
        const existing = [booking('b1', 'v1', at(4), at(6))];

        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(5), at(7)))?.id, 'b1', 'overlaps the end');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(3), at(5)))?.id, 'b1', 'overlaps the start');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(4, 6), at(5)))?.id, 'b1', 'sits inside');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(3), at(8)))?.id, 'b1', 'surrounds');
    });

    test('findConflict allows back-to-back bookings and other vehicles', function (assert) {
        const existing = [booking('b1', 'v1', at(4), at(6))];

        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(6), at(8))), null, 'starts when the other ends');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(2), at(4))), null, 'ends when the other starts');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v2', at(4), at(6))), null, 'another vehicle');
        assert.strictEqual(findConflict([], booking(undefined, 'v1', at(4), at(6))), null);
        assert.strictEqual(findConflict(undefined, booking(undefined, 'v1', at(4), at(6))), null);
        assert.strictEqual(findConflict(null, booking(undefined, 'v1', at(4), at(6))), null);
    });

    test('findConflict ignores the booking being moved', function (assert) {
        const existing = [booking('b1', 'v1', at(4), at(6)), booking('b2', 'v1', at(8), at(9))];

        assert.strictEqual(findConflict(existing, booking('b1', 'v1', at(5), at(7))), null);
        assert.strictEqual(findConflict(existing, booking('b1', 'v1', at(7), at(8, 12)))?.id, 'b2');
    });

    test('findConflict keeps the turnaround buffer free on both sides', function (assert) {
        const existing = [booking('b1', 'v1', at(4, 10), at(4, 12))];

        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(4, 12), at(4, 14)), 60)?.id, 'b1', 'too soon after');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(4, 8), at(4, 10)), 60)?.id, 'b1', 'too close before');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(4, 13), at(4, 14)), 60), null, 'an hour clear after');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(4, 8), at(4, 9)), 60), null, 'an hour clear before');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(4, 12), at(4, 14)), -30), null, 'a negative buffer is no buffer');
        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(4, 12), at(4, 14)), 'x'), null, 'a bad buffer is no buffer');
    });

    test('findConflict ignores released and deleted bookings', function (assert) {
        const existing = [booking('b1', 'v1', at(4), at(6), { status: 'released' }), booking('b2', 'v1', at(4), at(6), { isDeleted: true })];

        assert.strictEqual(findConflict(existing, booking(undefined, 'v1', at(4), at(6))), null);
    });

    test('isValidRange needs a vehicle and an end after the start', function (assert) {
        assert.true(isValidRange(booking(undefined, 'v1', at(4), at(6))));
        assert.false(isValidRange(booking(undefined, 'v1', at(6), at(6))));
        assert.false(isValidRange(booking(undefined, 'v1', at(6), at(4))));
        assert.false(isValidRange(booking(undefined, null, at(4), at(6))));
        assert.false(isValidRange({ vehicle_uuid: 'v1', starts_at: at(4) }));
        assert.false(isValidRange({ vehicle_uuid: 'v1', ends_at: at(4) }));
        assert.false(isValidRange());
    });
});
