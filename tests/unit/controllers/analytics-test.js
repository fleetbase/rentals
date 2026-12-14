import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import ReportsController from '@fleetbase/rentals-engine/controllers/analytics/reports';
import extension, { FIGURE_WIDGETS, openCustomerRentals } from '@fleetbase/rentals-engine/extension';

class FetchStub extends Service {
    calls = [];
    get(path, query) {
        this.calls.push([path, query]);
        return Promise.resolve({ report: 'revenue', tables: [{ id: 'by-type', columns: [], rows: [], totals: null }] });
    }
}

class Stub extends Service {}

class StoreStub extends Service {
    query() {
        return Promise.resolve([{ class: 'Compact' }, { class: 'Economy' }, { class: 'Compact' }, { class: null }]);
    }
}

module('Unit | Controller | analytics reports, and the extension hooks', function (hooks) {
    setupTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('controller:analytics/reports', ReportsController);
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:host-router', Stub);
        this.owner.register('service:store', StoreStub);
        this.owner.register('service:notifications', Stub);
        this.owner.register(
            'service:abilities',
            class extends Service {
                can(permission) {
                    return permission !== 'rentals export report';
                }
            }
        );
    });

    test('the period sent ends the day after the last day chosen, with the filters set', function (assert) {
        const controller = this.owner.lookup('controller:analytics/reports');
        controller.from = '2027-03-01';
        controller.to = '2027-03-31';
        controller.report = 'revenue';
        controller.group = 'vehicle';
        controller.class = 'Compact';

        const params = controller.params;
        assert.strictEqual(new Date(params.from).getDate(), 1);
        assert.strictEqual(new Date(params.to).getMonth(), 3, 'up to the start of 1 April');
        assert.strictEqual(params.group, 'vehicle');
        assert.strictEqual(params.class, 'Compact');
        assert.notOk('vehicle' in params);

        controller.report = 'utilisation';
        assert.notOk('group' in controller.params, 'grouping is only for revenue');
    });

    test('a bad period is explained, not sent', async function (assert) {
        const controller = this.owner.lookup('controller:analytics/reports');
        controller.from = '2027-03-10';
        controller.to = '2027-03-01';
        assert.strictEqual(controller.periodError, 'The end date must be on or after the start date.');
        controller.to = '2028-06-01';
        assert.strictEqual(controller.periodError, 'Choose a period of 400 days or less.');
        await controller.run.perform();
        assert.strictEqual(this.owner.lookup('service:fetch').calls.length, 0);

        controller.report = 'overdue-and-deposits';
        assert.false(controller.usesPeriod, 'the position now has no period');
        assert.false(controller.canExport, 'export is its own permission');
    });

    test('an unknown report in the address falls back to utilisation with the last 30 days', async function (assert) {
        const controller = this.owner.lookup('controller:analytics/reports');
        controller.report = 'salaries';
        controller.start();
        assert.strictEqual(controller.report, 'utilisation');
        assert.ok(controller.from && controller.to);
        assert.strictEqual(controller.periodError, null);
        await controller.loadFilters.last;
        await controller.run.last;
        assert.deepEqual(controller.classes, ['Compact', 'Economy'], 'each class once, in order');
        assert.strictEqual(this.owner.lookup('service:fetch').calls[0][0], 'analytics/reports/utilisation');
    });

    test('the extension adds the widgets, the vehicle tab and the customer buttons', function (assert) {
        const calls = { widgets: {}, defaults: {}, menu: [], actions: [] };
        const universe = {
            getService(name) {
                if (name === 'widget') {
                    return {
                        registerWidgets: (dashboard, widgets) => (calls.widgets[dashboard] = widgets.map((w) => w.id)),
                        registerDefaultWidgets: (dashboard, widgets) => (calls.defaults[dashboard] = widgets.map((w) => w.id)),
                    };
                }
                if (name === 'resource-view') {
                    return { registerDetailsAction: (extension, resource, button) => calls.actions.push([extension, resource, button.id]) };
                }
                return {
                    registerHeaderMenuItem() {},
                    registerMenuItem: (registry, item) => calls.menu.push([registry, item.slug, item.route]),
                };
            },
        };
        extension.setupExtension(null, universe);

        const all = FIGURE_WIDGETS.map((w) => w.id);
        assert.deepEqual(calls.widgets.rentals, all);
        assert.deepEqual(calls.defaults.rentals, all);
        assert.deepEqual(calls.widgets['fleet-ops'], ['rentals-utilisation-widget', 'rentals-vehicles-out-widget']);
        assert.deepEqual(calls.widgets.dashboard, ['rentals-utilisation-widget', 'rentals-vehicles-out-widget']);
        assert.deepEqual(calls.menu, [['fleet-ops:component:vehicle:details', 'rentals', 'management.vehicles.index.details.virtual']]);
        assert.deepEqual(calls.actions, [
            ['fleet-ops', 'customer', 'rentals-customer-rentals'],
            ['fleet-ops', 'contact', 'rentals-contact-rentals'],
        ]);

        const transitions = [];
        openCustomerRentals({ resource: { id: 'c1' }, owner: { lookup: () => ({ transitionTo: (...args) => transitions.push(args) }) } });
        assert.deepEqual(transitions, [['console.rentals.rentals.index', { queryParams: { customer: 'c1', status: null, page: 1 } }]]);
    });
});
