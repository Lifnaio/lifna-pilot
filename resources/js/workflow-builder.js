// The workflow builder: choosing a step on the left shows its settings on the right. Without this
// script every step's settings are on the page in order, so nothing here is needed to edit a workflow.
export function initWorkflowBuilder() {
    const form = document.querySelector('[data-workflow-builder]');
    if (!form) return;

    const steps = [...form.querySelectorAll('[data-step]')];
    const panels = [...form.querySelectorAll('[data-step-panel]')];
    // On narrow screens the settings sit below the steps, so all of them stay open and a step only scrolls to its own.
    const wide = window.matchMedia('(min-width: 80em)');

    const show = (key, focus) => {
        steps.forEach((step) => step.setAttribute('aria-current', String(step.dataset.step === key)));
        panels.forEach((panel) => { panel.hidden = wide.matches && panel.dataset.stepPanel !== key; });
        const panel = panels.find((item) => item.dataset.stepPanel === key);
        if (focus && panel) {
            panel.setAttribute('tabindex', '-1');
            panel.focus({ preventScroll: wide.matches });
            if (!wide.matches) panel.scrollIntoView({ block: 'start', behavior: 'auto' });
        }
    };

    steps.forEach((step) => step.addEventListener('click', (event) => {
        event.preventDefault();
        show(step.dataset.step, true);
    }));

    const fromHash = () => (location.hash.startsWith('#step-') ? location.hash.slice(6) : null);
    const first = () => fromHash() || steps.find((step) => step.dataset.stepState !== 'off')?.dataset.step || 'plan';
    let current = first();
    show(current, false);
    steps.forEach((step) => step.addEventListener('click', () => { current = step.dataset.step; }));
    wide.addEventListener('change', () => show(current, false));
}
