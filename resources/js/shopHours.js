// The shop's opening hours as lines for the site: neighbouring days with the same hours are one
// line ("Po–Pá 10:00–18:00"), a day that is not open is simply not listed. The names of the days
// come from the visitor's language, so nothing here needs a translation.

// 2024-01-01 was a Monday: day 1 of the ISO week.
// A day's short name stands as a label here, so it begins with a capital even where the language writes days small.
const weekday = (day, localeTag) => {
    const name = new Intl.DateTimeFormat(localeTag, { weekday: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2024, 0, day))).replace(/\.$/, '');

    return name.charAt(0).toLocaleUpperCase(localeTag) + name.slice(1);
};

/**
 * @param {{day: number, from: string, to: string}[]} hours the open days, by ISO weekday
 * @param {string} localeTag the visitor's language, as Intl takes it
 * @returns {{days: string, time: string}[]}
 */
export function hoursLines(hours, localeTag) {
    const open = [...hours].filter((entry) => entry.day >= 1 && entry.day <= 7).sort((a, b) => a.day - b.day);
    const runs = [];
    for (const entry of open) {
        const last = runs.at(-1);
        if (last && last.to === entry.day - 1 && last.open === entry.from && last.close === entry.to) last.to = entry.day;
        else runs.push({ from: entry.day, to: entry.day, open: entry.from, close: entry.to });
    }

    return runs.map((run) => ({
        days: run.from === run.to ? weekday(run.from, localeTag) : `${weekday(run.from, localeTag)}–${weekday(run.to, localeTag)}`,
        time: `${run.open}–${run.close}`,
    }));
}

/**
 * The address a product page writes to for one way of reaching the shop, with the product named
 * in the message where that way carries a message.
 * @param {{kind: string, href: string}} channel
 * @param {string} message
 * @param {string} subject
 */
export function contactHref(channel, message, subject) {
    if (channel.kind === 'telegram' || channel.kind === 'whatsapp') return `${channel.href}?text=${encodeURIComponent(message)}`;
    if (channel.kind === 'email') return `${channel.href}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(message)}`;

    return channel.href;
}
