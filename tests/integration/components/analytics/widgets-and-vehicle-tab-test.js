import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import Figure from '@fleetbase/rentals-engine/components/widget/rentals-figure';
import FigureBody from '@fleetbase/rentals-engine/components/widget/rentals-figure-body';
import RentalsAnalytics from '@fleetbase/rentals-engine/services/rentals-analytics';
import VehicleTab from '@fleetbase/rentals-engine/components/vehicle/rentals-tab';
import StatusBadge from '@fleetbase/rentals-engine/components/rental/status-badge';

const METRICS = {
    utilisation: 42.5,
    rented_days: 38.2,
    vehicles: 3,
    idle: 1,
    out: 2,
    returns_due: 1,
    overdue: 1,
    started: 4,
    revenue: [
        { currency: 'USD', amount: 123400 },
        { currency: 'EUR', amount: 5000 },
    ],
    average_days: 3.5,
    deposits: { held: 2, refund_due: 1, amounts: [{ currency: 'USD', amount: 40000 }] },
};

class FetchStub extends Service {
    calls = [];
    responses = {};
    get(path, query) {
        this.calls.push([path, query]);
        const response = this.responses[path] ?? METRICS;
        return response instanceof Error ? Promise.reject(response) : Promise.resolve(response);
    }
}

class HostRouterStub extends Service {
    calls = [];
    transitionTo(...args) {
        this.calls.push(args);
    }
}

class AbilitiesStub extends Service {
    allowed = true;
    can() {
        return this.allowed;
    }
}

module('Integration | Component | rental widgets and the vehicle tab', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('component:widget/rentals-figure', Figure);
        this.owner.register('component:widget/rentals-figure-body', FigureBody);
        this.owner.register('component:vehicle/rentals-tab', VehicleTab);
        this.owner.register('component:rental/status-badge', StatusBadge);
        this.owner.register('service:rentals-analytics', RentalsAnalytics);
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:host-router', HostRouterStub);
        this.owner.register('service:abilities', AbilitiesStub);
        this.fetch = this.owner.lookup('service:fetch');
    });

    test('every figure shares one request and shows its value', async function (assert) {
        await render(hbs`
            <Widget::RentalsFigure @figure="utilisation" />
            <Widget::RentalsFigure @figure="out" />
            <Widget::RentalsFigure @figure="returns" />
            <Widget::RentalsFigure @figure="revenue" />
            <Widget::RentalsFigure @figure="length" />
            <Widget::RentalsFigure @figure="deposits" />
        `);

        assert.strictEqual(this.fetch.calls.length, 1, 'one request for all six');
        assert.strictEqual(this.fetch.calls[0][0], 'analytics/metrics');
        assert.dom('[data-test-rentals-widget="utilisation"] [data-test-widget-value]').hasText('42.5%');
        assert.dom('[data-test-rentals-widget="out"] [data-test-widget-value]').hasText('2');
        assert.dom('[data-test-rentals-widget="returns"] .rentals-widget-note').hasText('1 overdue');
        assert.dom('[data-test-rentals-widget="revenue"] [data-test-widget-value]').hasText('$1,234.00');
        assert.dom('[data-test-rentals-widget="revenue"] .rentals-widget-note').includesText('€', 'other currencies are listed, not added');
        assert.dom('[data-test-rentals-widget="length"] [data-test-widget-value]').hasText('3.5 days');
        assert.dom('[data-test-rentals-widget="deposits"] .rentals-widget-note').hasText('2 deposits held · 1 due back');
        assert.dom('[data-test-rentals-widget="out"] .rentals-widget-period').hasText('Last 30 days');

        await click('[data-test-rentals-widget="revenue"] .rentals-widget-body');
        assert.deepEqual(this.owner.lookup('service:host-router').calls[0], ['console.rentals.analytics.reports', { queryParams: { report: 'revenue' } }]);
    });

    test('changing the period loads the figures again', async function (assert) {
        await render(hbs`<Widget::RentalsFigure @figure="out" />`);
        this.owner.lookup('service:rentals-analytics').setPeriod('7d');
        await settled();

        assert.strictEqual(this.fetch.calls.length, 2);
        assert.dom('.rentals-widget-period').hasText('Last 7 days');
        const days = (new Date(this.fetch.calls[1][1].to) - new Date(this.fetch.calls[1][1].from)) / 86400000;
        assert.ok(days > 6.9 && days < 7.1, 'seven days asked for');
    });

    test('a figure that cannot load says so', async function (assert) {
        this.fetch.responses['analytics/metrics'] = new Error('Forbidden');
        await render(hbs`<Widget::RentalsFigure @figure="out" />`);
        assert.dom('[data-test-widget-error]').hasText('Forbidden');
    });

    test('the vehicle tab shows the rental now, the next one and the latest, each opening the rental', async function (assert) {
        this.fetch.responses['analytics/vehicles/v1'] = {
            rentable: { uuid: 'rv1', class: 'Compact', active: true, rate_plan: 'Standard' },
            current: {
                uuid: 'r1',
                number: 'RN-00001',
                status: 'active',
                customer: 'Grace Hopper',
                pickup_at: '2027-03-01T09:00:00Z',
                return_due_at: '2027-03-04T09:00:00Z',
                total: 15000,
                currency: 'USD',
            },
            next: null,
            recent: [
                {
                    uuid: 'r1',
                    number: 'RN-00001',
                    status: 'active',
                    customer: 'Grace Hopper',
                    pickup_at: '2027-03-01T09:00:00Z',
                    return_due_at: '2027-03-04T09:00:00Z',
                    total: 15000,
                    currency: 'USD',
                },
            ],
            count: 1,
            utilisation: { days: 30, rented_days: 3, percent: 10 },
        };
        this.vehicle = { id: 'v1' };
        await render(hbs`<Vehicle::RentalsTab @resource={{this.vehicle}} />`);

        assert.dom('[data-test-vehicle-rentable]').includesText('Offered for rent');
        assert.dom('[data-test-vehicle-rentable]').includesText('Class: Compact');
        assert.dom('[data-test-vehicle-utilisation]').hasText('10%');
        assert.dom('[data-test-vehicle-slot="current"]').includesText('RN-00001');
        assert.dom('[data-test-vehicle-slot="next"]').includesText('No booking ahead.');
        assert.dom('[data-test-vehicle-recent]').exists({ count: 1 });

        await click('[data-test-vehicle-slot="current"] a');
        await click('[data-test-vehicle-new-rental]');
        assert.deepEqual(this.owner.lookup('service:host-router').calls, [
            ['console.rentals.rentals.index.details', 'r1'],
            ['console.rentals.rentals.index.new', { queryParams: { for_vehicle: 'v1' } }],
        ]);
    });

    test('a vehicle outside the rental fleet can be added to it', async function (assert) {
        this.fetch.responses['analytics/vehicles/v2'] = { rentable: null, current: null, next: null, recent: [], count: 0, utilisation: null };
        this.vehicle = { id: 'v2' };
        await render(hbs`<Vehicle::RentalsTab @resource={{this.vehicle}} />`);

        assert.dom('[data-test-vehicle-not-rentable]').includesText('Not in the rental fleet');
        await click('[data-test-vehicle-add]');
        assert.deepEqual(this.owner.lookup('service:host-router').calls, [['console.rentals.fleet.index.new', { queryParams: { vehicle_uuid: 'v2' } }]]);

        this.owner.lookup('service:abilities').allowed = false;
        await render(hbs`<Vehicle::RentalsTab @resource={{this.vehicle}} />`);
        assert.dom('[data-test-vehicle-add]').doesNotExist('only people who manage the rental fleet are offered it');
    });
});
