/**
 * What closing a rental will do with the money, worked out the way the server does it: the
 * lines not yet invoiced make the invoice, a held deposit put towards it pays up to its total,
 * and whatever of the deposit is left is refunded or stays held.
 *
 * @param {Object} rental { unbilled_total, deposit_held }
 * @param {String|null} decision refund, apply or hold
 */
export default function closingFigures(rental, decision) {
    const invoice = Math.max(0, Number(rental?.unbilled_total) || 0);
    const held = Math.max(0, Number(rental?.deposit_held) || 0);
    const applied = decision === 'apply' ? Math.min(held, invoice) : 0;
    const left = held - applied;

    return {
        invoice,
        held,
        applied,
        balance: invoice - applied,
        refund: decision === 'refund' ? held : 0,
        stillHeld: decision === 'refund' ? 0 : left,
        needsDecision: held > 0,
    };
}
