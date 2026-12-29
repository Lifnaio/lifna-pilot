// Figma designs in the message box and the viewer they open in.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

// Vite resolves './live-patch' without its extension; Node doesn't.
registerHooks({
    resolve: (name, context, next) => next(name.startsWith('./') && !name.endsWith('.js') ? `${name}.js` : name, context),
});
const { initChatComposer } = await import('../../resources/js/chat-composer.js');
const { initDesigns } = await import('../../resources/js/designs.js');

const LINK = 'https://www.figma.com/design/AbCdEf123456/Name?node-id=1-2';
const $ = (selector) => document.querySelector(selector);
const settle = () => new Promise((resolve) => setTimeout(resolve, 5));

function page(html) {
    const { window } = new JSDOM(`<body>${html}</body>`, { url: 'https://pilot.test/' });
    Object.assign(globalThis, { window, document: window.document, Node: window.Node, Event: window.Event, DOMParser: window.DOMParser, FormData: window.FormData });
    window.matchMedia = () => ({ matches: false, addEventListener() {} });
    globalThis.matchMedia = window.matchMedia;
    // jsdom has no DataTransfer, and an input there only takes a list of its own.
    globalThis.DataTransfer = class { files = document.createElement('input').files; items = { add() {} }; };
}

function composer(answer) {
    page(`<form id="composer" data-chat-composer data-design-url="/designs/preview" data-max-designs="2">
        <input name="_token" value="t"><textarea id="composer-body" name="body"></textarea>
        <input type="file" data-chat-images><div data-lifna-composer-attachments></div><div data-lifna-composer-bar></div><button data-lifna-composer-send>Send</button>
        <template data-design-chip><li><span data-chip-picture></span><b data-chip-name></b><i data-chip-file></i><input type="hidden" name="designs[]" disabled><button type="button" data-chip-remove></button></li></template></form>`);
    globalThis.fetch = async () => answer;
    initChatComposer();
}

function paste(text) {
    const event = new window.Event('paste', { bubbles: true, cancelable: true });
    event.clipboardData = { getData: () => text, items: [], files: [], types: ['text/plain'] };
    $('textarea').dispatchEvent(event);
    return event.defaultPrevented;
}

test('a pasted link becomes a design that is sent with the message', async () => {
    composer({ ok: true, json: async () => ({ id: 7, name: 'Record result', file: 'UAT', image: '/picture' }) });

    assert.equal(paste(LINK), true);
    assert.equal($('[data-lifna-composer-send]').disabled, true, 'not until it has opened');
    await settle();

    assert.equal($('input[name="designs[]"]').value, '7');
    assert.equal($('input[name="designs[]"]').disabled, false);
    assert.equal($('[data-chip-name]').textContent, 'Record result');
    assert.equal($('[data-lifna-composer-send]').disabled, false, 'a design needs no words');
    assert.equal($('textarea').value, '');

    $('[data-chip-remove]').click();
    assert.equal($('input[name="designs[]"]'), null);
});

test('a link that can\'t be opened goes back in the message with why', async () => {
    composer({ ok: false, json: async () => ({ message: 'That link is for a whole Figma file.' }) });

    paste(LINK);
    await settle();

    assert.equal($('textarea').value, LINK);
    assert.equal($('input[name="designs[]"]'), null);
    assert.match($('[role="alert"]').textContent, /whole Figma file/);
});

test('a link inside a sentence, or to another site, is pasted as text', () => {
    composer({ ok: true, json: async () => ({}) });

    assert.equal(paste(`See ${LINK}`), false);
    assert.equal(paste('https://example.test/design/x?node-id=1-2'), false);
});

const frame = (id, about, remove = '') => `<a href="/design/${id}" data-design-view data-name="Frame ${id}" data-about="${about}" data-figma="https://www.figma.com/${id}" data-width="390" ${remove}><img></a>`;
const viewer = `<div id="design-view"><h2 id="design-view-title"></h2><p id="design-view-description"></p><div data-design-switch hidden></div>
    <img data-design-picture><form data-design-remove hidden></form><a data-design-figma></a></div>`;

