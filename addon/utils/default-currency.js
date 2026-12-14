/**
 * The currency a new record starts in: the geo lookup's currency when it names one, else USD.
 * The lookup can answer with an empty code, so `??` is not enough here.
 *
 * @param {Object} currentUser the current-user service
 * @return {String} a three-letter currency code
 */
export default function defaultCurrency(currentUser) {
    const code = currentUser?.getOption?.('whois')?.currency?.code;

    return typeof code === 'string' && code.trim().length === 3 ? code.trim().toUpperCase() : 'USD';
}
