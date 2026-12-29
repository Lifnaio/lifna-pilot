// The Jira projects form: rules and removals only ever fill in the named fields that are saved.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { initJiraSettings } from '../../resources/js/jira-settings.js';

const labelRule = (id, value = '') => `<li data-label-rule="${id}" ${value ? '' : 'hidden'}>
    <span data-rule-shown></span><span data-rule-edit hidden><input name="routes[${id}]" value="${value}"></span>
    <button type="button" data-rule-change></button><button type="button" data-rule-remove></button></li>`;

const routes = `<form data-project-jira>
        <button type="button" data-rule-open></button>
        <ul>${labelRule(1, 'AUC')}${labelRule(2)}</ul>
        <div data-new-rule hidden><input id="new-rule-label"><select id="new-rule-repository"><option value="1"></option><option value="2"></option></select>
            <button type="button" data-rule-add></button><button type="button" data-rule-cancel></button></div>
    </form>`;

const project = `<form data-project-jira>
        <select data-link-repository><option value="" selected></option><option value="2"></option></select>
        <p><a data-workflow-name href="/w/1">Standard</a><span data-workflow-why>the team default</span></p>
        <script type="application/json" data-followed>{"":{"workflow":"Standard","url":"/w/1","own":false},"2":{"workflow":"Careful","url":"/w/2","own":true}}</script>
        <details id="advanced"><details data-summary-row><summary><i data-row-changed class="hidden"></i><i data-row-badge></i></summary><input name="night" type="number" max="50" value="10"></details></details>
    </form>`;

const list = `<section data-jira-project-list><button type="button" data-link-add></button>
        <form data-new-link hidden><input type="hidden" name="new" value="1"><input id="new-jira-project-input"><button type="button" data-link-cancel></button></form>
        <input data-link-search><p data-link-count></p>
        <ul><li data-search="shop bottle shop acme/shop standard"></li><li data-search="help help desk acme/api careful"></li><li data-search="web website acme/shop careful"></li></ul>
        <p data-link-none hidden></p></section>`;

const page = (html = routes) => {
    const { window } = new JSDOM(html);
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

test('removing a rule clears what is saved', () => {
    const { find, click, saved } = page();
    click('[data-label-rule="1"] [data-rule-remove]');
    assert.equal(saved()['routes[1]'], '');
    assert.equal(find('[data-label-rule="1"]').hidden, true);
});

test('choosing a repository says which workflow its tickets will follow before anything is saved', () => {
    const { find, set } = page(project);
    set('[data-link-repository]', '2');
    assert.equal(find('[data-workflow-name]').textContent, 'Careful');
    assert.equal(find('[data-workflow-name]').getAttribute('href'), '/w/2');
    assert.equal(find('[data-workflow-why]').textContent, 'chosen for that repository');
    set('[data-link-repository]', '');
    assert.equal(find('[data-workflow-name]').textContent, 'Standard');
    assert.equal(find('[data-workflow-why]').textContent, 'the team default');
});

test('the connected projects can be searched by project, repository or workflow', () => {
    const { find, fire } = page(list);
    const search = (words) => { find('[data-link-search]').value = words; fire('[data-link-search]', 'input'); };
    const shown = () => [...find('ul').children].filter((row) => !row.hidden).length;
    search('ACME/shop careful');
    assert.equal(shown(), 1);
    assert.equal(find('[data-link-count]').textContent, '1 of 3 projects');
    search('nothing here');
    assert.equal(shown(), 0);
    assert.equal(find('[data-link-none]').hidden, false);
    search('');
    assert.equal(shown(), 3);
    assert.equal(find('[data-link-none]').hidden, true);
});

test('connecting a project opens its form with the first field ready, and Cancel closes it', () => {
    const { find, click } = page(list);
    click('[data-link-add]');
    assert.equal(find('[data-new-link]').hidden, false);
    assert.equal(document.activeElement.id, 'new-jira-project-input');
    click('[data-link-cancel]');
    assert.equal(find('[data-new-link]').hidden, true);
    assert.equal(find('[data-link-add]').hidden, false);
});

test('a changed row says it is not saved, and a refused field opens the rows around it', () => {
    const { find, set } = page(project);
    set('[name="night"]', '99');
    assert.equal(find('[data-row-changed]').classList.contains('hidden'), false);
    assert.equal(find('[data-row-badge]').classList.contains('hidden'), true);
    assert.equal(find('form').checkValidity(), false);
    assert.equal(find('[data-summary-row]').open, true);
    assert.equal(find('#advanced').open, true);
});