test('the viewer shows the design that was pressed and those beside it', () => {
    page(`${viewer}<ul data-task-designs>${frame(1, 'UAT', 'data-remove="/remove/1"')}${frame(2, 'UAT')}</ul>`);
    let opened;
    window.lifnaOpenDialog = (id) => { opened = id; };
    initDesigns();

    $('a[href="/design/1"] img').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    assert.equal(opened, 'design-view');
    assert.equal($('[data-design-picture]').getAttribute('src').endsWith('/design/1'), true);
    assert.equal($('[data-design-remove]').hidden, false);

    $('[data-design-switch]').children[1].click();
    assert.equal($('#design-view-title').textContent, 'Frame 2');
    assert.equal($('[data-design-remove]').hidden, true, 'nothing to remove where it isn\'t offered');
});

test('news of a changed design is put in place, but never under someone\'s hands', async () => {
    const parts = (text) => `<div data-task-designs><button>${text}</button></div><div data-design-changed>${text}</div>`;
    page(`${parts('before')}<form data-designs-check action="/check"></form>`);
    globalThis.fetch = async () => ({ status: 200, text: async () => parts('after') });
    $('[data-task-designs] button').focus();
    initDesigns();
    await settle();

    assert.equal($('[data-design-changed]').textContent, 'after');
    assert.equal($('[data-task-designs]').textContent, 'before');
});

test('a picture whose file is gone says so, in the page and in the viewer', () => {
    page(`${viewer.replace('<img data-design-picture>', '<div><img data-design-picture><p data-design-picture-missing hidden></p></div>')}<div data-design-changed>${[1, 2].map((id) => frame(id, 'UAT').replace('<img>', '<img src="/p" data-design-thumb><span data-design-missing hidden></span>')).join('')}</div>`);
    window.lifnaOpenDialog = () => {};
    initDesigns();
    const [before, after] = document.querySelectorAll('[data-design-thumb]');

    before.dispatchEvent(new window.Event('error'));
    assert.equal(before.hidden, true);
    assert.equal(before.nextElementSibling.hidden, false);
    assert.equal(after.hidden, false, 'the other version is untouched');

    before.closest('a').click();
    $('[data-design-picture]').dispatchEvent(new window.Event('error'));
    assert.equal($('[data-design-picture-missing]').hidden, false);
    after.closest('a').click();
    assert.equal($('[data-design-picture-missing]').hidden, true, 'the next picture starts afresh');
});

test('on a phone one button opens the tools, and using one closes them', () => {
    composer({ ok: true, json: async () => ({}) });
    const form = $('form');
    form.insertAdjacentHTML('beforeend', '<button type="button" data-composer-more aria-expanded="false"></button><div data-composer-panel><button type="button" data-insert-mention></button><label data-attach></label><input type="file" data-tool><button type="button" aria-haspopup="menu" aria-expanded="false" data-model></button></div>');
    const fresh = form.cloneNode(true);
    form.replaceWith(fresh);
    initChatComposer();
    const [more, panel] = [$('[data-composer-more]'), $('[data-composer-panel]')];
    const press = (target) => target.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

    assert.equal(fresh.hasAttribute('data-idle'), true);
    more.click();
    assert.equal(more.getAttribute('aria-expanded'), 'true');
    assert.equal(fresh.hasAttribute('data-idle'), false, 'the box opens first, so nothing moves under the finger');

    const pressed = (target) => !target.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true }));
    assert.equal(pressed($('[data-attach]')), true, 'focus stays, so the panel is still open when the tap ends');
    assert.equal(pressed($('[data-model]')), false);

    $('[data-model]').setAttribute('aria-expanded', 'true');
    press($('[data-model]'));
    assert.equal(panel.hasAttribute('data-open'), true, 'Escape closes the model menu first');
    $('[data-model]').setAttribute('aria-expanded', 'false');
    press($('[data-model]'));
    assert.equal(panel.hasAttribute('data-open'), false);
    assert.equal(document.activeElement, more);

    for (const use of [() => $('[data-insert-mention]').click(), () => $('[data-tool]').dispatchEvent(new window.Event('change', { bubbles: true })), () => document.body.click()]) {
        more.click();
        use();
        assert.equal(panel.hasAttribute('data-open'), false);
    }
});
