import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled, find, findAll, waitFor } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { fleetResources, bookingEvents, rangeFromSelection, rangeFromEvent, isValidRange } from '@fleetbase/rentals-engine/utils/calendar';

/**
 * What the availability calendar needs from ember-ui's <EventCalendar>. These were the open
 * questions of milestone 0: vehicles as rows, a few hundred of them, and drag-to-select on an
 * empty range.
 */
module('Integration | Component | event-calendar (availability calendar)', function (hooks) {
    setupRenderingTest(hooks);

    const vehicles = (count) =>
        Array.from({ length: count }, (_, i) => ({ vehicle_uuid: `v${i + 1}`, active: true, vehicle: { display_name: `Vehicle ${i + 1}`, plate_number: `PLT ${i + 1}` } }));

    const pointer = (target, type, x, y) =>
        target.dispatchEvent(
            new PointerEvent(type, {
                bubbles: true,
                cancelable: true,
                composed: true,
                isPrimary: true,
                pointerId: 1,
                pointerType: 'mouse',
                button: 0,
                buttons: type === 'pointerup' ? 0 : 1,
                clientX: x,
                clientY: y,
            })
        );

    test('it renders one row per vehicle, with the label the engine builds', async function (assert) {
        this.resources = fleetResources(vehicles(3));
        this.renderLabel = ({ resource }) => {
            const el = document.createElement('span');
            el.className = 'test-vehicle-label';
            el.textContent = `${resource.title} / ${resource.extendedProps.plate}`;
            return { domNodes: [el] };
        };

        await render(hbs`
            {{! template-lint-disable no-inline-styles }}
            <div style="width: 1200px; height: 600px">
                <EventCalendar @view="resourceTimelineMonth" @date="2027-01-04" @resources={{this.resources}} @resourceLabelContent={{this.renderLabel}} @height="600px" />
            </div>
        `);
        await waitFor('.test-vehicle-label');

        assert.deepEqual(
            findAll('.test-vehicle-label').map((el) => el.textContent),
            ['Vehicle 1 / PLT 1', 'Vehicle 2 / PLT 2', 'Vehicle 3 / PLT 3']
        );
    });

    test('it shows a booking as a bar on its vehicle row', async function (assert) {
        this.resources = fleetResources(vehicles(2));
        this.events = bookingEvents([{ id: 'b1', vehicle_uuid: 'v2', starts_at: '2027-01-05T00:00:00', ends_at: '2027-01-08T00:00:00', kind: 'rental', reason: 'RN-0001' }]);

        await render(hbs`
            {{! template-lint-disable no-inline-styles }}
            <div style="width: 1200px; height: 600px">
                <EventCalendar @view="resourceTimelineMonth" @date="2027-01-04" @resources={{this.resources}} @events={{this.events}} @height="600px" />
            </div>
        `);
        await waitFor('.ec-event');

        assert.dom('.ec-event').exists({ count: 1 });
        assert.dom('.ec-event').includesText('RN-0001');
        assert.dom('.ec-event.rentals-booking-rental').exists('the booking kind reaches the bar as a class');
    });

    test('it renders three hundred vehicles', async function (assert) {
        this.resources = fleetResources(vehicles(300));
        this.setApi = (api) => (this.api = api);

        const started = performance.now();
        await render(hbs`
            {{! template-lint-disable no-inline-styles }}
            <div style="width: 1200px; height: 600px">
                <EventCalendar @view="resourceTimelineMonth" @date="2027-01-04" @resources={{this.resources}} @height="600px" @onCalendarReady={{this.setApi}} />
            </div>
        `);
        await waitFor('.ec-resource');
        await settled();
        const elapsed = performance.now() - started;

        assert.strictEqual(this.api.getOption('resources').length, 300);
        assert.ok(findAll('.ec-resource').length > 0, `rows rendered: ${findAll('.ec-resource').length}`);
        assert.ok(elapsed < 5000, `rendered in ${Math.round(elapsed)} ms`);
    });

    test('dragging across an empty range selects it on that vehicle', async function (assert) {
        this.resources = fleetResources(vehicles(3));
        this.selected = null;
        this.onSelect = (info) => (this.selected = rangeFromSelection(info));
        this.renderLabel = ({ resource }) => {
            const el = document.createElement('span');
            el.dataset.testRow = resource.id;
            el.textContent = resource.title;
            return { domNodes: [el] };
        };

        await render(hbs`
            {{! template-lint-disable no-inline-styles }}
            <div style="width: 1200px; height: 600px">
                <EventCalendar
                    @view="resourceTimelineMonth"
                    @date="2027-01-04"
                    @resources={{this.resources}}
                    @resourceLabelContent={{this.renderLabel}}
                    @selectable={{true}}
                    @onSelect={{this.onSelect}}
                    @height="600px"
                />
            </div>
        `);
        await waitFor('[data-test-row="v2"]');

        // Drag along the second vehicle's row: its label gives the height, a day cell the width.
        const row = find('[data-test-row="v2"]').getBoundingClientRect();
        const day = findAll('.ec-day')
            .map((el) => el.getBoundingClientRect())
            .find((box) => box.left > row.right && box.width > 0);
        const y = row.top + row.height / 2;
        const from = day.left + day.width / 2;
        const to = from + day.width * 2;

        pointer(document.elementFromPoint(from, y), 'pointerdown', from, y);
        pointer(window, 'pointermove', from + day.width, y);
        pointer(window, 'pointermove', to, y);
        pointer(window, 'pointerup', to, y);
        await settled();

        assert.ok(this.selected, 'the select callback ran');
        assert.strictEqual(this.selected?.vehicle_uuid, 'v2', 'on the row that was dragged');
        assert.true(isValidRange(this.selected ?? {}), 'with an end after its start');
        assert.ok(this.selected?.ends_at - this.selected?.starts_at >= 2 * 24 * 60 * 60 * 1000, 'covering the days dragged over');
    });

    test('dragging a block to another day reports the drop with its new range', async function (assert) {
        this.resources = fleetResources(vehicles(2));
        this.events = bookingEvents([{ id: 'b1', vehicle_uuid: 'v1', starts_at: '2027-01-05T00:00:00', ends_at: '2027-01-07T00:00:00', kind: 'block', reason: 'Service' }]);
        this.dropped = null;
        this.onDrop = (info) => (this.dropped = rangeFromEvent(info));

        await render(hbs`
            {{! template-lint-disable no-inline-styles }}
            <div style="width: 1200px; height: 600px">
                <EventCalendar
                    @view="resourceTimelineMonth"
                    @date="2027-01-04"
                    @resources={{this.resources}}
                    @events={{this.events}}
                    @editable={{true}}
                    @onEventDrop={{this.onDrop}}
                    @height="600px"
                />
            </div>
        `);
        await waitFor('.ec-event.rentals-booking-block');

        // Grab the bar near its start and drag it three days to the right.
        const bar = find('.ec-event.rentals-booking-block').getBoundingClientRect();
        const day = bar.width / 2;
        const y = bar.top + bar.height / 2;
        const from = bar.left + day / 4;
        const to = from + day * 3;

        pointer(document.elementFromPoint(from, y), 'pointerdown', from, y);
        pointer(window, 'pointermove', from + day, y);
        pointer(window, 'pointermove', to, y);
        pointer(window, 'pointerup', to, y);
        await settled();

        assert.ok(this.dropped, 'the drop callback ran');
        assert.strictEqual(this.dropped?.id, 'b1');
        assert.strictEqual(this.dropped?.vehicle_uuid, 'v1', 'on the same row');
        assert.strictEqual(this.dropped?.starts_at?.getDate(), 8, 'three days later');
        assert.strictEqual(this.dropped?.ends_at - this.dropped?.starts_at, 2 * 24 * 60 * 60 * 1000, 'the same length');
    });

    test('a rental bar cannot be dragged', async function (assert) {
        this.resources = fleetResources(vehicles(1));
        this.events = bookingEvents([{ id: 'b1', vehicle_uuid: 'v1', starts_at: '2027-01-05T00:00:00', ends_at: '2027-01-07T00:00:00', kind: 'rental' }]);
        this.dropped = null;
        this.onDrop = (info) => (this.dropped = info);

        await render(hbs`
            {{! template-lint-disable no-inline-styles }}
            <div style="width: 1200px; height: 600px">
                <EventCalendar @view="resourceTimelineMonth" @date="2027-01-04" @resources={{this.resources}} @events={{this.events}} @editable={{true}} @onEventDrop={{this.onDrop}} @height="600px" />
            </div>
        `);
        await waitFor('.ec-event.rentals-booking-rental');

        const bar = find('.ec-event.rentals-booking-rental').getBoundingClientRect();
        const y = bar.top + bar.height / 2;
        const from = bar.left + 5;
        const to = from + bar.width * 1.5;

        pointer(document.elementFromPoint(from, y), 'pointerdown', from, y);
        pointer(window, 'pointermove', from + 20, y);
        pointer(window, 'pointermove', to, y);
        pointer(window, 'pointerup', to, y);
        await settled();

        assert.strictEqual(this.dropped, null);
    });
});
