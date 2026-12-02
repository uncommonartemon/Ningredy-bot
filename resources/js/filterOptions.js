// What a folded section of checkboxes shows (decisions of 2026-11-25 and 2026-12-02).
//
// Every ticked option, wherever it stands, and the first five that can still be chosen, in the
// list's own order. An option that would find nothing is greyed out and waits under «N more»:
// it is still there to be seen, but it does not stand above the ones a visitor can press - with
// words typed into the search most brands find nothing, and four grey rows stood over the one
// brand that did. When nothing at all can be chosen the first five stay, so the section is not
// an empty heading. Folding a single row would hide less than the link takes: then all are shown.
export const FIRST = 5;

export function foldedOptions(options, selected, unavailable, first = FIRST) {
    const open = options.filter((option) => !selected(option.value) && !unavailable(option));
    const ticked = options.filter((option) => selected(option.value));
    const kept = new Set(ticked);
    for (const option of open.length || ticked.length ? open : options) {
        if (kept.size >= first) break;
        kept.add(option);
    }

    return options.length - kept.size === 1 ? options : options.filter((option) => kept.has(option));
}
