import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import { distanceUnits, ratePlanStatuses } from '@fleetbase/rentals-engine/utils/options';

module('Unit | Utility | options', function (hooks) {
    setupTest(hooks);
    setupIntl(hooks, 'en-us');

    test('menus show words, and send the stored values', function (assert) {
        const intl = this.owner.lookup('service:intl');

        assert.deepEqual(distanceUnits(intl), [
            { value: 'km', label: 'Kilometres' },
            { value: 'mi', label: 'Miles' },
        ]);
        assert.deepEqual(ratePlanStatuses(intl), [
            { value: 'active', label: 'Active' },
            { value: 'inactive', label: 'Inactive' },
        ]);
    });
});
