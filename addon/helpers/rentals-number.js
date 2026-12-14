import { helper } from '@ember/component/helper';

/** A whole number with the reader's thousands separators, e.g. 12,000; empty when missing. */
export function rentalsNumber([value]) {
    if (value === null || value === undefined || value === '' || Number.isNaN(Number(value))) {
        return '';
    }

    return Number(value).toLocaleString();
}

export default helper(rentalsNumber);
