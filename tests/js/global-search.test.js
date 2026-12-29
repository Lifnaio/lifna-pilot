// The search at the top of every page: what the server finds goes above the places already in it.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initGlobalSearch } from '../../resources/js/global-search.js';

const option = (id, href, text) => `<a role="option" id="${id}" href="${href}" aria-selected="false">${text}</a>`;
const pause = (ms = 30) => new Promise((resolve) => { setTimeout(resolve, ms); });

const page = (answers, tickets = true) => {
    const { window } = new JSDOM(`<div data-global-search="/search" ${tickets ? 'data-search-tickets="/search/tickets"' : ''}><dialog>
        <input role="combobox"><div role="listbox">
            <div data-command-group id="waiting"><p>Needs you</p>${option('w', '/projects/1/tasks/9', 'Old task')}</div>
            <div data-command-group id="places"><p>Go to</p>${option('g', '/settings', 'Settings')}${option('r', '/radar', 'Radar')}</div>
            <p data-command-empty hidden>No matches.</p></div>
        <span data-command-count data-one=":count result" data-many=":count results"></span></dialog></div>`, { url: 'https://pilot.test/' });
    const asked = [];
    Object.assign(globalThis, {
        window, document: window.document,
        fetch: async (url, { signal }) => {
            asked.push(url);
            const answer = answers[url.split('?')[0]];
            await pause(answer.after ?? 0);
            if (signal.aborted) throw Object.assign(new Error('aborted'), { name: 'AbortError' });
            return { ok: !answer.fails, redirected: false, status: answer.fails ? 500 : 200, text: async () => answer.html };
        },
    });
    initGlobalSearch({ wait: 0, ticketWait: 1 });
    const input = document.querySelector('input');
    return {
        asked,
        type: (text) => { input.value = text; input.dispatchEvent(new window.Event('input', { bubbles: true })); },
        shown: () => [...document.querySelectorAll('[role="option"]')].filter((item) => !item.hidden).map((item) => item.id),
        active: () => input.getAttribute('aria-activedescendant'),
        count: () => document.querySelector('[data-command-count]').textContent,
        empty: () => !document.querySelector('[data-command-empty]').hidden,
    };
};

const tasks = `<div data-command-group>${option('t', '/projects/1/tasks/4', 'Set up')}</div><div data-search-tickets-slot></div><div data-command-group>${option('s', '/settings', 'Settings')}</div>`;
const ticket = `<div data-command-group>${option('k', '/tasks/new?q=SHOP-1', 'Set')}</div>`;

test('tasks come first and ready to open, then tickets, with nothing listed twice', async () => {
    const search = page({ '/search': { html: tasks }, '/search/tickets': { html: ticket } });
    search.type('set');
    await pause(60);

    assert.deepEqual(search.shown(), ['t', 'k', 's', 'r']);
    assert.equal(search.active(), 't');
    assert.equal(search.count(), '4 results');
    assert.deepEqual(search.asked, ['/search?q=set', '/search/tickets?q=set']);
});

test('tickets that answer first keep their place under the tasks', async () => {
    const search = page({ '/search': { html: tasks, after: 40 }, '/search/tickets': { html: ticket } });
    search.type('set');
    await pause(90);

    assert.deepEqual(search.shown().slice(0, 2), ['t', 'k']);
});

test('only the last thing typed is shown', async () => {
    const search = page({ '/search': { html: tasks, after: 20 } }, false);
    search.type('s');
    await pause(10);
    search.type('');
    await pause(50);

    assert.deepEqual(search.shown(), ['w', 'g', 'r']);
});

test('it says when nothing matches, but not while tickets are still being searched', async () => {
    const search = page({ '/search': { html: '' }, '/search/tickets': { html: '', after: 60 } });
    document.querySelectorAll('#places [role="option"]').forEach((item) => { item.hidden = true; });
    search.type('zebra');
    await pause(30);
    assert.equal(search.count(), 'Searching tickets…');
    assert.equal(search.empty(), false);

    await pause(80);
    assert.equal(search.count(), '0 results');
    assert.equal(search.empty(), true);
});

test('a failed search says so and leaves the places usable', async () => {
    const search = page({ '/search': { fails: true } }, false);
    search.type('radar');
    await pause(40);

    assert.equal(search.count(), 'Tasks could not be searched. Please try again.');
    assert.ok(search.shown().includes('r'));
});
