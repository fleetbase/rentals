import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import CalendarController from '@fleetbase/rentals-engine/controllers/calendar';

const at = (day, hour = 0) => new Date(Date.UTC(2027, 0, day, hour));

/** A stand-in rental-booking record. */
function record(attributes) {
    return {
        kind: 'block',
        status: 'held',
        reason: null,
        ...attributes,
        get isBlock() {
            return this.kind === 'block';
        },
        setProperties(values) {
            Object.assign(this, values);
        },
        rolledBack: false,
        rollbackAttributes() {
            this.rolledBack = true;
        },
        saved: 0,
        async save() {
            this.saved++;
            if (this.failSave) {
                throw this.failSave;
            }
        },
        async destroyRecord() {
            this.isDeleted = true;
        },
    };
}

/** A stand-in drop or resize callback argument, recording whether it was reverted. */
function dropInfo(id, vehicle, start, end) {
    return {
        event: { id, resourceIds: [vehicle], start, end },
        reverted: false,
        revert() {
            this.reverted = true;
        },
    };
}

module('Unit | Controller | calendar', function (hooks) {
    setupTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        const calls = (this.calls = { queries: [], posts: [], warnings: [], errors: [], successes: [] });
        const permissions = (this.permissions = new Set(['rentals block rental-booking', 'rentals update rental-booking', 'rentals create rental', 'rentals view rental']));
        const transitions = (this.transitions = []);

        this.owner.register(
            'service:store',
            class extends Service {
                bookings = [];
                async query(type, params) {
                    calls.queries.push([type, params]);
                    return this.bookings;
                }
            }
        );
        this.owner.register(
            'service:fetch',
            class extends Service {
                response = null;
                async post(path, data, options) {
                    calls.posts.push([path, data, options]);
                    if (this.response instanceof Error) {
                        throw this.response;
                    }
                    return this.response;
                }
            }
        );
        this.owner.register(
            'service:notifications',
            class extends Service {
                warning(message) {
                    calls.warnings.push(message);
                }
                serverError(error) {
                    calls.errors.push(error);
                }
                success(message) {
                    calls.successes.push(message);
                }
            }
        );
        this.owner.register(
            'service:abilities',
            class extends Service {
                can(permission) {
                    return permissions.has(permission);
                }
            }
        );
        this.owner.register(
            'service:host-router',
            class extends Service {
                transitionTo(...args) {
                    transitions.push(args);
                }
            }
        );
        this.owner.register('controller:rentals-calendar', CalendarController);

        this.controller = this.owner.lookup('controller:rentals-calendar');
        this.controller.model = {
            vehicles: [
                { vehicle_uuid: 'v1', active: true, vehicle: { display_name: 'Hilux', plate_number: 'ABC 1', status: 'available' } },
                { vehicle_uuid: 'v2', active: false, vehicle: { display_name: 'Prado', status: 'available' } },
                { vehicle_uuid: 'v3', active: true, vehicle: { display_name: 'Coaster', status: 'in_service' } },
            ],
            settings: { turnaround_buffer_minutes: 60 },
        };
        this.store = this.owner.lookup('service:store');
        this.fetch = this.owner.lookup('service:fetch');
    });

    test('rows are the rental fleet and bars are the holding bookings, labelled', function (assert) {
        this.controller.bookings = [
            record({ id: 'b1', vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(5), reason: 'Service' }),
            record({ id: 'b2', vehicle_uuid: 'v1', starts_at: at(6), ends_at: at(7) }),
            record({ id: 'b3', vehicle_uuid: 'v1', starts_at: at(8), ends_at: at(9), kind: 'rental' }),
            record({ id: 'b4', vehicle_uuid: 'v1', starts_at: at(8), ends_at: at(9), status: 'released' }),
            record({ id: 'b5', vehicle_uuid: 'v1', starts_at: at(10), ends_at: at(11), kind: 'rental', rental: { id: 'r5', number: 'RNT-0005', customer_name: 'Ada Lee' } }),
        ];

        assert.deepEqual(
            this.controller.resources.map((r) => r.id),
            ['v1', 'v2', 'v3']
        );
        assert.deepEqual(
            this.controller.events.map((e) => [e.id, e.title, e.editable]),
            [
                ['b1', 'Service', true],
                ['b2', 'Blocked', true],
                ['b3', 'Rental', false],
                ['b5', 'RNT-0005 · Ada Lee', false],
            ]
        );
        assert.strictEqual(this.controller.bufferMinutes, 60);
    });

    test('a new period loads its bookings', async function (assert) {
        this.store.bookings = [record({ id: 'b1', vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(5) })];

        this.controller.changePeriod({ start: at(1), end: at(31) });
        await this.controller.loadBookings.last;

        assert.deepEqual(this.calls.queries, [['rental-booking', { from: at(1).toISOString(), to: at(31).toISOString(), limit: -1 }]]);
        assert.ok(this.controller.periodText.length > 0, 'the toolbar names the period');

        this.controller.changePeriod({ start: at(1), end: at(31) });
        await this.controller.loadBookings.last;
        assert.strictEqual(this.calls.queries.length, 1, 'the same period is not loaded again');
        assert.strictEqual(this.controller.calendarOptions, this.controller.calendarOptions, 'the options keep one identity, so the calendar is not reset');
        assert.deepEqual(
            this.controller.bookings.map((b) => b.id),
            ['b1']
        );
    });

    test('dragging out a free range opens the panel; an overlap is refused with a message', function (assert) {
        this.controller.bookings = [record({ id: 'b1', vehicle_uuid: 'v1', starts_at: at(4, 9), ends_at: at(4, 12), reason: 'Service' })];

        this.controller.selectRange({ resource: { id: 'v1' }, start: at(4, 12), end: at(4, 14) });
        assert.strictEqual(this.controller.draft, null, 'inside the turnaround buffer');
        assert.deepEqual(this.calls.warnings, ['This overlaps Service on the same vehicle.']);

        this.controller.selectRange({ resource: { id: 'v1' }, start: at(5), end: at(6) });
        assert.deepEqual(this.controller.draft, { vehicle_uuid: 'v1', starts_at: at(5), ends_at: at(6) });
        assert.strictEqual(this.controller.panelVehicle.vehicle_uuid, 'v1');
        assert.strictEqual(this.controller.panelWarning, null);
        assert.true(this.controller.canStartRental);
        assert.strictEqual(this.controller.panelLength, '1 day');
        assert.strictEqual(this.controller.panelConflict, null);

        const band = this.controller.events.find((event) => event.id === 'rentals-draft');
        assert.deepEqual([band.resourceIds, band.display, band.start.getTime()], [['v1'], 'background', at(5).getTime()], 'the chosen period is marked on the row');
        this.controller.closePanel();
        assert.notOk(this.controller.events.some((event) => event.id === 'rentals-draft'));
    });

    test('changing the panel times shows a clash or a wrong order before saving', function (assert) {
        this.controller.bookings = [record({ id: 'b1', vehicle_uuid: 'v1', starts_at: at(8), ends_at: at(9), reason: 'Service' })];
        this.controller.selectRange({ resource: { id: 'v1' }, start: at(5), end: at(6) });

        this.controller.setPanelTime('ends_at', at(8, 6));
        assert.strictEqual(this.controller.panelConflict, 'This overlaps Service on the same vehicle.');

        this.controller.setPanelTime('ends_at', at(4));
        assert.true(this.controller.panelInvalid);
        assert.strictEqual(this.controller.panelLength, null);
        assert.false(this.controller.canStartRental);
    });

    test('starting a rental opens the new-rental form for the vehicle and period', function (assert) {
        this.controller.selectRange({ resource: { id: 'v1' }, start: at(5, 9), end: at(7, 9) });
        this.controller.startRental();

        assert.deepEqual(this.transitions, [
            ['console.rentals.rentals.index.new', { queryParams: { for_vehicle: 'v1', pickup_at: at(5, 9).toISOString(), return_at: at(7, 9).toISOString() } }],
        ]);
        assert.false(this.controller.panelOpen);
    });

    test('a vehicle that cannot be rented can only be blocked', function (assert) {
        this.controller.selectRange({ resource: { id: 'v2' }, start: at(5), end: at(6) });
        assert.false(this.controller.canStartRental);
        this.controller.startRental();
        assert.deepEqual(this.transitions, []);
    });

    test('the period switch keeps to the known views', function (assert) {
        assert.strictEqual(this.controller.calendarView, 'resourceTimelineMonth');
        assert.deepEqual(this.controller.calendarOptions.duration, { weeks: 2 });

        this.controller.showView('week');
        assert.strictEqual(this.controller.calendarView, 'resourceTimelineWeek');
        assert.deepEqual(
            this.controller.viewChoices.map((choice) => [choice.id, choice.label, choice.active]),
            [
                ['week', 'Week', true],
                ['two-weeks', '2 weeks', false],
                ['month', 'Month', false],
            ]
        );

        this.controller.showView('decade');
        assert.strictEqual(this.controller.view, 'week');
    });

    test('a vehicle row shows its name, plate, class and why it cannot be rented', function (assert) {
        const { domNodes } = this.controller.renderResourceLabel({
            resource: { title: 'Prado', extendedProps: { plate: 'XYZ 9', class: 'SUV', paused: true, rentable: false } },
        });
        const [reserved] = this.controller.renderResourceLabel({ resource: { title: 'Coaster', extendedProps: { statusWarning: 'reserved', rentable: true } } }).domNodes;
        assert.dom(reserved).doesNotHaveClass('is-unrentable');
        assert.dom('.rentals-calendar-vehicle-flag', reserved).hasText('Reserved in Fleet-Ops');
        const [row] = domNodes;

        assert.dom(row).hasClass('is-unrentable');
        assert.dom('.rentals-calendar-vehicle-name', row).hasText('Prado');
        assert.dom('.rentals-calendar-vehicle-meta', row).hasText('XYZ 9 · SUV');
        assert.dom('.rentals-calendar-vehicle-flag', row).hasText('Paused');

        const [plain] = this.controller.renderResourceLabel({ resource: { title: 'Hilux', extendedProps: { rentable: true } } }).domNodes;
        assert.dom('.rentals-calendar-vehicle-meta', plain).doesNotExist();
        assert.dom('.rentals-calendar-vehicle-flag', plain).doesNotExist();
    });

    test('a bar shows its title and its days, or its times in the week view', function (assert) {
        const [byDay] = this.controller.renderEvent({
            event: { title: 'Service', start: new Date(2027, 2, 16), end: new Date(2027, 2, 19), extendedProps: { kind: 'block' } },
            timeText: '00:00',
        }).domNodes;
        assert.dom('.rentals-calendar-bar-time', byDay).includesText('16');
        assert.dom('.rentals-calendar-bar-time', byDay).includesText('18');
        assert.dom('.rentals-calendar-bar-time', byDay).doesNotIncludeText('19', 'the end is exclusive');

        this.controller.showView('week');
        const [bar] = this.controller.renderEvent({ event: { title: 'RNT-0005 · Ada Lee', extendedProps: { kind: 'rental' } }, timeText: '10:00 - 18:00' }).domNodes;

        assert.dom('.rentals-calendar-bar-title', bar).hasText('RNT-0005 · Ada Lee');
        assert.dom('.rentals-calendar-bar-time', bar).hasText('10:00 - 18:00');
        assert.strictEqual(bar.title, 'Rental — RNT-0005 · Ada Lee — 10:00 - 18:00');
        assert.deepEqual(this.controller.renderEvent({ event: { display: 'background' }, timeText: '10:00' }).domNodes, [], 'the chosen-period band has no text');
    });

    test('a paused vehicle cannot be rented; a Fleet-Ops status other than available is a warning only', function (assert) {
        this.controller.selectRange({ resource: { id: 'v2' }, start: at(5), end: at(6) });
        assert.strictEqual(this.controller.panelWarning, 'This vehicle is paused in the rental fleet. It can be blocked but not rented.');
        assert.false(this.controller.canStartRental);

        this.controller.selectRange({ resource: { id: 'v3' }, start: at(5), end: at(6) });
        assert.strictEqual(this.controller.panelWarning, 'This vehicle is "In service" in Fleet-Ops. Check it will be free before the pick-up.');
        assert.true(this.controller.canStartRental);
    });

    test('without the block and rent permissions, or with an empty range, nothing opens', function (assert) {
        this.controller.selectRange({ resource: { id: 'v1' }, start: at(5), end: at(5) });
        assert.strictEqual(this.controller.draft, null);

        this.permissions.delete('rentals block rental-booking');
        this.permissions.delete('rentals create rental');
        this.controller.selectRange({ resource: { id: 'v1' }, start: at(5), end: at(6) });
        assert.strictEqual(this.controller.draft, null);
    });

    test('placing a block posts it and adds the bar', async function (assert) {
        const created = record({ id: 'b9', vehicle_uuid: 'v1', starts_at: at(5), ends_at: at(6), reason: 'Service' });
        this.fetch.response = created;
        this.controller.selectRange({ resource: { id: 'v1' }, start: at(5), end: at(6) });
        this.controller.setReason({ target: { value: 'Service' } });

        await this.controller.placeBlock.perform();

        assert.deepEqual(this.calls.posts, [
            [
                'rental-bookings/block',
                { rental_booking: { vehicle_uuid: 'v1', starts_at: at(5).toISOString(), ends_at: at(6).toISOString(), reason: 'Service' } },
                { namespace: 'rentals/int/v1', normalizeToEmberData: true, normalizeModelType: 'rental_booking' },
            ],
        ]);
        assert.deepEqual(this.controller.bookings, [created]);
        assert.strictEqual(this.controller.draft, null);
        assert.deepEqual(this.calls.successes, ['Vehicle blocked.']);
    });

    test('a block the server refuses shows its message and reloads the period', async function (assert) {
        const refusal = new Error('This overlaps booking BKG1 on the same vehicle.');
        this.fetch.response = refusal;
        this.controller.changePeriod({ start: at(1), end: at(31) });
        await this.controller.loadBookings.last;
        this.controller.selectRange({ resource: { id: 'v1' }, start: at(5), end: at(6) });

        await this.controller.placeBlock.perform();

        assert.deepEqual(this.calls.errors, [refusal]);
        assert.strictEqual(this.calls.queries.length, 2, 'the period was loaded again');
        assert.ok(this.controller.draft, 'the panel stays open');
    });

    test('dropping a block saves the new range; a refusal puts the bar back', async function (assert) {
        const block = record({ id: 'b1', vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(5) });
        this.controller.bookings = [block];

        await this.controller.moveBooking(dropInfo('b1', 'v1', at(6), at(8)));
        assert.strictEqual(block.saved, 1);
        assert.strictEqual(block.ends_at.getTime(), at(8).getTime());

        block.failSave = new Error('This overlaps booking BKG2 on the same vehicle.');
        const refused = dropInfo('b1', 'v1', at(9), at(10));
        await this.controller.moveBooking(refused);
        assert.true(block.rolledBack);
        assert.true(refused.reverted);
        assert.deepEqual(this.calls.errors, [block.failSave]);
    });

    test('a drop onto another booking, a rental bar or without permission is put back at once', async function (assert) {
        const block = record({ id: 'b1', vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(5) });
        const rental = record({ id: 'b2', vehicle_uuid: 'v1', starts_at: at(10), ends_at: at(12), kind: 'rental' });
        this.controller.bookings = [block, rental];

        const overlap = dropInfo('b1', 'v1', at(11), at(13));
        this.controller.moveBooking(overlap);
        const rentalDrop = dropInfo('b2', 'v1', at(20), at(22));
        this.controller.moveBooking(rentalDrop);
        this.permissions.delete('rentals update rental-booking');
        const forbidden = dropInfo('b1', 'v1', at(20), at(22));
        this.controller.moveBooking(forbidden);

        assert.true(overlap.reverted);
        assert.true(rentalDrop.reverted);
        assert.true(forbidden.reverted);
        assert.deepEqual(this.calls.warnings, ['This overlaps Rental on the same vehicle.']);
        assert.strictEqual(block.saved, 0);
    });

    test('clicking a rental bar opens the rental', function (assert) {
        const rental = record({ id: 'b2', vehicle_uuid: 'v1', starts_at: at(10), ends_at: at(12), kind: 'rental', rental: { id: 'r2' } });
        const unlinked = record({ id: 'b3', vehicle_uuid: 'v1', starts_at: at(14), ends_at: at(15), kind: 'rental' });
        this.controller.bookings = [rental, unlinked];

        this.controller.openBooking({ event: { id: 'b2' } });
        this.controller.openBooking({ event: { id: 'b3' } });
        this.controller.openBooking({ event: { id: 'missing' } });
        assert.deepEqual(this.transitions, [['console.rentals.rentals.index.details', 'r2']]);
        assert.strictEqual(this.controller.selected, null);

        this.permissions.delete('rentals view rental');
        this.controller.openBooking({ event: { id: 'b2' } });
        assert.strictEqual(this.transitions.length, 1);
    });

    test('clicking a block opens it; its times and reason are saved, or the block removed', async function (assert) {
        const block = record({ id: 'b1', vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(5), reason: 'Service' });
        const rental = record({ id: 'b2', vehicle_uuid: 'v1', starts_at: at(10), ends_at: at(12), kind: 'rental' });
        this.controller.bookings = [block, rental];

        this.controller.openBooking({ event: { id: 'b1' } });
        assert.strictEqual(this.controller.selected, block);
        assert.strictEqual(this.controller.reason, 'Service');
        assert.strictEqual(this.controller.panelConflict, null, 'a block does not clash with itself');

        this.controller.setReason({ target: { value: '' } });
        this.controller.setPanelTime('ends_at', at(6));
        await this.controller.saveBlock.perform();
        assert.strictEqual(block.reason, null);
        assert.strictEqual(block.ends_at.getTime(), at(6).getTime());
        assert.strictEqual(this.controller.selected, null);
        assert.deepEqual(this.calls.successes, ['Block saved.']);

        this.controller.openBooking({ event: { id: 'b1' } });
        await this.controller.removeBlock.perform();
        assert.deepEqual(this.controller.bookings, [rental]);
        assert.deepEqual(this.calls.successes, ['Block saved.', 'Block removed.']);
    });

    test('a block the server refuses to save or remove is put back', async function (assert) {
        const block = record({ id: 'b1', vehicle_uuid: 'v1', starts_at: at(4), ends_at: at(5), reason: 'Service' });
        block.failSave = new Error('Refused');
        block.destroyRecord = async () => {
            throw block.failSave;
        };
        this.controller.bookings = [block];

        this.controller.openBooking({ event: { id: 'b1' } });
        await this.controller.saveBlock.perform();
        assert.true(block.rolledBack);
        assert.strictEqual(this.controller.selected, block, 'the panel stays open');

        await this.controller.removeBlock.perform();
        assert.deepEqual(this.calls.errors, [block.failSave, block.failSave]);
        assert.deepEqual(this.controller.bookings, [block]);
    });
});
