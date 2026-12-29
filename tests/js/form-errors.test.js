// Where a refused form puts the person: the field at fault, not the first one on the page.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { scrollToFirstError } from '../../resources/js/form-errors.js';

const target = (html, errors) => {
    const { window } = new JSDOM(`<body>${html}</body>`);
    Object.assign(globalThis, { window, document: window.document, NodeFilter: window.NodeFilter, Node: window.Node, CSS: { escape: String } });
    window.matchMedia = () => ({ matches: true });
    window.Element.prototype.scrollIntoView = () => {};
    return scrollToFirstError(document, errors)?.id;
};
const summary = (message) => `<div data-auth-errors><p>${message}</p></div>`;

test('the summary above a form does not take focus to the form\'s first field', () => {
    const message = 'The password field must be at least 12 characters.';
    const form = `${summary(message)}<form><div><input type="radio" id="account" name="account_type"></div>
        <div><input id="password" name="password" aria-invalid="true"><p role="alert">${message}</p></div></form>`;

    assert.equal(target(form, { fields: ['password'], messages: [message] }), 'password');
});

test('a message only the summary shows still leads to its field', () => {
    const form = `${summary('Wrong password.')}<form><div><input id="email" name="email"></div><div><input id="password" name="password"></div></form>`;

    assert.equal(target(form, { fields: ['password'], messages: ['Wrong password.'] }), 'password');
});
