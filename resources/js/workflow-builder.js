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
    const viewOnly = form.hasAttribute('data-view-only');
    const keys = all('[data-step-panel]').map((panel) => panel.dataset.stepPanel);
    const read = () => Object.fromEntries(Object.keys(published).map((name) => [name, value(name)]));
    const builds = () => value('build') === '1';
    // A workflow that stops at the plan has no pull request to follow up or test, so those questions are left out.
    // The server turns them off when it saves.
    const needed = (key) => builds() || !['followups', 'uat', 'scan', 'always'].includes(key);
    const path = () => keys.filter(needed);
    const state = () => JSON.stringify([read(), value('name')]);

    const asked = location.hash.replace('#step-', '');
    let current = viewOnly ? 'check' : path().includes(asked) ? asked : keys[0];
    let leaving = false;
    const before = answers(published);
    const clean = state();

    // The scan's line doesn't spell out the ticket fields, so a change to only those is found here.
    const ticketFields = () => builds() && Object.keys(published).some((name) => name.startsWith('security_ticket_') && value(name) !== published[name]);
    const changed = (key, now) => needed(key) && (now[key] !== before[key] || (key === 'scan' && ticketFields()));

    const update = () => {
        const now = answers(read());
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
        all('[data-changed]').forEach((item) => { item.hidden = !changed(item.dataset.changed, now); });
        all('[data-value]').forEach((item) => { item.textContent = now[item.dataset.value]; });
        all('[data-row]').forEach((row) => { row.hidden = !needed(row.dataset.row); });
        all('[data-state-group]').forEach((group) => { group.hidden = [...group.querySelectorAll('[data-row]')].every((row) => row.hidden); });
        all('[data-was]').forEach((item) => {
            const key = item.dataset.was;
            item.hidden = viewOnly || !changed(key, now);
            item.querySelector('[data-was-text]').textContent = now[key] === before[key] ? 'Ticket details changed' : `Changed. Was: ${before[key]}`;
        });

        if (viewOnly) return false;

        one('[name="step"]').value = current;
        one('[data-position]').textContent = `Step ${at + 1} of ${steps.length}`;
        one('[data-skip]').hidden = last;
        one('[data-back]').hidden = at === 0;
        one('[data-next]').hidden = last;
        one('[data-next-label]').textContent = last ? '' : `: ${one(`[data-rail="${steps[at + 1]}"] .block`).textContent}`;
        const ready = dirty || form.dataset.draft === 'true';
        one('[data-workflow-save]').hidden = !dirty;
        one('[data-workflow-publish]').hidden = !last || !ready;
        one('[data-finish]').hidden = !last || ready;
        one('[data-clean-note]').hidden = !last || ready;
        return dirty;
    };

    const go = (key) => {
        current = key;
        update();
        history.replaceState(null, '', '#step-' + key);
        one(`#question-${key}`).focus({ preventScroll: true });
        if (form.getBoundingClientRect().top < 0) form.scrollIntoView({ block: 'start' });
    };

    one('[data-summary]').hidden = false;
    form.setAttribute('data-ready', '');
    update();
    if (viewOnly) return;

    one('[data-steps]').hidden = false;
    one('[data-progress]').hidden = false;
    all('[data-go]').forEach((button) => button.addEventListener('click', () => go(button.dataset.go)));
    one('[data-next]').addEventListener('click', () => go(path()[path().indexOf(current) + 1]));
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

// What each step is set to, in the words the list and the last step use.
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
        'plan-reads': reads,
        'plan-approvals': people,
        plan: `${reads}. ${people}`,
        build: builds ? 'Pilot writes the change' : 'Stops at the plan',
        followups: unless(may.length ? `Pilot ${may.join(', ').replace(/, ([^,]*)$/, ' and $1')}` : 'Pilot only reports activity'),
        uat: unless({ before: 'Before it\'s merged', after: 'After it\'s merged', none: 'No testing step' }[set.testing]),
        tickets: set.ticket_updates === 'suggest' ? 'Asks before each comment' : 'Posts comments automatically',
        scan: unless(set.security_scan === 'daily' ? `Every day, ${tickets}` : 'Off'),
    };
}
