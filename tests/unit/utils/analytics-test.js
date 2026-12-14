import { module, test } from 'qunit';
import { periodBounds, dateInputValue, parseDateInput, endOfToday, PERIODS } from '@fleetbase/rentals-engine/utils/analytics-period';
import { toCsv, escape, plainValue } from '@fleetbase/rentals-engine/utils/report-csv';

module('Unit | Utility | analytics period and report CSV', function () {
    const now = new Date(2027, 2, 15, 10, 30); // 15 March 2027, local time

    test('each period runs to the end of today, or covers whole months and years', function (assert) {
        const span = (id) => {
            const { from, to } = periodBounds(id, now);
            return [dateInputValue(from), dateInputValue(to)];
        };
        assert.deepEqual(span('7d'), ['2027-03-09', '2027-03-16'], 'seven days including today');
        assert.deepEqual(span('30d'), ['2027-02-14', '2027-03-16'], 'thirty days including today');
        assert.deepEqual(span('90d'), ['2026-12-16', '2027-03-16']);
        assert.deepEqual(span('this-month'), ['2027-03-01', '2027-04-01']);
        assert.deepEqual(span('last-month'), ['2027-02-01', '2027-03-01'], 'across a month boundary');
        assert.deepEqual(span('this-year'), ['2027-01-01', '2028-01-01']);
        assert.deepEqual(span('unknown'), span('30d'), 'an unknown period is the last 30 days');
        assert.strictEqual(PERIODS.length, 6);
    });

    test('a date input value is read in the browser time zone', function (assert) {
        assert.strictEqual(parseDateInput('2027-03-01').getDate(), 1);
        assert.strictEqual(parseDateInput('2027-03-01').getHours(), 0);
        assert.strictEqual(parseDateInput('1 March'), null);
        assert.strictEqual(parseDateInput(null), null);
        assert.strictEqual(dateInputValue(new Date('nonsense')), '');
        assert.strictEqual(endOfToday(now).getHours(), 23);
    });

    test('the CSV quotes what needs quoting and neutralises formulas', function (assert) {
        assert.strictEqual(escape('Smith, Jane'), '"Smith, Jane"');
        assert.strictEqual(escape('He said "no"'), '"He said ""no"""');
        assert.strictEqual(escape('=HYPERLINK("x")'), '"\'=HYPERLINK(""x"")"');
        assert.strictEqual(escape('-12.50 USD'), '-12.50 USD', 'a negative amount is left alone');
        assert.strictEqual(escape(null), '');
    });

    test('a table becomes CSV with money in major units and its currency', function (assert) {
        const columns = [
            { key: 'number', type: 'text', label: 'Rental' },
            { key: 'gross', type: 'money', label: 'Total' },
            { key: 'waived', type: 'boolean', label: 'Waived' },
        ];
        const rows = [
            { number: 'RN-00001', gross: 12345, currency: 'USD', waived: false },
            { number: 'RN-00002', gross: -500, currency: 'USD', waived: true },
        ];
        assert.strictEqual(toCsv(columns, rows), 'Rental,Total,Waived\r\nRN-00001,123.45 USD,No\r\nRN-00002,-5.00 USD,Yes');
        assert.strictEqual(plainValue(null, columns[0]), '');
    });
});
