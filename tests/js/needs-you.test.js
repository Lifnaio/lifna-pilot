// The bell on a page that stays open: it follows the tasks, and leaves an open list open.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { afterEach, beforeEach, mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

// Vite resolves './live-patch' without its extension; Node doesn't.
registerHooks({
    resolve: (name, context, next) => next(name.startsWith('./') && !name.endsWith('.js') ? `${name}.js` : name, context),
});
const { initNeedsYou } = await import('../../resources/js/needs-you.js');

const $ = (selector) => document.querySelector(selector);
const bell = (count, every = 120) => `<div data-bell="/notifications/needs-you/1" data-bell-every="${every}">
    <button id="needs-you-button" aria-label="${count} waiting">${count ? '<span data-needs-you-count></span>' : ''}</button>
    <div id="needs-you-panel">${count ? '<ul><li>Fix the basket</li></ul>' : '<p>Nothing is waiting on you.</p>'}</div></div>`;
let answers;
let visible;

function open(html) {
    const { window } = new JSDOM(`<body>${html}</body>`, { url: 'https://pilot.test/' });
    Object.assign(globalThis, { window, document: window.document, Node: window.Node, Event: window.Event, DOMParser: window.DOMParser });
    visible = 'visible';
    Object.defineProperty(document, 'visibilityState', { get: () => visible });
    globalThis.fetch = mock.fn(async () => answers.shift());
    initNeedsYou();
}
const page = (html) => ({ ok: true, text: async () => html });
const settle = async () => { for (let i = 0; i < 10; i += 1) await Promise.resolve(); };

beforeEach(() => mock.timers.enable({ apis: ['setInterval', 'Date'] }));
afterEach(() => mock.timers.reset());

test('something new reaches the bell without a reload, and the button and an open list stay the same elements', async () => {
    open(bell(0));
    const [button, panel] = [$('#needs-you-button'), $('#needs-you-panel')];
    button.focus();
    answers = [page(bell(1)), page(bell(0))];

    mock.timers.tick(120000);
    await settle();
    assert.ok($('[data-needs-you-count]'));
    assert.match(panel.textContent, /Fix the basket/);
    assert.equal(button.getAttribute('aria-label'), '1 waiting');
    assert.equal($('#needs-you-panel'), panel);
    assert.equal(document.activeElement, button);

    document.dispatchEvent(new window.Event('pilot:settled'));
    await settle();
    assert.equal($('[data-needs-you-count]'), null);
    assert.match(panel.textContent, /Nothing is waiting/);
});

test('it asks when the window is returned to, but not while hidden or over and over', async () => {
    open(bell(0));
    answers = [page(bell(1)), page(bell(1))];
    window.dispatchEvent(new window.Event('focus'));
    assert.equal(fetch.mock.callCount(), 0, 'the page has only just loaded');

    mock.timers.tick(6000);
    visible = 'hidden';
    window.dispatchEvent(new window.Event('focus'));
    assert.equal(fetch.mock.callCount(), 0);

    visible = 'visible';
    document.dispatchEvent(new window.Event('visibilitychange'));
    window.dispatchEvent(new window.Event('focus'));
    assert.equal(fetch.mock.callCount(), 1);
});

test('a sign-in page or an error leaves the bell as it is, and a demonstration never asks by itself', async () => {
    open(bell(1, ''));
    mock.timers.tick(600000);
    assert.equal(fetch.mock.callCount(), 0);

    answers = [page('<form>Sign in</form>'), { ok: false }];
    for (let i = 0; i < 2; i += 1) {
        document.dispatchEvent(new window.Event('pilot:settled'));
        await settle();
    }
    assert.equal(fetch.mock.callCount(), 2);
    assert.match($('#needs-you-panel').textContent, /Fix the basket/);
});
