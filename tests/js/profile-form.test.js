// The current password is only asked for once the email address changes.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initProfileForm } from '../../resources/js/profile-form.js';

const page = (email) => {
    const { window } = new JSDOM(`<form data-profile-form data-saved-email="sam@example.test">
        <input name="email" value="${email}"><div data-email-password><input name="current_password" type="password"></div></form>`);
    const find = (selector) => window.document.querySelector(selector);
    initProfileForm(window.document);

    return { box: find('[data-email-password]'), password: find('[name="current_password"]'), type: (value) => { find('[name="email"]').value = value; find('[name="email"]').dispatchEvent(new window.Event('input')); } };
};

test('the password box appears when the address changes and goes again, emptied, when it is put back', () => {
    const { box, password, type } = page('sam@example.test');
    assert.equal(box.hidden, true);

    type('new@example.test');
    assert.equal(box.hidden, false);

    password.value = 'secret';
    type('sam@example.test');
    assert.equal(box.hidden, true);
    assert.equal(password.value, '');
});

test('after a refused change the new address is still filled in, so the box is in view', () => {
    assert.equal(page('new@example.test').box.hidden, false);
});
