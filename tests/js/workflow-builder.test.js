// The workflow wizard: which questions are asked, what the last step says, and when there is something to publish.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initWorkflowBuilder } from '../../resources/js/workflow-builder.js';

const keys = ['plan', 'build', 'followups', 'uat', 'merge', 'scan', 'check'];
const published = {
    live_site: '0', plan_approvals: '1', build: '1', answer_reviews: true, fix_failed_checks: true, check_fix_limit: '3', resolve_conflicts: true,
    testing: 'before', security_scan: 'off', security_tickets: 'suggest', security_ticket_project: '',
    'jira[merged][moves]': 'ask', 'jira[merged][projects][SHOP][status]': '', 'jira[merged][projects][WEB][status]': '9',
};
const radios = (name, values, chosen) => values.map((value) => `<input type="radio" name="${name}" value="${value}" ${value === chosen ? 'checked' : ''}>`).join('');
const toggle = (name) => `<input type="hidden" name="${name}" value="0"><input type="checkbox" name="${name}" value="1" checked>`;

const overview = (text) => `<div data-overview><select name="example" id="workflow-example" data-example><option value="SHOP"></option><option value="none"></option></select><button type="button" data-check-moves></button><p>${text}</p><button type="button" data-go="merge">Change</button></div>`;

const open = ({ hash = '', attributes = 'data-draft="false"', testing = 'before' } = {}) => {
    const fields = {
        plan: radios('live_site', ['0', '1'], '0') + radios('plan_approvals', ['1', '2', '3'], '1'),
        build: radios('build', ['1', '0'], '1'),
        followups: toggle('answer_reviews') + toggle('fix_failed_checks') + '<div data-fix-limit><select name="check_fix_limit"><option value="1"></option><option value="3" selected></option></select></div>' + toggle('resolve_conflicts'),
        uat: radios('testing', ['before', 'after', 'none'], testing) + '<div data-when-testing></div>',
        // WEB's statuses couldn't be read, so its choice is only kept.
        merge: '<select name="jira[merged][moves]"><option value="ask" selected></option><option value="automatic"></option></select><select name="jira[merged][projects][SHOP][status]"><option value="" selected></option><option value="3"></option></select><input type="hidden" name="jira[merged][projects][WEB][status]" value="9">',
        scan: radios('security_scan', ['off', 'daily'], 'off') + '<details data-scan-tickets><select name="security_tickets"><option value="suggest" selected></option><option value="none"></option></select><div data-when-tickets><input name="security_ticket_project"></div></details>',
        check: `<input name="name" value="Standard" required><div data-summary>${overview('As published')}</div><p data-summary-failed hidden></p>`,
    };
    const { window } = new JSDOM(`<form data-workflow-builder data-preview="/preview" ${attributes} data-published='${JSON.stringify(published)}'><input type="hidden" name="_method" value="PUT"><input type="hidden" name="step">
        <nav data-steps hidden>${keys.map((key) => `<button type="button" data-go="${key}" data-rail="${key}"><i data-number></i><span class="block">${key}</span><i data-answer="${key}"></i><i data-changed="${key}"></i></button>`).join('')}</nav>
        <div data-progress hidden><p data-position></p><button type="button" data-skip data-go="check"></button></div>
        ${keys.map((key) => `<section data-step-panel="${key}"><h2 id="question-${key}" tabindex="-1"></h2>${fields[key]}</section>`).join('')}
        <button type="button" data-back></button><button name="action" value="draft" data-workflow-save></button><p data-clean-note></p>
        <button type="button" data-next><span data-next-label></span></button><button name="action" value="publish" data-workflow-publish></button><a data-finish></a></form>`, { url: `https://pilot.test/workflows/1${hash}` });
    const { document } = window;
    const sent = [];
    window.fetch = async (url, options) => {
        sent.push(Object.fromEntries(options.body));
        return { ok: !page.offline, status: page.offline ? 503 : 200, text: async () => overview(`Drawn ${sent.length}`) };
    };
    initWorkflowBuilder(document);
    const find = (selector) => document.querySelector(selector);

    const page = {
        window, find, sent, offline: false,
        settled: () => new Promise((resolve) => { setTimeout(resolve, 5); }),
        click: (selector) => find(selector).click(),
        text: (selector) => find(selector).textContent,
        shown: () => keys.filter((key) => !find(`[data-step-panel="${key}"]`).hidden),
        hidden: (selector) => find(selector).hidden,
        pick: (selector, value) => {
            find(selector).value = value;
            find(selector).dispatchEvent(new window.Event('change', { bubbles: true }));
        },
    };

    return page;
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
    assert.equal(page.text('[data-answer="uat"]'), 'After it\'s merged');
    assert.equal(page.hidden('[data-changed="uat"]'), false);

    page.click('[name="testing"][value="before"]');
    assert.equal(page.hidden('[data-workflow-publish]'), true);
});

