// The Jira projects form in Repository defaults. Every value lives in a named field that is always in the form; this only
// shows, hides and fills those fields, so what is saved never depends on what happens to be open.
export function initJiraSettings(root = document) {
    const form = root.querySelector('form[data-project-jira]');
    if (!form) return;

    const show = (element, visible) => { if (element) element.hidden = !visible; };
    const labels = (text) => text.split(',').map((label) => label.trim()).filter(Boolean);
    const chipClass = 'rounded-control border border-line bg-subtle px-1.5 py-0.5 font-mono text-xs text-fg [overflow-wrap:anywhere]';

    // --- Jira projects ---------------------------------------------------------------------------------------------

    const setRemoved = (card, removed) => {
        card.querySelector('[data-remove]').checked = removed;
        show(card.querySelector('[data-link-removed]'), removed);
        show(card.querySelector('[data-link-body]'), !removed);
        show(card.querySelector('[data-link-menu]'), !removed);
        // Its own repository goes with it, so its rule does too.
        const rule = form.querySelector(`[data-project-rule="${card.dataset.jiraLink}"]`);
        show(rule, !removed && !!rule?.querySelector('select').value);
        (removed ? card.querySelector('[data-link-removed]') : card.querySelector('[data-lifna-menu-button]'))?.focus();
    };

    const newLink = form.querySelector('#jira-new-link');
    const addLink = form.querySelector('[data-link-add]');
    const showNewLink = (visible) => {
        show(newLink, visible);
        show(addLink, !visible);
        addLink.setAttribute('aria-expanded', String(visible));
        const key = newLink.querySelector('[data-link-key] select, [data-link-key] input');
        if (!visible) key.value = ''; // A project without a key is not saved.
        (visible ? key : addLink).focus();
    };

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
        (visible ? field('kind') : openRule).focus();
    };

    /** Puts the rule being written into its own row. False when there is nothing to add yet. */
    const addRule = () => {
        const repository = field('repository').value;

        if (field('kind').value === 'project') {
            const row = form.querySelector(`[data-project-rule="${field('project').value}"]`);
            row.querySelector('select').value = repository;
            show(row, true);

            return true;
        }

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
        const card = on('[data-jira-link]');
        const rule = on('[data-label-rule], [data-project-rule]');

        if (on('[data-link-remove]')) setRemoved(card, true);
        else if (on('[data-link-undo]')) setRemoved(card, false);
        else if (on('[data-link-change]')) {
            const body = card.querySelector('[data-link-body]');
            if (body.tagName === 'DETAILS') body.open = true;
            show(card.querySelector('[data-link-key]'), true);
            card.querySelector('[data-link-key] select, [data-link-key] input').focus();
        } else if (on('[data-link-add]')) showNewLink(true);
        else if (on('[data-link-cancel]')) showNewLink(false);
        else if (on('[data-rule-open]')) showPanel(panel.hidden);
        else if (on('[data-rule-cancel]')) showPanel(false);
        else if (on('[data-rule-add]')) finishRule();
        else if (on('[data-rule-change]')) {
            show(rule.querySelector('[data-rule-shown]'), false);
            show(rule.querySelector('[data-rule-edit]'), true);
            rule.querySelector('input').focus();
        } else if (on('[data-rule-remove]')) {
            rule.querySelector('input, select').value = '';
            show(rule, false);
            openRule.focus();
        }
    });

    form.addEventListener('change', (event) => {
        if (event.target.id === 'new-rule-kind') {
            const byProject = event.target.value === 'project';
            show(panel.querySelector('[data-new-rule-project]'), byProject);
            show(panel.querySelector('[data-new-rule-label]'), !byProject);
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
        if (panel && !panel.hidden && field('kind').value === 'label') addRule();
    });

    // A browser can't point at a refused field inside a folded row, and would then refuse to save without saying why.
    form.addEventListener('invalid', (event) => {
        for (let fold = event.target.closest('details'); fold; fold = fold.parentElement.closest('details')) fold.open = true;
    }, true);
}
