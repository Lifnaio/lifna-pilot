// The workflow wizard: which questions are asked, what the last step says, and when there is something to publish.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initWorkflowBuilder } from '../../resources/js/workflow-builder.js';

const keys = ['plan', 'build', 'followups', 'uat', 'tickets', 'scan', 'check'];
const published = {
    live_site: '0', plan_approvals: '1', build: '1', answer_reviews: true, fix_failed_checks: true, check_fix_limit: '3', resolve_conflicts: true,
    testing: 'before', ticket_updates: 'suggest', security_scan: 'off', security_tickets: 'suggest', security_ticket_project: '',
};
const radios = (name, values, chosen) => values.map((value) => `<input type="radio" name="${name}" value="${value}" ${value === chosen ? 'checked' : ''}>`).join('');
const toggle = (name) => `<input type="hidden" name="${name}" value="0"><input type="checkbox" name="${name}" value="1" checked>`;

const open = ({ hash = '', attributes = 'data-draft="false"', testing = 'before' } = {}) => {
    const fields = {
        plan: radios('live_site', ['0', '1'], '0') + radios('plan_approvals', ['1', '2', '3'], '1'),
        build: radios('build', ['1', '0'], '1'),
        followups: toggle('answer_reviews') + toggle('fix_failed_checks') + '<div data-fix-limit><select name="check_fix_limit"><option value="1"></option><option value="3" selected></option></select></div>' + toggle('resolve_conflicts'),
        uat: radios('testing', ['before', 'after', 'none'], testing),
        tickets: radios('ticket_updates', ['suggest', 'automatic'], 'suggest'),
        scan: radios('security_scan', ['off', 'daily'], 'off') + '<details data-scan-tickets><select name="security_tickets"><option value="suggest" selected></option><option value="none"></option></select><div data-when-tickets><input name="security_ticket_project"></div></details>',
        check: `<input name="name" value="Standard" required><div data-summary hidden>${['build', 'followups', 'uat', 'scan', 'always'].map((key) => `<div data-state-group><p data-row="${key}"><b data-value="${key}"></b><i data-was="${key}"><span data-was-text></span></i></p></div>`).join('').replace('<b data-value="always"></b><i data-was="always"><span data-was-text></span></i>', '')}</div>`,
    };
    const { window } = new JSDOM(`<form data-workflow-builder ${attributes} data-published='${JSON.stringify(published)}'><input type="hidden" name="step">
        <nav data-steps hidden>${keys.map((key) => `<button type="button" data-go="${key}" data-rail="${key}"><i data-number></i><span class="block">${key}</span><i data-answer="${key}"></i><i data-changed="${key}"></i></button>`).join('')}</nav>
        <div data-progress hidden><p data-position></p><button type="button" data-skip data-go="check"></button></div>
        ${keys.map((key) => `<section data-step-panel="${key}"><h2 id="question-${key}" tabindex="-1"></h2>${fields[key]}</section>`).join('')}
        <button type="button" data-back></button><button name="action" value="draft" data-workflow-save></button><p data-clean-note></p>
        <button type="button" data-next><span data-next-label></span></button><button name="action" value="publish" data-workflow-publish></button><a data-finish></a></form>`, { url: `https://pilot.test/workflows/1${hash}` });
    const { document } = window;
    initWorkflowBuilder(document);
    const find = (selector) => document.querySelector(selector);

    return {
        window, find,
        click: (selector) => find(selector).click(),
        text: (selector) => find(selector).textContent,
        shown: () => keys.filter((key) => !find(`[data-step-panel="${key}"]`).hidden),
        hidden: (selector) => find(selector).hidden,
    };
};

test('asks one question at a time and moves with Next and Back', () => {
    const page = open();
    assert.deepEqual(page.shown(), ['plan']);
    assert.equal(page.hidden('[data-back]'), true);
    assert.equal(page.text('[data-position]'), 'Step 1 of 7');

    page.click('[data-next]');
    assert.deepEqual(page.shown(), ['build']);
    assert.equal(page.find('[name="step"]').value, 'build');
    assert.equal(page.window.document.activeElement.id, 'question-build');

    page.click('[data-back]');
    assert.deepEqual(page.shown(), ['plan']);
});

test('opens at the step in the address', () => {
    assert.deepEqual(open({ hash: '#step-uat' }).shown(), ['uat']);
    assert.deepEqual(open({ hash: '#step-nowhere' }).shown(), ['plan']);
});

test('offers to publish only on the last step, and only when something changed', () => {
    const page = open();
    page.click('[data-go="check"]');
    assert.equal(page.hidden('[data-workflow-publish]'), true);
    assert.equal(page.hidden('[data-finish]'), false);

    page.click('[name="testing"][value="after"]');
    assert.equal(page.hidden('[data-workflow-publish]'), false);
    assert.equal(page.hidden('[data-workflow-save]'), false);
    assert.equal(page.text('[data-value="uat"]'), 'After it\'s merged');
    assert.equal(page.text('[data-was="uat"]'), 'Changed. Was: Before it\'s merged');

    page.click('[name="testing"][value="before"]');
    assert.equal(page.hidden('[data-workflow-publish]'), true);
});

test('a saved draft can be published, and shows how it differs from the version in use', () => {
    const page = open({ attributes: 'data-draft="true"', hash: '#step-check', testing: 'none' });
    assert.equal(page.hidden('[data-workflow-publish]'), false);
    assert.equal(page.hidden('[data-workflow-save]'), true);
    assert.equal(page.text('[data-was="uat"]'), 'Changed. Was: Before it\'s merged');
});

test('stopping at the plan leaves out the questions about a pull request', () => {
    const page = open({ hash: '#step-build' });
    page.click('[name="build"][value="0"]');
    assert.equal(page.text('[data-position]'), 'Step 2 of 4');
    assert.equal(page.find('[data-rail="uat"]').disabled, true);
    assert.equal(page.text('[data-answer="uat"]'), 'Not needed');

    page.click('[data-next]');
    assert.deepEqual(page.shown(), ['tickets']);
    page.click('[data-next]');
    assert.deepEqual(page.shown(), ['check']);
    assert.equal(page.hidden('[data-row="always"]'), true);

    page.click('[data-go="build"]');
    page.click('[name="build"][value="1"]');
    assert.equal(page.text('[data-answer="uat"]'), 'Before it\'s merged');
});

test('a change to only the scan\'s ticket details is marked', () => {
    const page = open({ hash: '#step-scan' });
    const project = page.find('[name="security_ticket_project"]');
    project.value = 'SEC';
    project.dispatchEvent(new page.window.Event('input', { bubbles: true }));
    assert.equal(page.hidden('[data-changed="scan"]'), false);
    assert.equal(page.text('[data-was="scan"]'), 'Ticket details changed');
});

test('Enter in a box moves on instead of saving, and an empty name opens its step', () => {
    const page = open({ hash: '#step-scan' });
    const enter = new page.window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
    page.find('[name="security_ticket_project"]').dispatchEvent(enter);
    assert.equal(enter.defaultPrevented, true);
    assert.deepEqual(page.shown(), ['check']);

    page.click('[data-go="plan"]');
    page.find('[name="name"]').value = '';
    page.find('form').checkValidity();
    assert.deepEqual(page.shown(), ['check']);
});

test('people who can only look see what the workflow does', () => {
    const page = open({ attributes: 'data-draft="false" data-view-only' });
    assert.deepEqual(page.shown(), ['check']);
    assert.equal(page.hidden('[data-steps]'), true);
    assert.equal(page.hidden('[data-summary]'), false);
    assert.equal(page.text('[data-value="build"]'), 'Pilot writes the change');
});
