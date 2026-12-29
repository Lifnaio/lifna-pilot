import assert from 'node:assert/strict';
import test from 'node:test';
import { JSDOM } from 'jsdom';
import { initSidebarGroups } from '../../resources/js/sidebar-search.js';
import { initThemeMenu } from '../../resources/js/theme-menu.js';

const sidebar = (query = '') => {
    const { window } = new JSDOM(`<div data-sidebar-tasks>
        <form data-sidebar-search><input type="search" value="${query}"></form>
        <details data-task-group="you" open><summary>Needs you</summary></details>
        <details data-task-group="others" open><summary>With someone else</summary></details>
    </div>`, { url: 'https://pilot.test' });
    globalThis.document = window.document;
    return { group: (key) => window.document.querySelector(`[data-task-group="${key}"]`) };
};
const memory = () => {
    const kept = {};
    return { getItem: (key) => kept[key] ?? null, setItem: (key, value) => { kept[key] = value; } };
};

test('a folded group stays folded on the next page, and opens again once opened', () => {
    const storage = memory();
    let page = sidebar();
    initSidebarGroups(storage);
    page.group('others').querySelector('summary').click();

    page = sidebar();
    initSidebarGroups(storage);
    assert.equal(page.group('others').open, false);
    assert.equal(page.group('you').open, true);
    page.group('others').querySelector('summary').click();

    page = sidebar();
    initSidebarGroups(storage);
    assert.equal(page.group('others').open, true);
});

test('folding a group during a search is not remembered, and storage that is broken or refused changes nothing', () => {
    const storage = memory();
    const page = sidebar('basket');
    initSidebarGroups(storage);
    page.group('you').querySelector('summary').click();
    assert.equal(storage.getItem('pilot-task-groups'), null);

    for (const broken of [{ getItem: () => 'not json', setItem: () => { throw new Error('full'); } }, { getItem: () => { throw new Error('refused'); }, setItem: () => {} }]) {
        const next = sidebar();
        initSidebarGroups(broken);
        assert.equal(next.group('you').open, true);
        next.group('you').querySelector('summary').click();
    }
});

test('the account menu shows which theme is chosen and applies another', () => {
    const { window } = new JSDOM('<html data-theme-preference="dark"><body><button data-theme-option="light"></button><button data-theme-option="dark"></button></body></html>');
    globalThis.document = window.document;
    globalThis.window = window;
    window.lifnaSetTheme = (mode) => { window.document.documentElement.dataset.themePreference = mode; };
    initThemeMenu();
    const checked = () => [...window.document.querySelectorAll('[aria-checked="true"]')].map((option) => option.dataset.themeOption);
    assert.deepEqual(checked(), ['dark']);
    window.document.querySelector('[data-theme-option="light"]').click();
    assert.deepEqual(checked(), ['light']);
    delete globalThis.window;
});
