// When a page has nothing more to show.
//
// A visit used to wait twelve seconds for a gallery to appear and, once the recipe was done, twelve more. In 124
// visits of December 2026 the wait brought a gallery on none of the pages: it was there within a second or it was
// not there at all, and 24 of the 30 seconds of a visit went to that. A page that has loaded, has stopped fetching
// and does not change has said what it has to say. The ceiling stays where it was for a page that is still at work.

// What can bring a frame. Beacons, sockets, fonts and videos go on for as long as a shop likes and bring none.
const CARRIERS = new Set(['document', 'stylesheet', 'script', 'image', 'xhr', 'fetch']);

export class PageActivity {
    constructor(page, { now = Date.now, hangingAfterMs = 5000 } = {}) {
        this.now = now;
        this.hangingAfterMs = hangingAfterMs;
        this.open = new Map();
        this.lastAt = now();
        page.on('request', (request) => {
            if (!CARRIERS.has(request.resourceType())) return;
            this.open.set(request, now());
            this.lastAt = now();
        });
        const done = (request) => {
            if (this.open.delete(request)) this.lastAt = now();
        };
        page.on('requestfinished', done);
        page.on('requestfailed', done);
    }

    // Milliseconds since something that could bring a frame was asked for or arrived; nothing while one is on its
    // way. A request open for longer than that is a poll or a dead advertisement, not a gallery.
    quietForMs() {
        const now = this.now();
        for (const startedAt of this.open.values()) {
            if (now - startedAt < this.hangingAfterMs) return 0;
        }

        return now - this.lastAt;
    }
}

// The scroll that wakes lazy frames comes a second and a half into the wait, and a page is given a second after it.
// One on which nothing is found is given twice as long: a page without frames is the failure the wait is there for.
export const pageHasSaidItsWord = ({ waitedMs, unchangedMs, quietMs, somethingFound }) => quietMs >= 1000
    && unchangedMs >= 1500
    && waitedMs >= (somethingFound ? 2500 : 5000);
