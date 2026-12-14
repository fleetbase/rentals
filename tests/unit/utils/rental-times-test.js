import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import { QUICK_DURATIONS, nextPickup, addHours, isValidPeriod, rentalLength, describeLength, matchingDuration, parseTime, HOUR, DAY } from '@fleetbase/rentals-engine/utils/rental-times';

const at = (day, hour = 0, minute = 0) => new Date(Date.UTC(2027, 2, day, hour, minute));

module('Unit | Utility | rental-times', function (hooks) {
    setupTest(hooks);
    setupIntl(hooks, 'en-us');

    test('a new rental starts on a whole hour at least half an hour away', function (assert) {
        const now = new Date(2027, 2, 1, 9, 10);
        assert.deepEqual(nextPickup(now), new Date(2027, 2, 1, 10, 0));

        const late = new Date(2027, 2, 1, 9, 40);
        assert.deepEqual(nextPickup(late), new Date(2027, 2, 1, 11, 0));
        assert.ok(nextPickup() > new Date());
    });

    test('times add up, and a period needs a return after its pick-up', function (assert) {
        assert.deepEqual(addHours(at(1, 10), 26), at(2, 12));
        assert.deepEqual(addHours(at(1, 10).toISOString(), 1), at(1, 11));
        assert.strictEqual(addHours(null, 1), null);
        assert.strictEqual(addHours('not a time', 1), null);

        assert.true(isValidPeriod(at(1), at(2)));
        assert.false(isValidPeriod(at(2), at(1)));
        assert.false(isValidPeriod(at(1), at(1)));
        assert.false(isValidPeriod(null, at(1)));
        assert.strictEqual(HOUR * 24, DAY);
    });

    test('a length is whole days and the hours left over, a part hour counting as an hour', function (assert) {
        assert.deepEqual(rentalLength(at(1, 10), at(4, 12)), { days: 3, hours: 2 });
        assert.deepEqual(rentalLength(at(1, 10), at(1, 10, 20)), { days: 0, hours: 1 });
        assert.strictEqual(rentalLength(at(4), at(1)), null);
    });

    test('a length reads as people say it', function (assert) {
        const intl = this.owner.lookup('service:intl');

        assert.strictEqual(describeLength(intl, { days: 3, hours: 2 }), '3 days 2 hours');
        assert.strictEqual(describeLength(intl, { days: 1, hours: 0 }), '1 day');
        assert.strictEqual(describeLength(intl, { days: 0, hours: 1 }), '1 hour');
        assert.strictEqual(describeLength(intl, null), null);
    });

    test('a period that is exactly a quick duration is recognised', function (assert) {
        assert.deepEqual(
            QUICK_DURATIONS.map((duration) => duration.id),
            ['1d', '2d', '3d', '1w', '2w', '30d']
        );
        assert.strictEqual(matchingDuration(at(1, 10), at(8, 10)), '1w');
        assert.strictEqual(matchingDuration(at(1, 10), at(8, 11)), null);
        assert.strictEqual(matchingDuration(at(8), at(1)), null);
    });

    test('a query-param time is read, and a bad one ignored', function (assert) {
        assert.deepEqual(parseTime('2027-03-01T10:00:00.000Z'), at(1, 10));
        assert.strictEqual(parseTime('soon'), null);
        assert.strictEqual(parseTime(undefined), null);
    });
});
