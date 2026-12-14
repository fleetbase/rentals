import defaultCurrency from '@fleetbase/rentals-engine/utils/default-currency';
import { module, test } from 'qunit';

const userWith = (whois) => ({ getOption: (key) => (key === 'whois' ? whois : undefined) });

module('Unit | Utility | default-currency', function () {
    test('it uses the currency the geo lookup names', function (assert) {
        assert.strictEqual(defaultCurrency(userWith({ currency: { code: 'sgd ' } })), 'SGD');
    });

    test('it falls back to USD when the lookup names no usable currency', function (assert) {
        assert.strictEqual(defaultCurrency(userWith({ currency: { code: '' } })), 'USD');
        assert.strictEqual(defaultCurrency(userWith({ currency: { code: 'US' } })), 'USD');
        assert.strictEqual(defaultCurrency(userWith({ currency: {} })), 'USD');
        assert.strictEqual(defaultCurrency(userWith(null)), 'USD');
        assert.strictEqual(defaultCurrency({}), 'USD');
        assert.strictEqual(defaultCurrency(undefined), 'USD');
    });
});
