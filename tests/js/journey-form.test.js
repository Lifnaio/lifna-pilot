import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initJourneyForm } from '../../resources/js/journey-form.js';

const row = (i, target = '') => `<li data-row><select name="steps[${i}][action]" aria-label="Action ${i + 1}"><option value="click">Press</option></select><input name="steps[${i}][target]" value="${target}" aria-label="Button for step ${i + 1}"><button type="button" data-remove-row hidden aria-label="Remove step ${i + 1}"></button></li>`;
const form = (...rows) => {
    const { document } = new JSDOM(`<form data-journey-form><fieldset data-rows="steps"><ol data-row-list>${rows.join('')}</ol><button type="button" data-add-row hidden></button><p data-row-status></p></fieldset></form>`).window;
    initJourneyForm(document);

    return { document, names: () => [...document.querySelectorAll('input')].map((input) => input.name), click: (selector, i = 0) => document.querySelectorAll(selector)[i].click() };
};

test('spare rows go once the buttons are there, but one always stays', () => {
    assert.deepEqual(form(row(0, 'Buy'), row(1), row(2)).names(), ['steps[0][target]']);
    assert.deepEqual(form(row(0), row(1)).names(), ['steps[0][target]']);
});

test('added and removed rows keep their numbers in order and focus in the list', () => {
    const page = form(row(0, 'Buy'), row(1, 'Pay'), row(2));
    page.click('[data-add-row]');
    assert.deepEqual(page.names(), ['steps[0][target]', 'steps[1][target]', 'steps[2][target]']);
    assert.equal(page.document.activeElement.name, 'steps[2][action]');

    page.click('[data-remove-row]', 0);
    assert.deepEqual(page.names(), ['steps[0][target]', 'steps[1][target]']);
    assert.equal(page.document.querySelector('input').value, 'Pay');
    assert.equal(page.document.activeElement.getAttribute('aria-label'), 'Action 1');
    assert.equal(page.document.querySelector('[data-row-status]').textContent, 'Removed step 1.');
});
