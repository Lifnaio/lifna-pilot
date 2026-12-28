// The conversation's refresh: what the person has open, typed or focused stays, and new messages are followed or flagged.
// jsdom has no layout, so each message is given a height and the conversation a size.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { afterEach, beforeEach, mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

// Vite resolves './live-patch' without its extension; Node doesn't.
registerHooks({
    resolve: (name, context, next) => next(name.startsWith('./') && !name.endsWith('.js') ? `${name}.js` : name, context),
});
const { initTaskChat } = await import('../../resources/js/task-chat.js');
const { initChatComposer } = await import('../../resources/js/chat-composer.js');

const VIEW = 400;
const LINE = 100;
let served;
let thread;
let scrollTop;

const $ = (selector) => document.querySelector(selector);
const message = (id, body = 'Text', { pending = false, height = LINE, time = 'now' } = {}) => `<article data-message="${id}"${pending ? ' data-message-pending' : ''} data-height="${height}" aria-label="Lifna Pilot, ${time}"><p>${time}</p><div>${body}</div></article>`;
const thinking = (id) => message(id, '<p role="status">Thinking…</p>', { pending: true });
const chat = (messages, { pending = true, after = '' } = {}) => `<div id="task-chat" data-poll-url="${pending ? '/messages' : ''}">${messages.join('')}${after}</div>`;
const planCard = (version, extra = '') => `<section id="plan-v${version}" data-plan="${version}" data-plan-card data-height="200">
    <details data-plan-section><summary>Steps</summary><p>Do it</p></details>${extra}
    <footer data-plan-actions><div data-plan-buttons><button data-approve>Approve plan</button></div>
    <form hidden data-plan-panel="changes" action="/plans/${version}"><textarea name="note"></textarea></form></footer></section>`;

// Where each element would sit: messages and cards stacked in order, everything inside one at its top.
const blocks = () => [...thread.querySelectorAll('[data-height]')];
const topOf = (element) => {
    const block = element.closest('[data-height]');
    return blocks().slice(0, block ? blocks().indexOf(block) : 0).reduce((sum, item) => sum + Number(item.dataset.height), 0);
};
const total = () => blocks().reduce((sum, block) => sum + Number(block.dataset.height), 0);

function open(html) {
    const { window } = new JSDOM(`<body><p id="task-status" role="status">Working</p>
        <div data-task-thread tabindex="0">${html}</div>
        <p role="status" data-new-message-status></p><div><div data-new-message hidden><button type="button">New message</button></div></div>
        <textarea id="composer"></textarea></body>`, { url: 'https://pilot.test/' });
    Object.assign(globalThis, { window, document: window.document, Node: window.Node, Event: window.Event, DOMParser: window.DOMParser });
    globalThis.fetch = async () => ({ ok: true, text: async () => served });
    thread = $('[data-task-thread]');
    scrollTop = 0;
    Object.defineProperties(thread, {
        clientHeight: { get: () => VIEW },
        scrollHeight: { get: () => Math.max(VIEW, total()) },
        scrollTop: { get: () => scrollTop, set: (value) => { scrollTop = Math.max(0, Math.min(value, Math.max(VIEW, total()) - VIEW)); } },
    });
    window.Element.prototype.getBoundingClientRect = function rect() {
        if (this === thread) return { top: 0, height: VIEW };
        const height = Number(this.closest('[data-height]')?.dataset.height ?? total());
        return { top: topOf(this) - scrollTop, height };
    };
    initTaskChat();
}
const scrollTo = (top) => {
    thread.scrollTop = top;
    thread.dispatchEvent(new window.Event('scroll'));
};
async function refresh(html) {
    served = html;
    mock.timers.tick(2500);
    for (let i = 0; i < 10; i += 1) await Promise.resolve();
}
const flagged = () => !$('[data-new-message]').hidden;
const topInView = (id) => topOf($(`[data-message="${id}"]`)) - scrollTop;
const long = (count) => Array.from({ length: count }, (_, i) => message(i + 1, 'Earlier', { height: 300 }));

beforeEach(() => mock.timers.enable({ apis: ['setTimeout'] }));
afterEach(() => mock.timers.reset());

test('open sections, an opened form, its text and focus survive a refresh that changes the times around them', async () => {
    open(chat([message(1, planCard(1), { time: 'now' }), thinking(2)]));
    const section = $('[data-plan-section]');
    const field = $('[name="note"]');
    section.open = true;
    field.form.hidden = false;
    field.focus();
    field.value = 'Use the queue';
    field.setSelectionRange(3, 3);

    await refresh(chat([message(1, planCard(1), { time: '1 minute ago' }), thinking(2)]));

    assert.match($('[data-message="1"]').textContent, /1 minute ago/);
    assert.equal($('[data-plan-section]'), section);
    assert.equal(section.open, true);
    assert.equal(document.activeElement, field);
    assert.equal(field.value, 'Use the queue');
    assert.equal(field.selectionStart, 3);
    assert.equal(field.form.hidden, false);
});

