// The workflow wizard: which questions are asked, what the last step says, and when there is something to publish.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initWorkflowBuilder, initWorkflowSummary } from '../../resources/js/workflow-builder.js';
import { initWorkflowJira } from '../../resources/js/workflow-jira.js';

const keys = ['plan', 'build', 'followups', 'uat', 'scan', 'jira', 'check'];
const published = {
    live_site: '0', plan_approvals: '1', build: '1', answer_reviews: true, fix_failed_checks: true, check_fix_limit: '3', resolve_conflicts: true,
    testing: 'before', security_scan: 'off', security_tickets: 'suggest', security_ticket_project: '',
    'jira[merged][moves]': 'ask', 'jira[merged][projects][SHOP][status]': '', 'jira[merged][projects][WEB][status]': '9',
};
const radios = (name, values, chosen) => values.map((value) => `<input type="radio" name="${name}" value="${value}" ${value === chosen ? 'checked' : ''}>`).join('');
const toggle = (name) => `<input type="hidden" name="${name}" value="0"><input type="checkbox" name="${name}" value="1" checked>`;

const overview = (text) => `<div data-overview><select name="example" id="workflow-example" data-example><option value="SHOP"></option><option value="none"></option></select><button type="button" data-check-moves></button><p>${text}</p><button type="button" data-go="jira">Change</button></div>`;

