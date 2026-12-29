// The example task a workflow is followed with, on its page and on the wizard's last step. The server draws it, because it knows
// each Jira project's statuses. It only describes: nothing is saved and Jira is only read.
function example(form, url, state = () => '') {
    const root = form.ownerDocument;
    const window = root.defaultView;
    const summary = form.querySelector('[data-summary]');
    const failed = form.querySelector('[data-summary-failed]');
    let shown = state();
    let request = 0;

    const describe = async (extra = {}) => {
        const mine = ++request;
        const sent = state();
        const data = new window.FormData(form);
        data.delete('_method');
        Object.entries(extra).forEach(([name, set]) => data.set(name, set));
        summary.setAttribute('aria-busy', 'true');
        try {
            const response = await window.fetch(url, { method: 'POST', body: data, headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error(response.status);
            const html = await response.text();
            if (mine !== request) return;
            const focused = root.activeElement?.id;
            summary.innerHTML = html;
            if (focused && focused === 'workflow-example') root.getElementById(focused)?.focus();
            shown = sent;
            failed.hidden = true;
        } catch {
            if (mine === request) failed.hidden = false;
        } finally {
            if (mine === request) summary.removeAttribute('aria-busy');
        }
    };

    summary.addEventListener('change', (event) => { if (event.target.matches('[data-example]')) describe(); });
    summary.addEventListener('click', (event) => {
        const check = event.target.closest('[data-check-moves]');
        if (!check) return;
        check.disabled = true;
        describe({ check_moves: '1' }).finally(() => { check.disabled = false; });
    });

    return { refresh: () => { if (state() !== shown) describe(); } };
}

export function initWorkflowSummary(root = document) {
    const form = root.querySelector('[data-workflow-preview]');
    if (!form) return;
    form.addEventListener('submit', (event) => event.preventDefault());
    example(form, form.dataset.workflowPreview);
}

// The workflow wizard: one question at a time, with every answer in the list beside it, then a check before
// publishing. Without this script every question is on the page in order, so nothing here is needed to edit.
export function initWorkflowBuilder(root = document) {
    const window = root.defaultView;
    const { location, history } = window;
    const form = root.querySelector('[data-workflow-builder]');
    if (!form) return;

    const all = (selector) => [...form.querySelectorAll(selector)];
    const one = (selector) => form.querySelector(selector);
    const value = (name) => {
        const inputs = all(`[name="${name}"]:not([type="hidden"])`);
        if (inputs[0]?.type === 'radio') return inputs.find((input) => input.checked)?.value;
        return inputs[0]?.type === 'checkbox' ? inputs[0].checked : inputs[0]?.value;
    };
    const published = JSON.parse(form.dataset.published);
    const keys = all('[data-step-panel]').map((panel) => panel.dataset.stepPanel);
    const read = () => Object.fromEntries(Object.keys(published).map((name) => [name, value(name)]));
    const builds = () => value('build') === '1';
    // A workflow that stops at the plan has no pull request to follow up or test, so those questions are left out.
    // The server turns them off when it saves.
    const needed = (key) => builds() || !['followups', 'uat', 'scan'].includes(key);
    const path = () => keys.filter(needed);
    const state = () => JSON.stringify([read(), value('name')]);

    const asked = location.hash.replace('#step-', '');
    let current = path().includes(asked) ? asked : keys[0];
    let leaving = false;
    const clean = state();
    // Fields that can't be changed just now have only a hidden input, and so no value to compare.
    const fields = Object.fromEntries(keys.map((key) => [key, Object.keys(published).filter((name) => one(`[data-step-panel="${key}"] [name="${name}"]:not([type="hidden"])`))]));
    const changed = (key) => needed(key) && fields[key].some((name) => value(name) !== published[name]);

    const overview = example(form, form.dataset.preview, state);

    const update = () => {
        // A ticket only reaches the moments its task does.
        all('[data-jira-event]').forEach((moment) => {
            const event = moment.dataset.jiraEvent;
            moment.hidden = !['picked_up', 'plan_approved'].includes(event) && (!builds() || (['uat', 'tested'].includes(event) && value('testing') === 'none'));
            moment.querySelector('[data-jira-answer]').textContent = momentAnswer(moment);
        });
        const now = answers(read());
        now.jira = jiraAnswer(all('[data-jira-event]').filter((moment) => !moment.hidden));
        const steps = path();
        const at = steps.indexOf(current);
        const last = current === 'check';

        one('[data-when-tickets]').hidden = value('security_tickets') === 'none';
        one('[data-fix-limit]').hidden = !value('fix_failed_checks');
        const dirty = state() !== clean;

        all('[data-step-panel]').forEach((panel) => { panel.hidden = panel.dataset.stepPanel !== current; });
        all('[data-rail]').forEach((item) => {
            const key = item.dataset.rail;
            item.disabled = !needed(key);
            item.querySelector('[data-number]').textContent = needed(key) ? steps.indexOf(key) + 1 : '–';
            key === current ? item.setAttribute('aria-current', 'step') : item.removeAttribute('aria-current');
        });
        all('[data-segment]').forEach((bar) => {
            bar.hidden = !needed(bar.dataset.segment);
            bar.toggleAttribute('data-on', steps.indexOf(bar.dataset.segment) <= at);
        });
        all('[data-answer]').forEach((item) => { item.textContent = now[item.dataset.answer] ?? ''; });
        all('[data-changed]').forEach((item) => { item.hidden = !changed(item.dataset.changed); });

        one('[name="step"]').value = current;
        one('[data-position]').textContent = `Step ${at + 1} of ${steps.length}`;
        one('[data-skip]').hidden = last;
        one('[data-back]').hidden = at === 0;
        one('[data-next]').hidden = last;
        one('[data-next-label]').textContent = last ? '' : `: ${one(`[data-rail="${steps[at + 1]}"] .block`).textContent}`;
        const ready = dirty || form.dataset.draft === 'true';
        one('[data-workflow-save]').hidden = !dirty;
        // Not beside a Next that already goes there.
        one('[data-review]').hidden = last || steps[at + 1] === 'check' || !ready;
        one('[data-workflow-publish]').hidden = !last || !ready;
        one('[data-finish]').hidden = !last || ready;
        one('[data-clean-note]').hidden = !last || ready;
        return dirty;
    };

    const go = (key) => {
        current = key;
        update();
        if (key === 'check') overview.refresh();
        history.replaceState(null, '', '#step-' + key);
        one(`#question-${key}`).focus({ preventScroll: true });
        if (form.getBoundingClientRect().top < 0) form.scrollIntoView({ block: 'start' });
    };

    form.setAttribute('data-ready', '');
    update();
    one('[data-summary]').addEventListener('click', (event) => {
        const change = event.target.closest('[data-go]');
        if (change) go(change.dataset.go);
    });

    one('[data-steps]').hidden = false;
    one('[data-progress]').hidden = false;
    all('[data-go]').filter((button) => !button.closest('[data-summary]')).forEach((button) => button.addEventListener('click', () => go(button.dataset.go)));
    one('[data-next]').addEventListener('click', () => go(path()[path().indexOf(current) + 1]));
    one('[data-review]').addEventListener('click', () => go('check'));
    one('[data-back]').addEventListener('click', () => go(path()[path().indexOf(current) - 1]));
    // Enter in a box moves on, as Next does, rather than saving a draft.
    form.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.target.tagName !== 'INPUT') return;
        event.preventDefault();
        if (current !== 'check') one('[data-next]').click();
    });
    // The browser can't point at a box on a step that isn't showing, so open the step first.
    form.addEventListener('invalid', (event) => {
        const key = event.target.closest('[data-step-panel]')?.dataset.stepPanel;
        if (key && key !== current) go(key);
    }, true);
    all('[name="security_scan"]').forEach((input) => input.addEventListener('change', () => { one('[data-scan-tickets]').open = value('security_scan') === 'daily'; }));
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    form.addEventListener('submit', () => { leaving = true; });
    window.addEventListener('pageshow', () => { leaving = false; update(); });
    window.addEventListener('beforeunload', (event) => { if (update() && !leaving) event.preventDefault(); });
}

