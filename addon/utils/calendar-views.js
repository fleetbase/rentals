/**
 * The calendar's periods, its own toolbar label and the column width that fills the screen.
 *
 * Week shows the time of day in six-hour columns, so a pick-up at 10:00 sits where it
 * happens. Two weeks and Month show one column per day and stretch to the width they have.
 */

export const DEFAULT_VIEW = 'two-weeks';

export const CALENDAR_VIEWS = {
    week: {
        view: 'resourceTimelineWeek',
        options: { duration: { weeks: 1 }, columnWidth: undefined },
        slotsPerDay: 4,
    },
    'two-weeks': {
        view: 'resourceTimelineMonth',
        options: { duration: { weeks: 2 }, columnWidth: 'minmax(4em, 1fr)' },
        slotsPerDay: null,
    },
    month: {
        view: 'resourceTimelineMonth',
        // 31 days fit a laptop screen without scrolling sideways.
        options: { duration: { months: 1 }, columnWidth: 'minmax(1.875rem, 1fr)' },
        slotsPerDay: null,
    },
};

export const VIEW_IDS = Object.keys(CALENDAR_VIEWS);

/** Width of the vehicle column, in pixels. Kept in step with `.rentals-calendar .ec-sidebar` in the CSS. */
export const SIDEBAR_WIDTH = 224;

/** The narrowest a six-hour column may be and still show its label. */
export const MIN_SLOT_WIDTH = 30;

/**
 * The options the calendar starts with: labels the console's way, readable time slots in
 * the week view, and its own toolbar switched off (the console's header holds the controls).
 */
export function baseOptions() {
    return {
        headerToolbar: { start: '', center: '', end: '' },
        firstDay: 1,
        selectMinDistance: 5,
        dayMaxEvents: false,
        views: {
            resourceTimelineWeek: {
                slotDuration: '06:00:00',
                slotLabelInterval: '06:00:00',
                slotLabelFormat: { hour: 'numeric' },
                dayHeaderFormat: { weekday: 'short', month: 'short', day: 'numeric' },
            },
            resourceTimelineMonth: {
                dayHeaderFormat: dayHead,
            },
        },
    };
}

const weekdayFormat = new Intl.DateTimeFormat(undefined, { weekday: 'short', timeZone: 'UTC' });

/**
 * A day column's head: the weekday above the day of the month, e.g. "Mon" over "14".
 *
 * @param {Date} date
 * @returns {Object} calendar content
 */
export function dayHead(date) {
    // The weekday is worked out from the same day number shown, so the two always agree.
    const day = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()));

    return { html: `<span class="rentals-col-weekday">${weekdayFormat.format(day)}</span><span class="rentals-col-day">${date.getDate()}</span>` };
}

/**
 * The days a bar covers, e.g. "Dec 16 – 18"; `end` is exclusive.
 *
 * @param {Date} start
 * @param {Date} end
 * @param {String} [locale]
 * @returns {String}
 */
export function dayRange(start, end, locale = undefined) {
    if (!(start instanceof Date) || !(end instanceof Date) || isNaN(start) || isNaN(end) || end <= start) {
        return '';
    }

    const day = (date) => new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()));

    return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).formatRange(day(start), day(new Date(end.getTime() - 1)));
}

/**
 * A Fleet-Ops vehicle status in words: `in_service` reads "In service".
 *
 * @param {String} status
 * @returns {String}
 */
export function statusLabel(status) {
    const words = String(status ?? '')
        .replace(/[_-]+/g, ' ')
        .trim();

    return words ? words.charAt(0).toUpperCase() + words.slice(1) : '';
}

/**
 * The width a six-hour column needs for the week to fill `available` pixels.
 *
 * @param {Number} available the width of the calendar's body
 * @param {Number} [days]
 * @param {Number} [slotsPerDay]
 * @returns {Number}
 */
export function fittedSlotWidth(available, days = 7, slotsPerDay = 4) {
    const width = Math.floor((Number(available) - SIDEBAR_WIDTH - 2) / (days * slotsPerDay));

    return Math.max(MIN_SLOT_WIDTH, Number.isFinite(width) ? width : MIN_SLOT_WIDTH);
}

/**
 * The toolbar's label for a period: "March 2027" for a calendar month, "1 – 14 Mar 2027"
 * for anything else. `end` is exclusive, as the calendar gives it.
 *
 * @param {Date} start
 * @param {Date} end
 * @param {String} [locale]
 * @returns {String}
 */
export function periodLabel(start, end, locale = undefined) {
    if (!(start instanceof Date) || !(end instanceof Date) || isNaN(start) || isNaN(end)) {
        return '';
    }

    const last = new Date(end.getTime() - 1);
    const wholeMonth = start.getDate() === 1 && last.getMonth() === start.getMonth() && new Date(end).getDate() === 1;
    // Read as calendar days, the same way the day columns are, whatever zone Intl assumes.
    const day = (date) => new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()));

    if (wholeMonth) {
        return new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(day(start));
    }

    return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }).formatRange(day(start), day(last));
}
