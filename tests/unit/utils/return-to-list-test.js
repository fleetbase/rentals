import returnToList from '@fleetbase/rentals-engine/utils/return-to-list';
import { module, test } from 'qunit';

const aborted = () => Promise.reject(Object.assign(new Error('TransitionAborted'), { name: 'TransitionAborted' }));

function routerStub({ refresh = () => Promise.resolve(), transitionTo = () => Promise.resolve() } = {}) {
    const calls = [];
    return {
        calls,
        refresh: () => {
            calls.push('refresh');
            return refresh();
        },
        transitionTo: (name) => {
            calls.push(`transitionTo ${name}`);
            return transitionTo();
        },
    };
}

module('Unit | Utility | return-to-list', function () {
    test('it goes to the list, reloading first only when asked', async function (assert) {
        const plain = routerStub();
        await returnToList(plain, 'console.rentals.fleet.index');
        assert.deepEqual(plain.calls, ['transitionTo console.rentals.fleet.index']);

        const refreshed = routerStub();
        await returnToList(refreshed, 'console.rentals.fleet.index', { refresh: true });
        assert.deepEqual(refreshed.calls, ['refresh', 'transitionTo console.rentals.fleet.index']);
    });

    test('a superseded transition is not an error, and the list is still requested', async function (assert) {
        const router = routerStub({ refresh: aborted, transitionTo: aborted });
        await returnToList(router, 'console.rentals.rate-plans.index', { refresh: true });
        assert.deepEqual(router.calls, ['refresh', 'transitionTo console.rentals.rate-plans.index']);
    });

    test('any other routing error still surfaces', async function (assert) {
        const router = routerStub({ transitionTo: () => Promise.reject(new Error('boom')) });
        await assert.rejects(returnToList(router, 'console.rentals.rate-plans.index'), /boom/);
    });
});