// What happens at one moment, read from every Jira project's own field.
function momentAnswer(moment) {
    const rows = [...moment.querySelectorAll('[data-jira-project]')].map((row) => {
        const field = row.querySelector('select');
        const saved = row.querySelector('input[type="hidden"][name$="[status]"]');
        return {
            to: field ? (field.value && (field.selectedOptions[0].dataset.name ?? 'a status Jira no longer has')) : (saved?.value && 'the status you chose'),
            comments: row.querySelector('input[type="checkbox"]')?.checked ?? false,
        };
    });
    const moved = rows.filter((row) => row.to);
    const comments = rows.filter((row) => row.comments).length;
    const names = [...new Set(moved.map((row) => row.to))];
    const some = (count) => (count === rows.length || rows.length === 1 ? '' : ` for ${count} of ${rows.length} projects`);
    const does = [
        names.length === 1 && `moves to ${names[0]}${some(moved.length)}`,
        names.length > 1 && `moves to different statuses${some(moved.length)}`,
        moment.querySelector('input[type="checkbox"][name$="[assign]"]')?.checked && 'assigns it',
        comments > 0 && `comments${some(comments)}`,
    ].filter(Boolean).join(', ');

    return does ? does[0].toUpperCase() + does.slice(1) : 'Nothing happens';
}

function jiraAnswer(moments) {
    const used = moments.filter((moment) => momentAnswer(moment) !== 'Nothing happens').length;
    return used ? `Changes the ticket at ${used} of ${moments.length} moments` : 'Tickets are left alone';
}

// What each step is set to, in the words the list uses.
function answers(set) {
    const builds = set.build === '1';
    const may = [
        set.answer_reviews && 'answers reviews',
        set.fix_failed_checks && `fixes failed checks (${set.check_fix_limit} ${set.check_fix_limit === '1' ? 'try' : 'tries'})`,
        set.resolve_conflicts && 'resolves conflicts',
    ].filter(Boolean);
    const reads = set.live_site === '1' ? 'Reads the code and the live site' : 'Reads the code';
    const people = { 1: 'One person approves', 2: 'Two people approve', 3: 'Three people approve' }[set.plan_approvals];
    const tickets = { suggest: 'asks before making tickets', create: 'makes tickets', none: 'no tickets' }[set.security_tickets];
    const unless = (text) => (builds ? text : 'Not needed');

    return {
        plan: `${reads}. ${people}`,
        build: builds ? 'Pilot writes the change' : 'Stops at the plan',
        followups: unless(may.length ? `Pilot ${may.join(', ').replace(/, ([^,]*)$/, ' and $1')}` : 'Pilot only reports activity'),
        uat: unless({ before: 'Before it\'s merged', after: 'After it\'s merged', none: 'No testing step' }[set.testing]),
        scan: unless(set.security_scan === 'daily' ? `Every day, ${tickets}` : 'Off'),
    };
}