const open = ({ hash = '', attributes = 'data-draft="false"', testing = 'before' } = {}) => {
    const fields = {
        plan: radios('live_site', ['0', '1'], '0') + radios('plan_approvals', ['1', '2', '3'], '1'),
        build: radios('build', ['1', '0'], '1'),
        followups: toggle('answer_reviews') + toggle('fix_failed_checks') + '<div data-fix-limit><select name="check_fix_limit"><option value="1"></option><option value="3" selected></option></select></div>' + toggle('resolve_conflicts'),
        uat: radios('testing', ['before', 'after', 'none'], testing),
        // WEB's statuses couldn't be read, so its choice is only kept.
        scan: radios('security_scan', ['off', 'daily'], 'off') + '<details data-scan-tickets><select name="security_tickets"><option value="suggest" selected></option><option value="none"></option></select><div data-when-tickets><input name="security_ticket_project"></div></details>',
        jira: '<details data-jira-event="picked_up"><span data-jira-answer></span></details><details data-jira-event="tested"><span data-jira-answer></span></details><details data-jira-event="merged"><span data-jira-answer></span><select name="jira[merged][moves]"><option value="ask" selected></option><option value="automatic"></option></select><div data-jira-project="SHOP"><select name="jira[merged][projects][SHOP][status]"><option value="" selected></option><option value="3" data-name="Released"></option></select></div><div data-jira-project="WEB"><input type="hidden" name="jira[merged][projects][WEB][status]" value="9"></div></details>',
        check: `<input name="name" value="Standard" required><div data-summary>${overview('As published')}</div><p data-summary-failed hidden></p>`,
    };
    const { window } = new JSDOM(`<form data-workflow-builder data-preview="/preview" ${attributes} data-published='${JSON.stringify(published)}'><input type="hidden" name="_method" value="PUT"><input type="hidden" name="step">
        <nav data-steps hidden>${keys.map((key) => `<button type="button" data-go="${key}" data-rail="${key}"><i data-number></i><span class="block">${key}</span><i data-answer="${key}"></i><i data-changed="${key}"></i></button>`).join('')}</nav>
        <div data-progress hidden><p data-position></p><button type="button" data-skip data-go="check"></button></div>
        ${keys.map((key) => `<section data-step-panel="${key}"><h2 id="question-${key}" tabindex="-1"></h2>${fields[key]}</section>`).join('')}
        <button type="button" data-back></button><button type="button" data-review></button><button name="action" value="draft" data-workflow-save></button><p data-clean-note></p>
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
});

test('stopping at the plan leaves out the questions about a pull request', () => {
    const page = open({ hash: '#step-build' });
    page.click('[name="build"][value="0"]');
    assert.equal(page.text('[data-position]'), 'Step 2 of 4');
    assert.equal(page.find('[data-rail="uat"]').disabled, true);
    assert.equal(page.text('[data-answer="uat"]'), 'Not needed');

    page.click('[data-next]');
    assert.deepEqual(page.shown(), ['jira']);
    assert.equal(page.hidden('[data-jira-event="merged"]'), true);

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
    assert.deepEqual(page.shown(), ['jira']);

    page.click('[data-go="plan"]');
    page.find('[name="name"]').value = '';
    page.find('form').checkValidity();
    assert.deepEqual(page.shown(), ['check']);
});

test('the summary redraws its example and checks moves, as the version in use', async () => {
    const { window } = new JSDOM(`<form data-workflow-preview="/preview"><input type="hidden" name="published" value="1"><div data-summary>${overview('As published')}</div><p data-summary-failed hidden></p></form>`, { url: 'https://pilot.test/workflows/1' });
    const { document } = window;
    const sent = [];
    window.fetch = async (url, options) => { sent.push(Object.fromEntries(options.body)); return { ok: true, status: 200, text: async () => overview('Drawn') }; };
    initWorkflowSummary(document);

    document.querySelector('[data-example]').dispatchEvent(new window.Event('change', { bubbles: true }));
    await new Promise((resolve) => { setTimeout(resolve, 5); });
    document.querySelector('[data-check-moves]').click();

    assert.deepEqual(sent, [{ published: '1', example: 'SHOP' }, { published: '1', example: 'SHOP', check_moves: '1' }]);
});

test('Jira projects that agree are set once, each with its own status, and the exceptions stand alone', () => {
    const row = (key, statuses, chosen, comment = false) => `<div data-jira-project="${key}"><select name="${key}"><option value="">Leave</option>${Object.entries(statuses).map(([id, name]) => `<option value="${id}" data-name="${name}" ${id === chosen ? 'selected' : ''}>${name}</option>`).join('')}</select>
        <input type="checkbox" ${comment ? 'checked' : ''}><p data-shared-missing hidden></p><button type="button" data-shared-return hidden></button></div>`;
    const { window } = new JSDOM(`<div data-jira-group><div data-jira-shared hidden><select data-shared-status><option value=""></option><option value="Doing"></option><option value="Review"></option></select><input type="checkbox" data-shared-comment><p data-shared-with></p><div data-shared-except><select data-shared-pick><option value=""></option></select></div></div>
        ${row('SHOP', { 11: 'Doing', 12: 'Review' }, '11')}${row('WEB', { 21: 'Doing' }, '21')}${row('OPS', { 31: 'Doing', 32: 'Review' }, '')}</div>`);
    const { document } = window;
    const value = (key) => document.querySelector(`[name="${key}"]`).value;
    const alone = () => [...document.querySelectorAll('[data-jira-project]')].filter((item) => !item.hidden).map((item) => item.dataset.jiraProject);
    const set = (selector, to) => { const field = document.querySelector(selector); field.value = to; field.dispatchEvent(new window.Event('change', { bubbles: true })); };
    initWorkflowJira(document);

    assert.equal(document.querySelector('[data-shared-status]').value, 'Doing', 'what most of them do');
    assert.deepEqual([value('SHOP'), value('WEB'), value('OPS')], ['11', '21', ''], 'opening it changes nothing');
    assert.deepEqual(alone(), ['OPS']);

    set('[data-shared-status]', 'Review');
    assert.deepEqual([value('SHOP'), value('WEB'), value('OPS')], ['12', '', ''], 'its own status by name, never another project\'s');
    assert.deepEqual(alone(), ['WEB', 'OPS']);
    assert.match(document.querySelector('[data-jira-project="WEB"] [data-shared-missing]').textContent, /WEB has no status called Review/);

    set('[data-shared-status]', 'Doing');
    assert.deepEqual([value('WEB'), alone()], ['21', ['OPS']], 'asked again once it can follow');

    set('[data-shared-pick]', 'SHOP');
    assert.deepEqual(alone(), ['SHOP', 'OPS']);
    document.querySelector('[data-jira-project="OPS"] [data-shared-return]').click();
    assert.deepEqual([value('OPS'), alone()], ['31', ['SHOP']]);
});

test('a change to what happens in Jira marks its step, and one that can\'t be read counts as unchanged', () => {
    const page = open({ hash: '#step-jira' });
    assert.equal(page.hidden('[data-changed="jira"]'), true);

    page.pick('[name="jira[merged][projects][SHOP][status]"]', '3');
    assert.equal(page.hidden('[data-changed="jira"]'), false);
    assert.equal(page.hidden('[data-workflow-save]'), false);
});

test('the overview is redrawn from the unsaved form, never as a save', async () => {
    const page = open({ hash: '#step-jira' });
    page.click('[data-go="check"]');
    await page.settled();
    assert.equal(page.sent.length, 0);

    page.click('[data-go="jira"]');
    page.pick('[name="jira[merged][moves]"]', 'automatic');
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
    page.click('[data-summary] [data-go="jira"]');
    assert.deepEqual(page.shown(), ['jira']);
});

test('says so when the overview can\'t be redrawn, and tries again next time', async () => {
    const page = open({ hash: '#step-jira' });
    page.offline = true;
    page.pick('[name="jira[merged][moves]"]', 'automatic');
    page.click('[data-go="check"]');
    await page.settled();
    assert.equal(page.hidden('[data-summary-failed]'), false);

    page.offline = false;
    page.click('[data-go="jira"]');
    page.click('[data-go="check"]');
    await page.settled();
    assert.equal(page.hidden('[data-summary-failed]'), true);
});

test('each moment says what happens to the ticket, and moments its task never reaches are left out', () => {
    const page = open({ hash: '#step-jira' });
    const answer = (event) => page.text(`[data-jira-event="${event}"] [data-jira-answer]`);
    assert.equal(answer('merged'), 'Moves to the status you chose for 1 of 2 projects');
    assert.equal(answer('picked_up'), 'Nothing happens');
    page.pick('[name="jira[merged][projects][SHOP][status]"]', '3');
    assert.equal(answer('merged'), 'Moves to different statuses');
    assert.equal(page.text('[data-answer="jira"]'), 'Changes the ticket at 1 of 3 moments');

    const untested = open({ testing: 'none' });
    assert.equal(untested.hidden('[data-jira-event="tested"]'), true);
    assert.equal(untested.hidden('[data-jira-event="merged"]'), false);
});

test('one stage can be changed on its own and taken straight to the check', () => {
    const page = open({ hash: '#step-plan' });
    assert.equal(page.hidden('[data-review]'), true);
    const two = page.find('[name="plan_approvals"][value="2"]');
    two.checked = true;
    two.dispatchEvent(new page.window.Event('change', { bubbles: true }));
    assert.equal(page.hidden('[data-review]'), false);
    page.click('[data-review]');
    assert.deepEqual(page.shown(), ['check']);
    assert.equal(page.hidden('[data-workflow-publish]'), false);
});
