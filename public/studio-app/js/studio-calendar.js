/*
 * Meetly Studio compositor (ported from DS AXIS Studio): when the Philippine celebrations fall (Studio.Cal), shared
 * by the Post designer's PH templates and the video editor's Occasions tab.
 *
 * A celebration's `when` is one of:
 *   { md: [month, day] }                fixed date (Christmas: [12, 25])
 *   { nth: [month, weekday, n] }        the nth weekday (0 = Sunday) of a month; n = -1 the last
 *   { after: [month, day, weekday] }    the first weekday on or after a date (Three Kings: the
 *                                       Sunday from January 2 to 8 = [1, 2, 0])
 *   { easter: offset }                  days from Easter Sunday (Ash Wednesday: -46)
 *   { lunar: [month, day] }             the Chinese calendar (the lunar new year: [1, 1])
 *   { hijri: [month, day] }             the Islamic calendar (Eid'l Fitr: [10, 1]); the
 *                                       browser's Umm al-Qura tables, so a day either way
 *                                       of the Philippine proclamation (moon sighting)
 * and `span` (days) for a celebration that lasts (Buwan ng Wika: 31).
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const DAY = 864e5;

    const day0 = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate());

    function nth(y, m, weekday, n) {
        if (n > 0) {
            const first = new Date(y, m - 1, 1);
            return new Date(y, m - 1, 1 + ((weekday - first.getDay() + 7) % 7) + (n - 1) * 7);
        }
        const last = new Date(y, m, 0);
        return new Date(y, m - 1, last.getDate() - ((last.getDay() - weekday + 7) % 7));
    }

    /** Easter Sunday (the Gregorian computus). */
    function easter(y) {
        const a = y % 19, b = Math.floor(y / 100), c = y % 100, d = Math.floor(b / 4), e = b % 4;
        const f = Math.floor((b + 8) / 25), g = Math.floor((b - f + 1) / 3), h = (19 * a + b - d - g + 15) % 30;
        const i = Math.floor(c / 4), k = c % 4, l = (32 + 2 * e + 2 * i - h - k) % 7, m = Math.floor((a + 11 * h + 22 * l) / 451);
        const month = Math.floor((h + l - 7 * m + 114) / 31), dd = ((h + l - 7 * m + 114) % 31) + 1;
        return new Date(y, month - 1, dd);
    }

    // Every day of a Gregorian year in another calendar ("10-1"), made once per calendar and year.
    const years = {};
    function yearOf(cal, y) {
        const key = cal + y;
        if (years[key]) return years[key];
        const days = [];
        try {
            const f = new Intl.DateTimeFormat('en-u-ca-' + cal, { month: 'numeric', day: 'numeric' });
            for (let d = new Date(y, 0, 1); d.getFullYear() === y; d = new Date(d.getFullYear(), d.getMonth(), d.getDate() + 1)) {
                const p = f.formatToParts(d);
                const mm = (p.find((x) => x.type === 'month') || {}).value, dd = (p.find((x) => x.type === 'day') || {}).value;
                days.push(String(mm) + '-' + Number(dd));
            }
        } catch (e) {
            // no such calendar in this browser: these days are not known
        }
        years[key] = days;
        return days;
    }
    /** Every day of year y that is (month, day) in the other calendar (a Hijri date can come twice in one year). */
    function otherCalendar(cal, y, month, dayOf) {
        const want = String(month) + '-' + dayOf;
        const out = [];
        yearOf(cal, y).forEach((v, i) => {
            if (v === want) out.push(new Date(y, 0, 1 + i));
        });
        return out;
    }

    // the lunar new year from the almanac (the browser's Chinese calendar is a day off in some years, like 2027)
    const LUNAR_NEW_YEAR = { 2025: [1, 29], 2026: [2, 17], 2027: [2, 6], 2028: [1, 26], 2029: [2, 13], 2030: [2, 3], 2031: [1, 23], 2032: [2, 11], 2033: [1, 31], 2034: [2, 19], 2035: [2, 8], 2036: [1, 28] };

    /** Every time a celebration falls in year y. */
    function occursAll(c, y) {
        const r = c && c.when;
        if (!r) return [];
        if (r.md) return [new Date(y, r.md[0] - 1, r.md[1])];
        if (r.nth) return [nth(y, r.nth[0], r.nth[1], r.nth[2])];
        if (r.after) {
            const d = new Date(y, r.after[0] - 1, r.after[1]);
            return [new Date(y, r.after[0] - 1, r.after[1] + ((r.after[2] - d.getDay() + 7) % 7))];
        }
        if (r.easter !== undefined) return [new Date(easter(y).getTime() + r.easter * DAY)];
        if (r.lunar) {
            if (r.lunar[0] === 1 && r.lunar[1] === 1 && LUNAR_NEW_YEAR[y]) return [new Date(y, LUNAR_NEW_YEAR[y][0] - 1, LUNAR_NEW_YEAR[y][1])];
            return otherCalendar('chinese', y, r.lunar[0], r.lunar[1]);
        }
        if (r.hijri) return otherCalendar('islamic-umalqura', y, r.hijri[0], r.hijri[1]);
        return [];
    }
    /** When a celebration falls in year y (the first time). */
    const occurs = (c, y) => occursAll(c, y)[0] || null;

    /** The next time it falls (or the one going on now, for one that lasts). */
    function nextOf(c, today) {
        const t = day0(today || new Date());
        for (let y = t.getFullYear() - 1; y <= t.getFullYear() + 1; y++) {
            for (const d of occursAll(c, y)) {
                const end = new Date(d.getTime() + ((c.span || 1) - 1) * DAY);
                if (end >= t) return d;
            }
        }
        return null;
    }

    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const shortDate = (d) => MONTHS[d.getMonth()].slice(0, 3) + ' ' + d.getDate();

    /**
     * When it is, for a list: { date, days (from today), text } with text like
     * "Dec 25 · In 24 days", "Today", "Now" (one that lasts), "About Mar 10" (moon sighting).
     */
    function whenText(d, span, approx, today) {
        if (!d) return null;
        const now = day0(today || new Date());
        const days = Math.round((day0(d) - now) / DAY);
        span = span || 1;
        let text;
        if (days <= 0 && days > -span) text = span > 1 ? 'Now' : 'Today';
        else if (days === 1) text = 'Tomorrow';
        else if (days < 31) text = 'In ' + days + ' days';
        else text = shortDate(d);
        if (approx) text = 'About ' + (days > 1 && days < 31 ? shortDate(d) : text);
        return { date: d, days, text: (days > 1 && days < 31 && !approx ? shortDate(d) + ' · ' : '') + text };
    }

    Studio.Cal = { DAY, MONTHS, day0, nth, easter, otherCalendar, occursAll, occurs, nextOf, shortDate, whenText, LUNAR_NEW_YEAR };
})();
