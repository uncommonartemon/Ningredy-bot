import test from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { PageActivity, pageHasSaidItsWord } from '../../scripts/page-activity.mjs';

const request = (type) => ({ resourceType: () => type });
const watched = () => {
    const page = new EventEmitter();
    const clock = { at: 0 };

    return { page, clock, activity: new PageActivity(page, { now: () => clock.at }) };
};

test('a page is not quiet while something that could bring a frame is on its way', () => {
    const { page, clock, activity } = watched();
    const data = request('fetch');
    page.emit('request', data);
    clock.at = 3000;
    assert.equal(activity.quietForMs(), 0);
    page.emit('requestfinished', data);
    clock.at = 3400;
    assert.equal(activity.quietForMs(), 400);
});

test('beacons, fonts and a poll that never answers do not keep a page busy', () => {
    const { page, clock, activity } = watched();
    clock.at = 1000;
    for (const type of ['ping', 'font', 'media', 'websocket', 'eventsource', 'other']) page.emit('request', request(type));
    assert.equal(activity.quietForMs(), 1000);
    page.emit('request', request('xhr'));
    clock.at = 5900;
    assert.equal(activity.quietForMs(), 0);
    clock.at = 6000;
    assert.equal(activity.quietForMs(), 5000);
});

test('a request that failed has ended too', () => {
    const { page, clock, activity } = watched();
    const image = request('image');
    page.emit('request', image);
    clock.at = 700;
    page.emit('requestfailed', image);
    clock.at = 900;
    assert.equal(activity.quietForMs(), 200);
});

test('a page has said its word when it is quiet, unchanged and was given its time; an empty one is given twice as much', () => {
    const page = { waitedMs: 2500, unchangedMs: 2500, quietMs: 1000, somethingFound: true };
    assert.equal(pageHasSaidItsWord(page), true);
    assert.equal(pageHasSaidItsWord({ ...page, waitedMs: 2400 }), false);
    assert.equal(pageHasSaidItsWord({ ...page, unchangedMs: 1400 }), false);
    assert.equal(pageHasSaidItsWord({ ...page, quietMs: 900 }), false);
    assert.equal(pageHasSaidItsWord({ ...page, somethingFound: false }), false);
    assert.equal(pageHasSaidItsWord({ ...page, somethingFound: false, waitedMs: 5000 }), true);
});