test('a section someone closed stays closed, and one the server would fold stays open', async () => {
    const activity = (id, isOpen) => `<details data-message="${id}" data-height="100"${isOpen ? ' open' : ''}><summary>GitHub</summary></details>`;
    open(chat([activity(1, true), activity(2, true), thinking(3)]));
    $('[data-message="1"]').open = false;

    await refresh(chat([activity(1, true), activity(2, false), thinking(3)]));

    assert.equal($('[data-message="1"]').open, false);
    assert.equal($('[data-message="2"]').open, true);
});

test('text typed for a plan moves to its new version, still being typed', async () => {
    open(chat([message(1, planCard(1)), thinking(2)]));
    const field = $('[name="note"]');
    field.form.hidden = false;
    field.focus();
    field.value = 'Use the queue';

    await refresh(chat([message(1, '<details id="plan-v1"><summary>Plan v1</summary></details>'), message(2, planCard(2))], { pending: false }));

    const moved = $('[name="note"]');
    assert.notEqual(moved, field);
    assert.equal(moved.value, 'Use the queue');
    assert.equal(moved.form.hidden, false);
    assert.equal(moved.form.parentElement.querySelector('[data-plan-buttons]').hidden, true);
    assert.equal(document.activeElement, moved);
});

test('focus on a button that goes stays with its message, never on the new plan\'s Approve', async () => {
    open(chat([message(1, planCard(1)), thinking(2)]));
    $('[data-approve]').focus();

    await refresh(chat([message(1, 'Plan v1 was replaced'), message(2, planCard(2))], { pending: false }));

    assert.equal(document.activeElement, $('[data-message="1"]'));
});

test('a question card that didn\'t change keeps its place, and one that did is set up again', async () => {
    const card = (question) => `<form data-question-card><fieldset data-question-step>${question}<input type="radio" value="0"></fieldset>
        <div data-question-finish></div><button type="button" data-question-back></button><button type="button" data-question-skip></button>
        <button type="button" data-question-next></button><button data-question-submit></button></form>`;
    open(chat([message(1, card('Which?')), thinking(2)]));
    $('[data-question-card]').dataset.ready = '';
    const first = $('[data-question-card]');
    $('[type="radio"]').checked = true;

    await refresh(chat([message(1, card('Which?'), { time: 'later' }), thinking(2)]));
    assert.equal($('[data-question-card]'), first);
    assert.equal($('[type="radio"]').checked, true);

    await refresh(chat([message(1, card('Which one?'), { time: 'later' }), thinking(2)]));
    assert.notEqual($('[data-question-card]'), first);
    assert.equal('ready' in $('[data-question-card]').dataset, true);
});

test('someone at the latest message is taken to the start of a finished reply, and hears that it came', async () => {
    open(chat([...long(3), thinking(4)]));
    scrollTo(9999);

    await refresh(chat([...long(3), message(4, 'Done', { height: 900 })], { pending: false }));

    assert.equal(topInView(4), 16);
    assert.equal(flagged(), false);
    mock.timers.tick(100);
    assert.equal($('[data-new-message-status]').textContent, 'New message');
});

test('someone reading further up keeps their place and gets the button, which goes to the message', async () => {
    open(chat([...long(4), thinking(5)]));
    scrollTo(150);

    await refresh(chat([...long(4), message(5, 'Done', { height: 900 })], { pending: false }));

    assert.equal(scrollTop, 150);
    assert.equal(flagged(), true);
    mock.timers.tick(100);
    assert.equal($('[data-new-message-status]').textContent, 'New message further down');

    const button = $('[data-new-message] button');
    button.focus();
    button.click();
    assert.equal(topInView(5), 16);
    assert.equal(flagged(), false);
    assert.equal(document.activeElement, $('[data-message="5"]'));
});

test('a reply that is only starting raises no button; it does once it finishes', async () => {
    open(chat([...long(4), thinking(5)]));
    scrollTo(0);

    await refresh(chat([...long(4), message(5, 'One', { height: 600 }), thinking(6)]));
    $('[data-new-message] button').click();
    assert.equal(topInView(5), 16);
    scrollTo(0);
    await refresh(chat([...long(4), message(5, 'One', { height: 600 }), thinking(6), thinking(7)]));
    assert.equal(flagged(), false);

    await refresh(chat([...long(4), message(5, 'One', { height: 600 }), message(6, 'Two', { height: 600 }), thinking(7)]));
    assert.equal(flagged(), true);
});

