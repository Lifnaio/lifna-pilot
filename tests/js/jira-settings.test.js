// The Jira projects form: rules and removals only ever fill in the named fields that are saved.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initJiraSettings } from '../../resources/js/jira-settings.js';

const labelRule = (id, value = '') => `<li data-label-rule="${id}" ${value ? '' : 'hidden'}>
    <span data-rule-shown></span><span data-rule-edit hidden><input name="routes[${id}]" value="${value}"></span>
    <button type="button" data-rule-change></button><button type="button" data-rule-remove></button></li>`;

const page = () => {
    const { window } = new JSDOM(`<form data-project-jira>
        <button type="button" data-link-add></button>
        <div data-jira-link="SHOP"><input type="checkbox" name="remove" data-remove hidden>
            <div data-link-removed tabindex="-1" hidden><button type="button" data-link-undo></button></div>
            <div data-link-menu><button type="button" data-lifna-menu-button></button><button type="button" data-link-change></button><button type="button" data-link-remove></button></div>
            <details data-link-body><div data-link-key hidden><select name="key"><option value="SHOP" selected></option></select></div>
                <details data-summary-row><summary><i data-row-changed class="hidden"></i><i data-row-badge></i></summary><input name="night" type="number" max="50" value="10"></details></details></div>
        <div id="jira-new-link" hidden><div data-link-key><select name="new"><option value=""></option><option value="WEB"></option></select></div><button type="button" data-link-cancel></button></div>
        <button type="button" data-rule-open></button>
        <ul>${labelRule(1, 'AUC')}${labelRule(2)}<li data-project-rule="SHOP" hidden><select name="repository"><option value=""></option><option value="1"></option><option value="2"></option></select><button type="button" data-rule-remove></button></li></ul>
        <div data-new-rule hidden><select id="new-rule-kind"><option value="label"></option><option value="project"></option></select>
            <div data-new-rule-label><input id="new-rule-label"></div><div data-new-rule-project hidden><select id="new-rule-project"><option value="SHOP"></option></select></div>
            <select id="new-rule-repository"><option value="1"></option><option value="2"></option></select>
            <button type="button" data-rule-add></button><button type="button" data-rule-cancel></button></div>
    </form>`);
    const { document } = window;
    globalThis.document = document;
    initJiraSettings(document);
    const find = (selector) => document.querySelector(selector);
    const fire = (selector, type, init = {}) => find(selector).dispatchEvent(new window.KeyboardEvent(type, { bubbles: true, cancelable: true, ...init }));

    return {
        find,
        fire,
        click: (selector) => find(selector).click(),
        set: (selector, value) => { find(selector).value = value; fire(selector, 'change'); },
        saved: () => Object.fromEntries(new window.FormData(find('form'))),
    };
};

test('adding a label shows that repository\'s rule and saves it', () => {
    const { find, click, set, saved } = page();
    click('[data-rule-open]');
    set('#new-rule-repository', '2');
    set('#new-rule-label', 'CIGAR, wine');
    click('[data-rule-add]');
    assert.equal(find('[data-label-rule="2"]').hidden, false);
    assert.equal(find('[data-label-rule="2"] [data-rule-shown]').children.length, 2);
    assert.equal(saved()['routes[2]'], 'CIGAR, wine');
    assert.equal(find('[data-new-rule]').hidden, true);
});

test('adding to a repository that has a rule keeps its labels, without repeats', () => {
    const { click, set, saved } = page();
    click('[data-rule-open]');
    set('#new-rule-label', 'auc, BS');
    click('[data-rule-add]');
    assert.equal(saved()['routes[1]'], 'AUC, BS');
});

test('an empty rule is not added, and Enter adds one instead of saving the form', () => {
    const { find, fire, click, set, saved } = page();
    click('[data-rule-open]');
    click('[data-rule-add]');
    assert.equal(find('[data-new-rule]').hidden, false);
    set('#new-rule-label', 'BS');
    assert.equal(fire('#new-rule-label', 'keydown', { key: 'Enter' }), false);
    assert.equal(saved()['routes[1]'], 'AUC, BS');
});

test('a rule written but not added is saved too, and a cancelled one is not', () => {
    const { find, fire, click, set, saved } = page();
    click('[data-rule-open]');
    set('#new-rule-label', 'BS');
    click('[data-rule-cancel]');
    fire('form', 'submit');
    assert.equal(saved()['routes[1]'], 'AUC');
    click('[data-rule-open]');
    set('#new-rule-label', 'BS');
    fire('form', 'submit');
    assert.equal(saved()['routes[1]'], 'AUC, BS');
    assert.ok(find('form'));
});

test('a Jira project can be sent to one repository, and removing a rule clears what is saved', () => {
    const { find, click, set, saved } = page();
    click('[data-rule-open]');
    set('#new-rule-kind', 'project');
    set('#new-rule-repository', '2');
    click('[data-rule-add]');
    assert.equal(find('[data-project-rule]').hidden, false);
    assert.equal(saved().repository, '2');
    click('[data-project-rule] [data-rule-remove]');
    click('[data-label-rule="1"] [data-rule-remove]');
    assert.equal(saved().repository, '');
    assert.equal(saved()['routes[1]'], '');
    assert.equal(find('[data-label-rule="1"]').hidden, true);
});

test('removing a Jira project waits for the save and can be undone', () => {
    const { find, click, saved } = page();
    click('[data-link-remove]');
    assert.equal('remove' in saved(), true);
    assert.equal(find('[data-link-body]').hidden, true);
    click('[data-link-undo]');
    assert.equal('remove' in saved(), false);
    assert.equal(find('[data-link-body]').hidden, false);
});

test('backing out of adding a Jira project leaves nothing to save', () => {
    const { click, set, saved } = page();
    click('[data-link-add]');
    set('[name="new"]', 'WEB');
    click('[data-link-cancel]');
    assert.equal(saved().new, '');
});

test('a changed row says it is not saved, and a refused field opens the rows around it', () => {
    const { find, set } = page();
    set('[name="night"]', '99');
    assert.equal(find('[data-row-changed]').classList.contains('hidden'), false);
    assert.equal(find('[data-row-badge]').classList.contains('hidden'), true);
    assert.equal(find('form').checkValidity(), false);
    assert.equal(find('[data-summary-row]').open, true);
    assert.equal(find('[data-link-body]').open, true);
});