test('a saved draft can be published, and shows how it differs from the version in use', () => {
    const page = open({ attributes: 'data-draft="true"', hash: '#step-check', testing: 'none' });
    assert.equal(page.hidden('[data-workflow-publish]'), false);
    assert.equal(page.hidden('[data-workflow-save]'), true);
    assert.equal(page.hidden('[data-changed="uat"]'), false);
    assert.equal(page.hidden('[data-when-testing]'), true);
});

test('stopping at the plan leaves out the questions about a pull request', () => {
    const page = open({ hash: '#step-build' });
    page.click('[name="build"][value="0"]');
    assert.equal(page.text('[data-position]'), 'Step 2 of 3');
    assert.equal(page.find('[data-rail="uat"]').disabled, true);
    assert.equal(page.text('[data-answer="uat"]'), 'Not needed');

    page.click('[data-next]');
    assert.deepEqual(page.shown(), ['check']);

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
    assert.match(page.text('[data-summary]'), /As published/);
});

test('a change to what happens in Jira marks its step, and one that can\'t be read counts as unchanged', () => {
    const page = open({ hash: '#step-merge' });
    assert.equal(page.hidden('[data-changed="merge"]'), true);

    page.pick('[name="jira[merged][projects][SHOP][status]"]', '3');
    assert.equal(page.hidden('[data-changed="merge"]'), false);
    assert.equal(page.hidden('[data-workflow-save]'), false);
});

test('the overview is redrawn from the unsaved form, never as a save', async () => {
    const page = open({ hash: '#step-merge' });
    page.click('[data-go="check"]');
    await page.settled();
    assert.equal(page.sent.length, 0);

    page.click('[data-go="merge"]');
    page.pick('[name="jira[merged][moves]"]', 'automatic');
    page.click('[data-next]');
    page.click('[data-next]');
    await page.settled();
    assert.equal(page.sent.length, 1);
    assert.equal(page.sent[0]['jira[merged][moves]'], 'automatic');
    assert.equal('_method' in page.sent[0], false);
    assert.match(page.text('[data-summary]'), /Drawn 1/);

    page.click('[data-check-moves]');
    await page.settled();
    assert.equal(page.sent[1].check_moves, '1');

    // The redrawn overview's own Change buttons still open their step.
    page.click('[data-summary] [data-go="merge"]');
    assert.deepEqual(page.shown(), ['merge']);
});

test('says so when the overview can\'t be redrawn, and tries again next time', async () => {
    const page = open({ hash: '#step-merge' });
    page.offline = true;
    page.pick('[name="jira[merged][moves]"]', 'automatic');
    page.click('[data-go="check"]');
    await page.settled();
    assert.equal(page.hidden('[data-summary-failed]'), false);

    page.offline = false;
    page.click('[data-go="merge"]');
    page.click('[data-go="check"]');
    await page.settled();
    assert.equal(page.hidden('[data-summary-failed]'), true);
});
