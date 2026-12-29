// Jira settings. Every value lives in a named field that is always in its form; this only shows, hides and fills those fields,
// so what is saved never depends on what happens to be open.
export function initJiraSettings(root = document) {
    initProjects(root);
    root.querySelectorAll('form[data-project-jira]').forEach(initForm);
}

/** The list of connected Jira projects: search it, and connect another. */
function initProjects(root) {
    const list = root.querySelector('[data-jira-project-list]');
    if (!list) return;

    const form = list.querySelector('[data-new-link]');
    const add = list.querySelector('[data-link-add]');
    const open = (visible) => {
        form.hidden = !visible;
        add.hidden = visible;
        add.setAttribute('aria-expanded', String(visible));
        (visible ? form.querySelector('input:not([type="hidden"])') : add).focus();
    };
    add.addEventListener('click', () => open(true));
    form.querySelector('[data-link-cancel]')?.addEventListener('click', () => open(false));

    const search = list.querySelector('[data-link-search]');
    search?.addEventListener('input', () => {
        const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
        const rows = [...list.querySelectorAll('[data-search]')];
        rows.forEach((row) => { row.hidden = !words.every((word) => row.dataset.search.includes(word)); });
        const found = rows.filter((row) => !row.hidden).length;
        list.querySelector('[data-link-none]').hidden = found > 0;
        list.querySelector('[data-link-count]').textContent = words.length ? `${found} of ${rows.length} projects` : '';
    });
}

function initForm(form) {
    const show = (element, visible) => { if (element) element.hidden = !visible; };
    const labels = (text) => text.split(',').map((label) => label.trim()).filter(Boolean);
    const chipClass = 'rounded-control border border-line bg-subtle px-1.5 py-0.5 font-mono text-xs text-fg [overflow-wrap:anywhere]';

    // --- Repository rules ------------------------------------------------------------------------------------------

    const panel = form.querySelector('[data-new-rule]');
    const openRule = form.querySelector('[data-rule-open]');
    const field = (name) => panel.querySelector(`#new-rule-${name}`);

    const drawChips = (row) => {
        const shown = row.querySelector('[data-rule-shown]');
        shown.replaceChildren(...labels(row.querySelector('input').value).map((label) => {
            const chip = document.createElement('span');
            chip.className = chipClass;
            chip.textContent = label;

            return chip;
        }));
    };

    const showPanel = (visible) => {
        show(panel, visible);
        openRule.setAttribute('aria-expanded', String(visible));
        if (!visible) field('label').value = '';
        (visible ? field('label') : openRule).focus();
    };

    /** Puts the rule being written into its own row. False when there is nothing to add yet. */
    const addRule = () => {
        const repository = field('repository').value;

        const typed = labels(field('label').value);
        if (typed.length === 0) return false;

        const row = form.querySelector(`[data-label-rule="${repository}"]`);
        const input = row.querySelector('input');
        const all = labels(input.value);
        typed.forEach((label) => {
            if (!all.some((other) => other.toLowerCase() === label.toLowerCase())) all.push(label);
        });
        input.value = all.join(', ');
        drawChips(row);
        show(row, true);

        return true;
    };

    const finishRule = () => (addRule() ? showPanel(false) : field('label').focus());

    // --- Events ----------------------------------------------------------------------------------------------------

    form.addEventListener('click', (event) => {
        const on = (selector) => event.target.closest(selector);
        const rule = on('[data-label-rule]');

        if (on('[data-rule-open]')) showPanel(panel.hidden);
        else if (on('[data-rule-cancel]')) showPanel(false);
        else if (on('[data-rule-add]')) finishRule();
        else if (on('[data-rule-change]')) {
            show(rule.querySelector('[data-rule-shown]'), false);
            show(rule.querySelector('[data-rule-edit]'), true);
            rule.querySelector('input').focus();
        } else if (on('[data-rule-remove]')) {
            rule.querySelector('input').value = '';
            show(rule, false);
            openRule.focus();
        }
    });

    form.addEventListener('change', (event) => {
        if (event.target.matches('[data-link-repository]')) {
            const now = JSON.parse(form.querySelector('[data-followed]').textContent)[event.target.value];
            const link = form.querySelector('[data-workflow-name]');
            link.textContent = now.workflow;
            link.href = now.url;
            form.querySelector('[data-workflow-why]').textContent = now.own ? 'chosen for that repository' : 'the team default';
        }

        const row = event.target.closest('[data-summary-row]');
        if (row) {
            row.querySelector('[data-row-changed]').classList.remove('hidden');
            row.querySelector('[data-row-badge]')?.classList.add('hidden');
        }
    });

    form.addEventListener('keydown', (event) => {
        // Enter in the rule being written adds it, rather than saving the whole form without it.
        if (event.key === 'Enter' && event.target.id === 'new-rule-label') {
            event.preventDefault();
            finishRule();
        }
    });

    // A rule written but not added is still meant, so saving takes it along.
    form.addEventListener('submit', () => {
        if (panel && !panel.hidden) addRule();
    });

    // A browser can't point at a refused field inside a folded row, and would then refuse to save without saying why.
    form.addEventListener('invalid', (event) => {
        for (let fold = event.target.closest('details'); fold; fold = fold.parentElement.closest('details')) fold.open = true;
    }, true);
}
