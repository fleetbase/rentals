/** The periods offered above the analytics dashboard and the reports, newest first. */
export const PERIODS = ['7d', '30d', '90d', 'this-month', 'last-month', 'this-year'];

/**
 * The bounds of a period in the browser's time zone: { from, to } as Dates, `to` exclusive.
 * Day counts end at the end of today, so today's rentals are included.
 *
 * @param {String} period one of PERIODS
 * @param {Date} [now]
 */
export function periodBounds(period, now = new Date()) {
    // Calendar arithmetic, not milliseconds, so a daylight-saving change keeps whole days.
    const day = (offset) => new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset);
    const tomorrow = day(1);

    switch (period) {
        case '7d':
            return { from: day(-6), to: tomorrow };
        case '90d':
            return { from: day(-89), to: tomorrow };
        case 'this-month':
            return { from: new Date(now.getFullYear(), now.getMonth(), 1), to: new Date(now.getFullYear(), now.getMonth() + 1, 1) };
        case 'last-month':
            return { from: new Date(now.getFullYear(), now.getMonth() - 1, 1), to: new Date(now.getFullYear(), now.getMonth(), 1) };
        case 'this-year':
            return { from: new Date(now.getFullYear(), 0, 1), to: new Date(now.getFullYear() + 1, 0, 1) };
        case '30d':
        default:
            return { from: day(-29), to: tomorrow };
    }
}

/** YYYY-MM-DD for a date input, in the browser's time zone. */
export function dateInputValue(date) {
    if (!(date instanceof Date) || isNaN(date)) {
        return '';
    }
    const pad = (value) => String(value).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** A date input's value as the start of that day, in the browser's time zone. */
export function parseDateInput(value) {
    if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return null;
    }
    const [year, month, day] = value.split('-').map(Number);
    return new Date(year, month - 1, day);
}

/** The end of the browser's day, for "due today". */
export function endOfToday(now = new Date()) {
    return new Date(now.getFullYear(), now.getMonth(), now.getDate(), 23, 59, 59, 999);
}
