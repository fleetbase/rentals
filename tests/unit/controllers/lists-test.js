import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import RentalsIndexController, { STATUS_TABS } from '@fleetbase/rentals-engine/controllers/rentals/index';
import RentersIndexController, { VERIFIED_TABS } from '@fleetbase/rentals-engine/controllers/renters/index';

const rental = (status) => ({
    status,
    get isQuote() {
        return status === 'quote';
    },
    get isOpen() {
        return status === 'quote' || status === 'reserved';
    },
    get isReserved() {
        return status === 'reserved';
    },
    get isActive() {
        return status === 'active';
    },
});

module('Unit | Controller | rentals and renters lists', function (hooks) {
    setupTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        const calls = (this.calls = []);
        const transition = { create: () => calls.push('create'), view: () => calls.push('view'), edit: () => calls.push('edit') };
        this.owner.register(
            'service:rental-actions',
            class extends Service {
                transition = transition;
                refresh() {}
                confirm(record) {
                    calls.push(['confirm', record.status]);
                }
                deleteQuote(record, options) {
                    calls.push(['delete', record.status, options]);
                }
            }
        );
        this.owner.register(
            'service:rental-renter-profile-actions',
            class extends Service {
                transition = transition;
                refresh() {}
                deleteProfile(record) {
                    calls.push(['delete-profile', record]);
                }
            }
        );
        this.owner.register('service:table-context', class extends Service {});
        this.owner.register('service:abilities', class extends Service {});
        this.owner.register('controller:test-rentals', RentalsIndexController);
        this.owner.register('controller:test-renters', RentersIndexController);
    });

    test('the rentals list filters by status tab, with no-shows under cancelled', function (assert) {
        const controller = this.owner.lookup('controller:test-rentals');

        assert.deepEqual(
            STATUS_TABS.map((tab) => tab.status),
            [null, 'quote', 'reserved', 'active', 'returned', 'cancelled,no_show']
        );
        assert.deepEqual(
            controller.statusTabs.map((tab) => [tab.label, tab.active]),
            [
                ['All', true],
                ['Quotes', false],
                ['Reserved', false],
                ['On rent', false],
                ['Returned', false],
                ['Cancelled', false],
            ]
        );

        controller.page = 3;
        controller.showStatus(controller.statusTabs[5]);
        assert.strictEqual(controller.status, 'cancelled,no_show');
        assert.strictEqual(controller.page, 1);
        assert.true(controller.statusTabs[5].active);
    });

    test('a rental row offers only the actions its status allows', function (assert) {
        const controller = this.owner.lookup('controller:test-rentals');
        const actions = controller.columns.find((column) => column.id === 'row-actions').actions;
        const visible = (record) => actions.filter((item) => !item.isVisible || item.isVisible(record)).map((item) => item.id ?? 'separator');

        assert.deepEqual(visible(rental('quote')), ['view', 'edit', 'confirm', 'separator', 'delete']);
        assert.deepEqual(visible(rental('reserved')), ['view', 'edit', 'check-out']);
        assert.deepEqual(visible(rental('active')), ['view', 'check-in']);
        assert.deepEqual(visible(rental('cancelled')), ['view']);

        actions.find((item) => item.id === 'confirm').fn(rental('quote'));
        actions.find((item) => item.id === 'delete').fn(rental('quote'));
        controller.actionButtons.find((button) => button.id === 'create').onClick();
        assert.deepEqual(this.calls, [['confirm', 'quote'], ['delete', 'quote', { taskOptions: { refresh: true } }], 'create']);
        assert.deepEqual(
            controller.columns.map((column) => column.label),
            ['Rental', 'Status', 'Customer', 'Vehicle', 'Pick-up', 'Return due', 'Total', null]
        );
    });

    test('the renters list filters by verification', function (assert) {
        const controller = this.owner.lookup('controller:test-renters');

        assert.deepEqual(
            VERIFIED_TABS.map((tab) => tab.verified),
            [null, 'true', 'false']
        );
        controller.showTab(controller.tabs[2]);
        assert.strictEqual(controller.verified, 'false');
        assert.deepEqual(
            controller.tabs.map((tab) => [tab.label, tab.active]),
            [
                ['All', false],
                ['Checked', false],
                ['Not checked', true],
            ]
        );
        assert.ok(controller.columns.length > 2);
    });
});
