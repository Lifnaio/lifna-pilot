// Turns the agent's answer card into one question at a time, like a short wizard. Without
// JavaScript every question shows at once and the form still works.
export function initQuestionCards(root = document) {
    root.querySelectorAll('[data-question-card]:not([data-ready])').forEach((card) => {
        card.dataset.ready = '';
        const steps = [...card.querySelectorAll('[data-question-step]')];
        const finish = card.querySelector('[data-question-finish]');
        const back = card.querySelector('[data-question-back]');
        const skip = card.querySelector('[data-question-skip]');
        const next = card.querySelector('[data-question-next]');
        const submit = card.querySelector('[data-question-submit]');
        const counter = card.querySelector('[data-question-counter]');
        const number = card.querySelector('[data-question-number]');
        let current = 0;

        const chosen = (step) => step.querySelector('input[type=radio]:checked');

        const show = (index) => {
            current = Math.max(0, Math.min(index, steps.length - 1));
            const last = current === steps.length - 1;
            steps.forEach((step, i) => step.classList.toggle('hidden', i !== current));
            finish.classList.toggle('hidden', !last);
            back.classList.toggle('hidden', current === 0);
            skip.classList.toggle('hidden', last || !!chosen(steps[current]));
            next.classList.toggle('hidden', last || !chosen(steps[current]));
            submit.classList.toggle('hidden', !last);
            if (number) number.textContent = current + 1;
        };

        steps.forEach((step) => {
            step.querySelectorAll('input[type=radio]').forEach((radio) => {
                radio.addEventListener('change', () => {
                    if (radio.matches('[data-other-choice]')) {
                        step.querySelector('[data-other-text]')?.focus();
                    }
                    if (steps.length > 1) show(current);
                });
                // Picking one of the agent's options moves straight on; a written answer waits for Next.
                radio.addEventListener('click', () => {
                    if (steps.length > 1 && !radio.matches('[data-other-choice]') && current < steps.length - 1) {
                        setTimeout(() => show(current + 1), 200);
                    }
                });
            });

            const other = step.querySelector('[data-other-text]');
            other?.addEventListener('input', () => {
                const radio = step.querySelector('[data-other-choice]');
                if (other.value.trim() !== '' && !radio.checked) {
                    radio.checked = true;
                    if (steps.length > 1) show(current);
                }
            });
            other?.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' && steps.length > 1 && current < steps.length - 1) {
                    event.preventDefault();
                    show(current + 1);
                }
            });
        });

        // Number keys pick an option, as in the desktop app.
        card.addEventListener('keydown', (event) => {
            if (event.target.matches('input[type=text], textarea') || event.metaKey || event.ctrlKey || event.altKey) return;
            const radios = [...steps[current].querySelectorAll('input[type=radio]')];
            const radio = radios[Number(event.key) - 1];
            if (radio) {
                event.preventDefault();
                radio.click();
            }
        });

        back.addEventListener('click', () => show(current - 1));
        skip.addEventListener('click', () => show(current + 1));
        next.addEventListener('click', () => show(current + 1));

        if (steps.length > 1) {
            counter?.classList.remove('hidden');
            show(0);
        }
    });
}
