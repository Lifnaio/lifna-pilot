// New task, described or picked up from a ticket: keeps the chosen repositories in the order people picked them (the first is the main one), and shows which
// workflow the task will follow and whether every repository's plan-approval rule is met. The server checks both again
// when the task starts (WorkflowService::versionForTask); this only says so before anyone presses Start planning.
export function initStartTask() {
    const form = document.querySelector('[data-start-task]');
    const root = form?.querySelector('[data-start-repositories]');
    if (!root) return;

    const policies = JSON.parse(form.querySelector('[data-workflow-policies]')?.textContent || '{}');
    const chips = root.querySelector('[data-repository-chips]');
    const fields = root.querySelector('[data-repository-fields]');
    const summary = form.querySelector('[data-workflow-summary]');
    const checks = form.querySelector('[data-workflow-checks]');
    const effect = form.querySelector('[data-pickup-effect]');
    const workflowSelect = form.querySelector('#workflow_id');
    const submit = form.querySelector('[data-start-submit]');
    const limit = Number(root.dataset.limit || 5);
    // An issue belongs to its repository, so that one stays first and can't be taken off.
    const main = root.dataset.main || null;
    let order = [...fields.querySelectorAll('input')].map((input) => input.value);

    const option = (id) => root.querySelector(`[role="option"][data-value="${CSS.escape(id)}"]`);
    const name = (id) => policies.repositories?.[id]?.name ?? option(id)?.dataset.label ?? id;
    const plural = (n) => (n === 1 ? '1 plan approval' : `${n} plan approvals`);

    const render = () => {
        chips.replaceChildren(...order.map((id, i) => {
            const li = document.createElement('li');
            li.className = 'inline-flex h-7 items-center gap-1.5 rounded-control border border-line bg-subtle pl-2 pr-1 font-mono text-xs text-fg';
            li.dataset.repositoryChip = id;
            li.append(name(id));
            if (i === 0) {
                const main = document.createElement('span');
                main.className = 'font-sans text-fg-muted';
                main.textContent = 'main';
                li.append(main);
            }
            if (id === main) {
                li.classList.replace('pr-1', 'pr-2');
                return li;
            }
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'inline-flex h-5 w-5 items-center justify-center rounded-control text-fg-muted hover:bg-surface hover:text-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent';
            remove.setAttribute('aria-label', `Remove ${name(id)}`);
            remove.innerHTML = '<iconify-icon icon="lucide:x" aria-hidden="true"></iconify-icon>';
            remove.addEventListener('click', () => {
                // Clicking the option keeps the shared combobox's own state (ticks, summary) in step.
                option(id)?.click();
                root.querySelector('[role="combobox"]')?.focus();
            });
            li.append(remove);
            return li;
        }));

        fields.replaceChildren(...order.map((id, i) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = i === 0 ? 'repository_id' : 'also[]';
            input.value = id;
            return input;
        }));

        updateChecks();
    };

    const updateChecks = () => {
        checks.replaceChildren();
        if (order.length === 0) {
            summary.textContent = 'Choose a repository to see which workflow the task follows.';
            if (effect) effect.textContent = 'Choose a repository to see what happens to the ticket in Jira.';
            if (submit) submit.disabled = false;
            return;
        }

        const repos = order.map((id) => policies.repositories?.[id]).filter(Boolean);
        if (repos.length === 0) return;
        const required = Math.max(1, ...repos.map((r) => r.approvals));
        const chosen = workflowSelect?.value ? { id: workflowSelect.value, ...policies.workflows?.[workflowSelect.value] } : null;
        let follows;
        if (chosen) {
            follows = chosen;
            summary.textContent = `${chosen.name}, version ${chosen.version}. You chose it for this task.`;
        } else {
            // The main repository's workflow, unless another repository asks for more approvals.
            const fromMain = repos[0].approvals >= required;
            const source = fromMain ? repos[0] : repos.find((r) => r.approvals === required);
            follows = { id: source.workflow_id, name: source.workflow, version: source.version, approvals: source.approvals };
            summary.textContent = `${follows.name}, version ${follows.version}. ${fromMain ? 'Suggested from the main repository.' : `Suggested because ${source.name} asks for more plan approvals.`}`;
        }

        if (effect) effect.textContent = policies.pickup?.[follows.id] ?? '';

        let blocked = false;
        repos.forEach((repo) => {
            const met = follows.approvals >= repo.approvals;
            blocked ||= !met;
            const li = document.createElement('li');
            li.className = 'flex items-start gap-2';
            li.dataset.workflowCheck = met ? 'met' : 'unmet';
            li.innerHTML = `<iconify-icon icon="${met ? 'lucide:circle-check' : 'lucide:circle-x'}" class="mt-0.5 shrink-0 ${met ? 'text-success-fg' : 'text-danger-fg'}" aria-hidden="true"></iconify-icon><span></span>`;
            const text = li.querySelector('span');
            const repoName = document.createElement('span');
            repoName.className = 'font-mono text-xs';
            repoName.textContent = repo.name;
            text.append(repoName, ` asks for ${plural(repo.approvals)}${met ? '.' : `. ${follows.name} has ${follows.approvals}: choose another workflow.`}`);
            const sr = document.createElement('span');
            sr.className = 'sr-only';
            sr.textContent = met ? 'Met: ' : 'Not met: ';
            text.prepend(sr);
            checks.append(li);
        });
        if (submit) submit.disabled = blocked;
    };

    // An empty field is explained beside it, where the server would put its own message, and the first one gets the focus.
    const description = form.querySelector('#description');
    const required = {
        ...(description && { description: { input: description, missing: (input) => input.value.trim() === '', after: (input) => input } }),
        repositories: { input: root.querySelector('[role="combobox"]'), missing: () => order.length === 0, after: () => root.querySelector('[data-lifna-combobox]') },
    };
    const mark = (key, invalid) => {
        const { input, after } = required[key];
        const id = `${key}-error`;
        form.querySelectorAll(`[id="${id}"]`).forEach((message) => message.remove());
        const described = (input.getAttribute('aria-describedby') || '').split(' ').filter((part) => part && part !== id);
        if (invalid) {
            const template = form.querySelector(`template[data-missing="${key}"]`);
            after(input).after(template.content.cloneNode(true));
            input.setAttribute('aria-invalid', 'true');
            described.push(id);
        } else {
            input.removeAttribute('aria-invalid');
        }
        ['border-line-control', 'hover:border-fg-subtle', 'focus:border-accent', 'focus:ring-accent/25'].forEach((name) => input.classList.toggle(name, !invalid));
        ['border-danger', 'focus:border-danger', 'focus:ring-danger/25'].forEach((name) => input.classList.toggle(name, invalid));
        described.length ? input.setAttribute('aria-describedby', described.join(' ')) : input.removeAttribute('aria-describedby');
    };

    form.noValidate = true;
    form.addEventListener('submit', (event) => {
        const missing = Object.keys(required).filter((key) => required[key].missing(required[key].input));
        Object.keys(required).forEach((key) => mark(key, missing.includes(key)));
        if (missing.length === 0) return;
        event.preventDefault();
        required[missing[0]].input.focus();
    });
    description?.addEventListener('input', () => {
        if (description.hasAttribute('aria-invalid') && !required.description.missing(description)) mark('description', false);
    });

    root.addEventListener('lifna:change', (event) => {
        const values = [...(main ? [main] : []), ...(event.detail?.values ?? []).map(String)];
        order = [...order.filter((id) => values.includes(id)), ...values.filter((id) => !order.includes(id))];
        if (order.length > limit) {
            // Over the cap: undo the last pick rather than silently dropping one.
            const extra = order.pop();
            option(extra)?.click();
            return;
        }
        render();
        if (order.length) mark('repositories', false);
    });
    workflowSelect?.addEventListener('change', updateChecks);

    render();
}
