// New task's form as people choose repositories, and the ticket search that opens a pasted link.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initStartTask } from '../../resources/js/start-task.js';
import { initTicketSearch } from '../../resources/js/ticket-search.js';

const policies = {
    repositories: {
        1: { name: 'acme/shop', workflow_id: 5, workflow: 'Standard', version: 1, approvals: 1 },
        2: { name: 'acme/api', workflow_id: 6, workflow: 'Careful', version: 3, approvals: 2 },
    },
    workflows: {},
    pickup: { 5: 'It stays as it is.', 6: 'It moves to Doing.' },
};

const page = ({ main = '', fields = '' } = {}) => {
    const { window } = new JSDOM(`<form data-start-task>
        <div data-start-repositories data-limit="5" ${main && `data-main="${main}"`}>
            <div data-lifna-combobox><input role="combobox"></div><ul data-repository-chips></ul><span data-repository-fields>${fields}</span>
        </div>
        <p data-workflow-summary></p><ul data-workflow-checks></ul><p data-pickup-effect></p>
        <script type="application/json" data-workflow-policies>${JSON.stringify(policies)}</script>
        <template data-missing="repositories"><p id="repositories-error">Choose at least one repository.</p></template>
        <button data-start-submit>Pick up</button></form>`);
    Object.assign(globalThis, { window, document: window.document, CSS: { escape: String } });
    initStartTask();
    const root = document.querySelector('[data-start-repositories]');
    return {
        choose: (...values) => root.dispatchEvent(new window.CustomEvent('lifna:change', { detail: { values } })),
        sent: () => [...root.querySelectorAll('[data-repository-fields] input')].map((input) => `${input.name}=${input.value}`),
        submit: () => document.querySelector('form').dispatchEvent(new window.Event('submit', { cancelable: true })),
    };
};

test('an issue keeps its own repository first, with no way to remove it', () => {
    const form = page({ main: '1', fields: '<input name="repository_id" value="1">' });
    form.choose('2');
    assert.deepEqual(form.sent(), ['repository_id=1', 'also[]=2']);
    form.choose();
    assert.deepEqual(form.sent(), ['repository_id=1']);
    assert.equal(document.querySelector('[data-repository-chip="1"] button'), null);
});

test('a Jira ticket with no repository chosen is not sent, and says why', () => {
    const form = page();
    assert.equal(form.submit(), false);
    assert.match(document.body.textContent, /Choose at least one repository/);
    form.choose('1');
    assert.equal(form.submit(), true);
});

test('what happens to the Jira ticket follows the workflow the chosen repositories bring', () => {
    const form = page();
    const effect = () => document.querySelector('[data-pickup-effect]').textContent;
    assert.match(effect(), /Choose a repository/);
    form.choose('1');
    assert.equal(effect(), 'It stays as it is.');
    // The second repository asks for more approvals, so its workflow is the one the task follows.
    form.choose('1', '2');
    assert.equal(effect(), 'It moves to Doing.');
    form.choose();
    assert.match(effect(), /Choose a repository/);
});

test('pasting a link opens it; pasting words waits', async () => {
    const { window } = new JSDOM('<form data-ticket-search><input name="q"></form>');
    Object.assign(globalThis, { window, document: window.document });
    initTicketSearch();
    const input = document.querySelector('input');
    let sent = 0;
    document.querySelector('form').requestSubmit = () => { sent += 1; };
    const paste = async (text) => {
        input.value = text;
        input.dispatchEvent(new window.Event('paste'));
        await new Promise((resolve) => { setTimeout(resolve, 5); });
    };
    await paste('gift wrap');
    assert.equal(sent, 0);
    await paste(' https://acme.atlassian.net/browse/SHOP-12 ');
    assert.equal(sent, 1);
});

test('choosing a Jira project leaves only its own statuses', () => {
    const { window } = new JSDOM(`<form data-ticket-search><input name="q">
        <select data-jira-project-filter><option value=""></option><option>SHOP</option><option>HELP</option></select>
        <select name="status"><option value="open">Not done</option><option value="status:1,2" data-jira-projects="SHOP HELP">In Review</option><option value="status:3" data-jira-projects="HELP" selected>Waiting</option></select></form>`);
    Object.assign(globalThis, { window, document: window.document });
    initTicketSearch();
    const project = document.querySelector('[data-jira-project-filter]');
    const status = document.querySelector('[name="status"]');
    const choose = (key) => { project.value = key; project.dispatchEvent(new window.Event('change')); };
    const offered = () => [...status.options].filter((option) => !option.hidden).map((option) => option.textContent);
    choose('SHOP');
    assert.deepEqual(offered(), ['Not done', 'In Review']);
    assert.equal(status.value, 'open');
    choose('');
    assert.deepEqual(offered(), ['Not done', 'In Review', 'Waiting']);
});
