import { module, test } from 'qunit';
import buildNavigation, { NAVIGATION } from '@fleetbase/rentals-engine/utils/navigation';

const t = (key) => key;
const all = () => true;
const ids = (items) => items.map((item) => item.id);

module('Unit | Utility | navigation', function () {
    test('the sidebar is the eight items of the plan, in order', function (assert) {
        const items = buildNavigation({ t, can: all });

        assert.deepEqual(ids(items), ['today', 'calendar', 'rentals', 'fleet', 'rate-plans', 'renters', 'analytics', 'settings']);
        assert.deepEqual(ids(items.find((item) => item.id === 'analytics').children), ['analytics-dashboard', 'analytics-reports', 'analytics-custom-reports']);
    });

    test('items are translated and routed inside the mounted engine', function (assert) {
        const [today] = buildNavigation({ t, can: all });

        assert.deepEqual(today, {
            id: 'today',
            label: 'rentals.menu.today.label',
            description: 'rentals.menu.today.description',
            icon: 'sun',
            route: 'console.rentals.today',
        });

        const analytics = buildNavigation({ t, can: all, mount: 'app.rentals' }).find((item) => item.id === 'analytics');

        assert.strictEqual(analytics.route, undefined, 'a group has no route of its own');
        assert.strictEqual(analytics.children[0].route, 'app.rentals.analytics.dashboard');
    });

    test('items the user may not see are left out', function (assert) {
        const can = (permission) => !['rentals see settings', 'rentals see rental-rate-plan', 'iam list report'].includes(permission);
        const items = buildNavigation({ t, can });

        assert.deepEqual(ids(items), ['today', 'calendar', 'rentals', 'fleet', 'renters', 'analytics']);
        assert.deepEqual(ids(items.find((item) => item.id === 'analytics').children), ['analytics-dashboard', 'analytics-reports']);
    });

    test('a group with nothing visible in it is dropped', function (assert) {
        const group = [
            { id: 'analytics', icon: 'chart-line', children: [{ id: 'analytics-custom-reports', icon: 'table-columns', route: 'analytics.custom-reports', permission: 'iam list report' }] },
        ];

        assert.deepEqual(buildNavigation({ t, can: () => false, items: group }), []);
        assert.deepEqual(buildNavigation({ t, can: () => false }), []);
    });

    test('every item has an icon, and a route or children', function (assert) {
        const check = (items) => {
            for (const item of items) {
                assert.ok(item.icon, `${item.id} has an icon`);
                assert.ok(item.route || item.children, `${item.id} leads somewhere`);
                if (item.children) {
                    check(item.children);
                }
            }
        };

        check(NAVIGATION);
    });
});
