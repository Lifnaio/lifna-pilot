// The way back to the latest message. jsdom has no layout, so the conversation is given a size.
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initThreadEnd } from '../../resources/js/thread-end.js';

const $ = (selector) => document.querySelector(selector);
let thread;
let bar;
const scrollTo = (top) => { thread.scrollTop = top; thread.dispatchEvent(new window.Event('scroll')); };

beforeEach(() => {
    const { window } = new JSDOM(`<div data-task-thread tabindex="0"><footer data-plan-actions></footer></div>
        <div data-new-message hidden><button>New message</button></div><div data-to-latest hidden><button>Latest message</button></div>`);
    Object.assign(globalThis, { window, document: window.document, MutationObserver: window.MutationObserver, requestAnimationFrame: (fn) => fn(), ResizeObserver: class { observe() {} } });
    thread = $('[data-task-thread]');
    let top = 0;
    Object.defineProperties(thread, { clientHeight: { value: 400 }, scrollHeight: { value: 2000 }, scrollTop: { get: () => top, set: (to) => { top = Math.min(to, 1600); } } });
    thread.getBoundingClientRect = () => ({ top: 0, bottom: 400, height: 400 });
    bar = { top: 900, bottom: 950, height: 50 };
    $('[data-plan-actions]').getBoundingClientRect = () => bar;
});

test('it is offered a screen or more above the end, and goes there', () => {
    initThreadEnd(thread);
    assert.equal($('[data-to-latest]').hidden, false);
    scrollTo(1300);
    assert.equal($('[data-to-latest]').hidden, true);
    scrollTo(100);
    $('[data-to-latest] button').focus();
    $('[data-to-latest] button').click();
    assert.equal(thread.scrollTop, 1600);
    assert.equal($('[data-to-latest]').hidden, true);
    assert.equal(document.activeElement, thread);
});

test('it gives way to New message, and to a card\'s pinned buttons', async () => {
    initThreadEnd(thread);
    $('[data-new-message]').hidden = false;
    await new Promise((done) => setTimeout(done));
    assert.equal($('[data-to-latest]').hidden, true);
    $('[data-new-message]').hidden = true;
    bar = { top: 350, bottom: 400, height: 50 };
    scrollTo(200);
    await new Promise((done) => setTimeout(done));
    assert.equal($('[data-to-latest]').hidden, true);
});
