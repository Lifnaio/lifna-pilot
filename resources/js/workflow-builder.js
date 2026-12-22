// The workflow builder: choosing a step shows its settings. On wide screens they sit in the column on the right;
// on narrower ones they open directly under the chosen step, so nobody scrolls past the whole workflow to reach
// them. Without this script every step's settings are on the page in order, so nothing here is needed to edit.
export function initWorkflowBuilder() {
    const form = document.querySelector('[data-workflow-builder]');
    if (!form) return;

    const steps = [...form.querySelectorAll('[data-step]')];
    const panels = [...form.querySelectorAll('[data-step-panel]')];
    const aside = form.querySelector('[data-step-panels]');
    const context = form.querySelector('[data-step-context]');
    const wide = window.matchMedia('(min-width: 80em)');

    // Where the settings live on wide screens, so they can go back when the window widens.
    const home = document.createComment('step settings');
    aside.before(home);

    const place = (key) => {
        if (wide.matches) {
            if (home.nextSibling !== aside) home.after(aside);
            aside.removeAttribute('data-inline');
            return;
        }
        const step = steps.find((item) => item.dataset.step === key);
        step?.after(aside);
        aside.setAttribute('data-inline', '');
    };

    const show = (key, focus) => {
        steps.forEach((step) => {
            step.setAttribute('aria-current', String(step.dataset.step === key));
            step.setAttribute('aria-expanded', String(!wide.matches && step.dataset.step === key));
        });
        panels.forEach((panel) => { panel.hidden = panel.dataset.stepPanel !== key; });
        place(key);
        if (context) {
            const lane = steps.find((step) => step.dataset.step === key)?.closest('[data-lane]');
            const inLane = [...(lane?.querySelectorAll('[data-step]') ?? [])];
            context.hidden = !lane || !wide.matches;
            context.querySelector('span').textContent = lane
                ? `${lane.querySelector('h2').textContent.trim().replace(/^\d+\s*/, '')}, step ${inLane.findIndex((step) => step.dataset.step === key) + 1} of ${inLane.length}` : '';
        }
        const panel = panels.find((item) => item.dataset.stepPanel === key);
        if (focus && panel) {
            panel.setAttribute('tabindex', '-1');
            panel.focus({ preventScroll: true });
            if (!wide.matches) form.querySelector(`[data-step="${key}"]`)?.scrollIntoView({ block: 'nearest', behavior: 'auto' });
        }
    };

    let current = null;
    steps.forEach((step) => {
        step.setAttribute('aria-controls', 'step-' + step.dataset.step);
        step.addEventListener('click', (event) => {
            event.preventDefault();
            current = step.dataset.step;
            show(current, true);
        });
    });

    const fromHash = () => (location.hash.startsWith('#step-') ? location.hash.slice(6) : null);
    current = fromHash() || steps.find((step) => step.dataset.stepState !== 'off')?.dataset.step || 'plan';
    show(current, false);
    wide.addEventListener('change', () => show(current, false));

    trackChanges(form, steps, panels);
}

// Says which steps have changes that aren't saved, and leaves Save and Publish off while there is nothing to save or
// publish, so nobody makes a version by accident. The server applies the same rule: it never adds an identical version.
function trackChanges(form, steps, panels) {
    const publish = form.querySelector('[data-workflow-publish]');
    const save = form.querySelector('[data-workflow-save]');
    const note = form.querySelector('[data-workflow-changes]');
    if (!publish || !save || !note) return;

    const read = (inputs) => JSON.stringify(inputs.map((input) => (['checkbox', 'radio'].includes(input.type) ? input.checked : input.value)));
    const areas = [
        { label: 'name', inputs: [...form.querySelectorAll('#workflow-name')] },
        ...panels.map((panel) => ({
            step: steps.find((step) => step.dataset.step === panel.dataset.stepPanel),
            label: panel.querySelector('h2')?.textContent.trim() ?? panel.dataset.stepPanel,
            inputs: [...panel.querySelectorAll('input:not([type="hidden"]), select, textarea')],
        })),
    ].map((area) => ({ ...area, saved: read(area.inputs) }));
    let leaving = false;
    let dirty = false;

    const update = () => {
        const changed = areas.filter((area) => read(area.inputs) !== area.saved);
        dirty = changed.length > 0;
        areas.forEach((area) => {
            const mark = area.step?.querySelector('[data-step-changed]');
            if (mark) mark.hidden = !changed.includes(area);
        });
        save.disabled = !dirty;
        publish.disabled = !dirty && form.dataset.draft !== 'true';
        note.textContent = dirty ? note.dataset.dirty.replace(':steps', changed.map((area) => area.label).join(', ')) : note.dataset.clean;
    };

    form.addEventListener('input', update);
    form.addEventListener('change', update);
    form.addEventListener('submit', () => { leaving = true; });
    window.addEventListener('pageshow', () => { leaving = false; update(); });
    window.addEventListener('beforeunload', (event) => { if (dirty && !leaving) event.preventDefault(); });
    update();
}
