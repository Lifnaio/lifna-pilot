// The workflow builder: choosing a step shows its settings. On wide screens they sit in the column on the right;
// on narrower ones they open directly under the chosen step, so nobody scrolls past the whole workflow to reach
// them. Without this script every step's settings are on the page in order, so nothing here is needed to edit.
export function initWorkflowBuilder() {
    const form = document.querySelector('[data-workflow-builder]');
    if (!form) return;

    const steps = [...form.querySelectorAll('[data-step]')];
    const panels = [...form.querySelectorAll('[data-step-panel]')];
    const aside = form.querySelector('[data-step-panels]');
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
}