test('messages from several refreshes are reached one after another', async () => {
    open(chat([...long(4), thinking(5)]));
    scrollTo(0);
    const five = message(5, 'One', { height: 600 });
    const six = message(6, 'Two', { height: 600 });

    await refresh(chat([...long(4), five, thinking(6)]));
    await refresh(chat([...long(4), five, six, thinking(7)]));
    $('[data-new-message] button').click();
    assert.equal(topInView(5), 16);
    assert.equal(flagged(), true);

    $('[data-new-message] button').click();
    assert.equal(topInView(6), 16);
    assert.equal(flagged(), false);
});

test('someone taken to a long reply isn\'t pulled off it by the next one', async () => {
    open(chat([...long(3), thinking(4)]));
    scrollTo(9999);
    const four = message(4, 'One', { height: 900 });
    await refresh(chat([...long(3), four, thinking(5)]));
    const reading = scrollTop;

    await refresh(chat([...long(3), four, message(5, 'Two', { height: 900 })], { pending: false }));

    assert.equal(scrollTop, reading);
    assert.equal(flagged(), true);
});

test('the button goes when its message is removed or is being written again', async () => {
    open(chat([...long(4), thinking(5)]));
    scrollTo(0);
    await refresh(chat([...long(4), message(5, 'One'), thinking(6)]));
    assert.equal(flagged(), true);
    await refresh(chat([...long(4), thinking(6)]));
    assert.equal(flagged(), false);

    await refresh(chat([...long(4), message(6, 'Failed'), thinking(7)]));
    assert.equal(flagged(), true);
    await refresh(chat([...long(4), thinking(6), thinking(7)]));
    assert.equal(flagged(), false);
});

test('someone typing in a card at the end isn\'t moved, and pressing the button leaves the message box focused', async () => {
    open(chat([...long(3), message(4, planCard(1), { height: 0 }), thinking(5)]));
    scrollTo(9999);
    $('[name="note"]').form.hidden = false;
    $('[name="note"]').focus();
    const at = scrollTop;

    await refresh(chat([...long(3), message(4, planCard(1), { height: 0 }), message(5, 'Long', { height: 900 }), message(6, 'Next', { height: 900 })], { pending: false }));
    assert.equal(scrollTop, at);
    assert.equal(flagged(), true);
    const dock = $('[data-new-message]').parentElement;
    assert.equal(dock.hasAttribute('data-docked'), true, 'the button has its own row, clear of the form');

    $('#composer').focus();
    const press = new window.MouseEvent('mousedown', { bubbles: true, cancelable: true });
    $('[data-new-message] button').dispatchEvent(press);
    assert.equal(press.defaultPrevented, true);
    $('[data-new-message] button').click();
    assert.equal(document.activeElement, $('#composer'));
    assert.equal(dock.hasAttribute('data-docked'), true, 'and nothing shifted while focus moved');
});

test('someone reading keeps their place when something above them changes height', async () => {
    open(chat([message(1, 'Plan', { height: 500 }), ...long(5).slice(1), thinking(6)]));
    scrollTo(700);
    const before = topInView(2);

    await refresh(chat([message(1, 'Plan', { height: 100 }), ...long(5).slice(1), message(6, 'Done')], { pending: false }));

    assert.equal(topInView(2), before);
});

test('a page that isn\'t the chat, such as the sign-in page, leaves the conversation alone and it keeps trying', async () => {
    open(chat([message(1), thinking(2)]));
    await refresh('<html><body><form>Sign in</form></body></html>');
    assert.ok($('[data-message="1"]'));

    await refresh(chat([message(1), message(2, 'Done')], { pending: false }));
    assert.match($('[data-message="2"]').textContent, /Done/);
});

test('the status line in the header keeps up', async () => {
    open(chat([thinking(1)]));
    await refresh(chat([message(1)], { pending: false, after: '<template data-task-status><p id="task-status" role="status">Needs you</p></template>' }));
    assert.equal($('#task-status').textContent, 'Needs you');
    assert.equal($('#task-chat template'), null);
});

