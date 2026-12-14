/**
 * Times for the new-rental form: sensible defaults, quick durations and a readable length.
 */

const HOUR = 60 * 60 * 1000;
const DAY = 24 * HOUR;

/** The quick lengths offered under the return time, in hours. */
export const QUICK_DURATIONS = [
    { id: '1d', hours: 24 },
    { id: '2d', hours: 48 },
    { id: '3d', hours: 72 },
    { id: '1w', hours: 168 },
    { id: '2w', hours: 336 },
    { id: '30d', hours: 720 },
];

const toDate = (value) => {
    if (!value) {
        return null;
    }

    const date = value instanceof Date ? value : new Date(value);

    return isNaN(date.getTime()) ? null : date;
};

/**
 * The next whole hour after `now`, at least half an hour away, so a new rental starts at
 * a time someone can still meet.
 *
 * @param {Date} [now]
 * @returns {Date}
 */
export function nextPickup(now = new Date()) {
    const start = new Date(now.getTime() + 30 * 60 * 1000);
    start.setMinutes(0, 0, 0);
    start.setHours(start.getHours() + 1);

    return start;
}

/**
 * @param {Date|String} start
 * @param {Number} hours
 * @returns {Date|null}
 */
export function addHours(start, hours) {
    const date = toDate(start);

    return date ? new Date(date.getTime() + hours * HOUR) : null;
}

/**
 * Whether two times make a rental: both set, and the return after the pick-up.
 */
export function isValidPeriod(start, end) {
    const from = toDate(start);
    const to = toDate(end);

    return Boolean(from && to && to > from);
}

/**
 * How long a rental lasts, in whole days and the hours left over, e.g. { days: 3, hours: 2 }.
 *
 * @returns {Object|null}
 */
export function rentalLength(start, end) {
    if (!isValidPeriod(start, end)) {
        return null;
    }

    const minutes = Math.round((toDate(end) - toDate(start)) / 60000);
    const totalHours = Math.ceil(minutes / 60);

    return { days: Math.floor(totalHours / 24), hours: totalHours % 24 };
}

/**
 * A length people can read, e.g. "3 days 2 hours".
 *
 * @param {Object} intl the intl service
 * @param {Object|null} length from `rentalLength`
 * @returns {String|null}
 */
export function describeLength(intl, length) {
    if (!length) {
        return null;
    }

    const parts = [];
    if (length.days) {
        parts.push(intl.t('rentals.form.days', { count: length.days }));
    }
    if (length.hours || !length.days) {
        parts.push(intl.t('rentals.form.hours', { count: length.hours }));
    }

    return parts.join(' ');
}

/**
 * Which quick duration the period matches, if any.
 *
 * @returns {String|null}
 */
export function matchingDuration(start, end) {
    if (!isValidPeriod(start, end)) {
        return null;
    }

    const hours = (toDate(end) - toDate(start)) / HOUR;

    return QUICK_DURATIONS.find((duration) => duration.hours === hours)?.id ?? null;
}

/**
 * A query-param time from the calendar, e.g. `2027-03-01T10:00:00.000Z`.
 *
 * @returns {Date|null}
 */
export function parseTime(value) {
    return toDate(value);
}

export { DAY, HOUR };
