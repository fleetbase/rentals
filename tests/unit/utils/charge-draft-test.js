import { module, test } from 'qunit';
import ChargeDraft, { MANUAL_CHARGE_TYPES } from '@fleetbase/rentals-engine/utils/charge-draft';
import closingFigures from '@fleetbase/rentals-engine/utils/closing';

module('Unit | Utility | charge-draft and closing', function () {
    test('a new draft needs a price and a quantity, and gives its amount before tax', function (assert) {
        const draft = new ChargeDraft();
        assert.true(draft.isNew);
        assert.deepEqual(draft.problems, ['price']);

        draft.unit_price = 1250;
        draft.quantity = '2';
        assert.true(draft.isValid);
        assert.strictEqual(draft.amount, 2500);

        draft.quantity = '0';
        draft.tax_rate = '120';
        assert.deepEqual(draft.problems, ['quantity', 'tax']);
    });

    test('a discount takes money off, and an existing discount is edited without its minus sign', function (assert) {
        const draft = ChargeDraft.from({ uuid: 'c1', type: 'discount', description: 'Loyalty', quantity: 1, unit_price: -1000, tax_rate: null });

        assert.false(draft.isNew);
        assert.strictEqual(draft.unit_price, 1000);
        assert.strictEqual(draft.tax_rate, '');
        assert.strictEqual(draft.amount, -1000);
        assert.deepEqual(draft.toJSON(), { type: 'discount', description: 'Loyalty', quantity: 1, unit_price: 1000, tax_rate: null });
    });

    test('a preset starts a draft with its price and tax, and an empty description is sent as null', function (assert) {
        const draft = ChargeDraft.fromPreset({ type: 'extra', description: 'Child seat', unit_price: 1500, tax_rate: 20 });
        assert.strictEqual(draft.description, 'Child seat');
        assert.strictEqual(draft.tax_rate, '20');
        assert.strictEqual(draft.toJSON().tax_rate, 20);

        draft.description = '   ';
        assert.strictEqual(draft.toJSON().description, null);
        assert.deepEqual(MANUAL_CHARGE_TYPES, ['extra', 'damage', 'cleaning', 'fine', 'toll', 'discount']);
    });

    test('closing figures follow the deposit decision', function (assert) {
        const rental = { unbilled_total: 15500, deposit_held: 20000 };

        assert.deepEqual(closingFigures(rental, 'apply'), { invoice: 15500, held: 20000, applied: 15500, balance: 0, refund: 0, stillHeld: 4500, needsDecision: true });
        assert.deepEqual(closingFigures(rental, 'refund'), { invoice: 15500, held: 20000, applied: 0, balance: 15500, refund: 20000, stillHeld: 0, needsDecision: true });
        assert.deepEqual(closingFigures(rental, 'hold'), { invoice: 15500, held: 20000, applied: 0, balance: 15500, refund: 0, stillHeld: 20000, needsDecision: true });

        const small = closingFigures({ unbilled_total: 30000, deposit_held: 10000 }, 'apply');
        assert.strictEqual(small.applied, 10000, 'the deposit pays only what it covers');
        assert.strictEqual(small.balance, 20000);

        assert.false(closingFigures({ unbilled_total: 500 }, null).needsDecision, 'no deposit, no decision');
        assert.strictEqual(closingFigures({ unbilled_total: -200 }, null).invoice, 0);
    });
});