test('the repository card keeps up with a fix, and stays folded if someone folded it', async () => {
    const card = (body) => `<section id="task-repositories"><details open><summary>Repository</summary>${body}</details></section>`;
    open(`${chat([thinking(1)])}${card('<p>Pilot is fixing this</p>')}`);
    $('#task-repositories details').open = false;
    await refresh(chat([message(1)], { pending: false, after: `<template data-repositories>${card('<button>Fix with Pilot</button>')}</template>` }));
    assert.equal($('#task-repositories button').textContent, 'Fix with Pilot');
    assert.equal($('#task-repositories p'), null);
    assert.equal($('#task-repositories details').open, false);
    assert.equal($('#task-chat template'), null);
});

test('Stop goes and Send comes back once Pilot has finished, without losing what is being typed', async () => {
    open(chat([message(1), thinking(2)]));
    document.body.insertAdjacentHTML('beforeend', `<form id="chat" data-chat-composer><textarea name="body" data-lifna-composer-input></textarea>
        <div data-lifna-composer-attachments></div><input type="file" data-chat-images>
        <button type="button" data-composer-stop>Stop</button><button data-lifna-composer-send>Send</button></form>`);
    initChatComposer();
    const send = $('[data-lifna-composer-send]');
    assert.equal(send.classList.contains('hidden'), true);

    await refresh(chat([message(1), thinking(2)]));
    assert.ok($('[data-composer-stop]'), 'Stop stays while Pilot works');

    await refresh(chat([message(1), message(2, 'Failed')], { pending: false }));
    assert.equal($('[data-composer-stop]'), null);
    assert.equal(send.classList.contains('hidden'), false);
    assert.equal(send.disabled, true, 'an empty box still has nothing to send');

    const box = $('[name="body"]');
    box.value = 'Try the media module';
    box.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(send.disabled, false);
});

function openWithComposer(html) {
    open(html);
    // jsdom has no DataTransfer or object URLs, and an input there only takes a list of its own.
    globalThis.DataTransfer = class { files = document.createElement('input').files; items = { add() {} }; };
    globalThis.File = window.File;
    globalThis.URL.createObjectURL = () => 'blob:picture';
    globalThis.URL.revokeObjectURL = () => {};
    document.body.insertAdjacentHTML('beforeend', `<form id="chat" data-chat-composer data-max-images="4" data-max-bytes="1000"><textarea id="chat-body" name="body" placeholder="Message Pilot…"></textarea>
        <div data-lifna-composer-attachments></div><input type="file" data-chat-images><div data-lifna-composer-bar></div><button data-lifna-composer-send>Send</button>
        <template data-sending-template><article data-sending-message><div data-sending-body></div><div data-sending-images></div></article></template></form>`);
    initChatComposer();
}
function send(text) {
    const box = $('[name="body"]');
    const paste = new window.Event('paste', { bubbles: true, cancelable: true });
    paste.clipboardData = { files: [new window.File(['x'], 'page.png', { type: 'image/png' })], getData: () => '' };
    box.dispatchEvent(paste);
    box.value = text;
    box.focus();
    $('#chat').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
}

test('a message being sent shows in the chat and no longer in the box, which still holds what the browser is sending', () => {
    openWithComposer(chat([message(1)], { pending: false }));
    send('Match the design');

    assert.equal($('[data-sending-body]').textContent, 'Match the design');
    assert.equal(document.querySelectorAll('[data-sending-images] img').length, 1);
    const empty = $('[data-sending-box]');
    assert.equal(empty.value, '');
    assert.equal(empty.placeholder, 'Message Pilot…');
    assert.equal(document.activeElement, empty);
    assert.equal($('[name="body"]').style.display, 'none');
    assert.equal($('[data-lifna-composer-attachments]').style.display, 'none');
    assert.deepEqual([...new window.FormData($('#chat')).entries()].filter(([name]) => name).map(([name, value]) => [name, value]), [['body', 'Match the design']]);
});

test('going back after a message failed to send brings its text and screenshot back to the box', () => {
    openWithComposer(chat([message(1)], { pending: false }));
    send('Match the design');
    window.dispatchEvent(new window.Event('pageshow'));

    assert.equal($('[data-sending-message]'), null);
    assert.equal($('[data-sending-box]'), null);
    assert.equal($('[name="body"]').value, 'Match the design');
    assert.equal($('[name="body"]').style.display, '');
    assert.equal($('[data-lifna-composer-attachments]').style.display, '');
    assert.equal(document.querySelectorAll('[data-chat-image-previews] li').length, 1);
});

test('a refresh that arrives while a message is being sent doesn\'t show it a second time', async () => {
    openWithComposer(chat([message(1)]));
    send('Match the design');
    await refresh(chat([message(1), message(2, 'Match the design')]));

    assert.equal($('#task-chat').textContent.split('Match the design').length - 1, 1);
});
