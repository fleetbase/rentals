import { module, test } from 'qunit';
import {
    CALENDAR_VIEWS,
    DEFAULT_VIEW,
    VIEW_IDS,
    SIDEBAR_WIDTH,
    MIN_SLOT_WIDTH,
    baseOptions,
    dayHead,
    dayRange,
    fittedSlotWidth,
    periodLabel,
    statusLabel,
} from '@fleetbase/rentals-engine/utils/calendar-views';

module('Unit | Utility | calendar-views', function () {
    test('the calendar offers a week with times, and two weeks or a month of days', function (assert) {
        assert.deepEqual(VIEW_IDS, ['week', 'two-weeks', 'month']);
        assert.strictEqual(DEFAULT_VIEW, 'two-weeks');
        assert.strictEqual(CALENDAR_VIEWS.week.view, 'resourceTimelineWeek');
        assert.strictEqual(CALENDAR_VIEWS.week.slotsPerDay, 4);
        assert.deepEqual(CALENDAR_VIEWS['two-weeks'].options, { duration: { weeks: 2 }, columnWidth: 'minmax(4em, 1fr)' });
        assert.deepEqual(CALENDAR_VIEWS.month.options, { duration: { months: 1 }, columnWidth: 'minmax(1.875rem, 1fr)' });
    });

    test('the calendar has no toolbar of its own and starts weeks on Monday', function (assert) {
        const options = baseOptions();

        assert.deepEqual(options.headerToolbar, { start: '', center: '', end: '' });
        assert.strictEqual(options.firstDay, 1);
        assert.strictEqual(options.views.resourceTimelineWeek.slotDuration, '06:00:00');
    });

    test('the week fills the width it has, but its columns never get too narrow to read', function (assert) {
        assert.strictEqual(fittedSlotWidth(SIDEBAR_WIDTH + 2 + 28 * 40), 40);
        assert.strictEqual(fittedSlotWidth(SIDEBAR_WIDTH + 2 + 28 * 40 + 20), 40, 'rounded down so it never overflows');
        assert.strictEqual(fittedSlotWidth(400), MIN_SLOT_WIDTH);
        assert.strictEqual(fittedSlotWidth(undefined), MIN_SLOT_WIDTH);
    });

    test('the period reads as a month name, or as a range of days', function (assert) {
        assert.strictEqual(periodLabel(new Date(2027, 2, 1), new Date(2027, 3, 1), 'en-US'), 'March 2027');

        const range = periodLabel(new Date(2027, 2, 1), new Date(2027, 2, 15), 'en-US');
        assert.ok(range.includes('Mar'), range);
        assert.ok(range.includes('14'), `the last day shown is the 14th: ${range}`);
        assert.notOk(range.includes('15'), range);

        assert.strictEqual(periodLabel(null, new Date()), '');
        assert.strictEqual(periodLabel(new Date('x'), new Date()), '');
    });

    test('a day column shows its weekday above its day of the month', function (assert) {
        const { html } = dayHead(new Date(2027, 2, 1, 23, 30));

        assert.ok(html.includes('class="rentals-col-day">1<'), html);
        assert.ok(/rentals-col-weekday">[^<]+</.test(html), html);
        assert.strictEqual(html.match(/rentals-col-weekday">([^<]+)</)[1], new Intl.DateTimeFormat(undefined, { weekday: 'short' }).format(new Date(2027, 2, 1, 12)), 'a Monday');
    });

    test('a Fleet-Ops status reads as words', function (assert) {
        assert.strictEqual(statusLabel('in_service'), 'In service');
        assert.strictEqual(statusLabel('reserved'), 'Reserved');
        assert.strictEqual(statusLabel(null), '');
    });

    test('a bar names the days it covers, the end being exclusive', function (assert) {
        const range = dayRange(new Date(2027, 2, 16), new Date(2027, 2, 19), 'en-US');
        assert.ok(range.includes('16') && range.includes('18') && !range.includes('19'), range);
        assert.strictEqual(dayRange(new Date(2027, 2, 16), new Date(2027, 2, 16)), '');
        assert.strictEqual(dayRange(null, new Date()), '');
    });
});
