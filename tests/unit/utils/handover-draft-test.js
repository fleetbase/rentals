import { module, test } from 'qunit';
import HandoverDraft, { DamageDraft, FUEL_EIGHTHS } from '@fleetbase/rentals-engine/utils/handover-draft';

module('Unit | Utility | handover-draft', function () {
    test('a check-out starts with the checklist ticked and lists everything still needed', function (assert) {
        const draft = new HandoverDraft('check-out', { checklistItems: ['Spare tyre', 'Jack'], signerName: 'Ada Lovelace' });

        assert.true(draft.isCheckOut);
        assert.deepEqual(draft.checklist, { 'Spare tyre': true, Jack: true });
        assert.strictEqual(draft.signer_name, 'Ada Lovelace');
        assert.deepEqual(draft.missing, ['odometer', 'fuel', 'licence', 'customer-signature', 'staff-signature']);
        assert.false(draft.isReady);

        draft.odometer = 12000;
        draft.fuel_eighths = 0;
        draft.licence_checked = true;
        draft.customer_signature = 'data:image/png;base64,AAA';
        draft.staff_signature = 'data:image/png;base64,BBB';
        assert.deepEqual(draft.missing, []);
        assert.true(draft.isReady);

        draft.signer_name = '  ';
        assert.deepEqual(draft.missing, ['signer']);
    });

    test('a check-out needs a renter whose licence lasts the rental', function (assert) {
        assert.deepEqual(new HandoverDraft('check-out', { hasRenter: false }).missing.slice(0, 1), ['renter']);
        assert.deepEqual(new HandoverDraft('check-out', { licenceRunsOut: true }).missing.slice(0, 1), ['licence-runs-out']);
        assert.notOk(new HandoverDraft('check-in', { hasRenter: false, licenceRunsOut: true }).missing.includes('renter'));
    });

    test('a check-in starts with the checklist unticked, needs no signature, and cannot read below check-out', function (assert) {
        const draft = new HandoverDraft('check-in', { checklistItems: ['Spare tyre'], minOdometer: 12000 });

        assert.deepEqual(draft.checklist, { 'Spare tyre': false });
        assert.deepEqual(draft.missing, ['odometer', 'fuel']);

        draft.odometer = 11999;
        draft.fuel_eighths = 8;
        assert.true(draft.odometerBelow);
        assert.deepEqual(draft.missing, ['odometer-below']);

        draft.odometer = 12000;
        assert.true(draft.isReady);

        draft.signer_name = '';
        draft.customer_signature = 'data:image/png;base64,AAA';
        assert.deepEqual(draft.missing, ['signer'], 'a signature needs a name');
    });

    test('damage rows left empty are dropped; a filled one needs a place', function (assert) {
        const draft = new HandoverDraft('check-in');
        draft.odometer = 1;
        draft.fuel_eighths = 4;
        const blank = draft.addDamage();
        const scratch = draft.addDamage();

        assert.true(blank.isBlank);
        assert.true(draft.isReady);

        scratch.description = 'Scratch';
        assert.deepEqual(draft.missing, ['damage-area']);

        scratch.area = ' Door ';
        scratch.estimated_cost = 4000;
        scratch.chargeable = true;
        scratch.photos = [{ uuid: 'p2' }];
        draft.photos = [{ uuid: 'p1' }];

        assert.deepEqual(draft.payload().damages, [{ area: 'Door', description: 'Scratch', severity: 'minor', estimated_cost: 4000, chargeable: true, photo_uuids: ['p2'] }]);
        assert.deepEqual(draft.previewPayload(), { odometer: 1, fuel_eighths: 4, damages: draft.payload().damages });
        assert.deepEqual(
            draft.allPhotos.map((photo) => photo.uuid),
            ['p1', 'p2']
        );

        draft.removeDamage(scratch);
        assert.deepEqual(draft.damages, [blank]);
    });

    test('a damage is charged only when it has a cost', function (assert) {
        const damage = new DamageDraft();
        damage.area = 'Mirror';
        damage.chargeable = true;

        assert.false(damage.toJSON().chargeable);
        assert.strictEqual(damage.toJSON().description, null);
        assert.notStrictEqual(new DamageDraft().key, damage.key);
    });

    test('the payload carries the licence check at check-out only', function (assert) {
        const out = new HandoverDraft('check-out', { checklistItems: ['Jack'] });
        out.setChecklist('Jack', false);
        out.notes = '  Child seat  ';
        out.licence_checked = true;

        assert.deepEqual(out.payload(), {
            odometer: null,
            fuel_eighths: null,
            checklist: { Jack: false },
            notes: 'Child seat',
            photo_uuids: [],
            damages: [],
            signer_name: null,
            customer_signature: null,
            staff_signature: null,
            licence_checked: true,
        });
        assert.notOk('licence_checked' in new HandoverDraft('check-in').payload());
        assert.deepEqual(FUEL_EIGHTHS, [0, 1, 2, 3, 4, 5, 6, 7, 8]);
    });
});
