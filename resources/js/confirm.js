// Replaces inline onsubmit/onchange handlers, which the Content-Security-Policy blocks. Listeners sit on the
// document so fragments loaded later (lazy panels, ticket previews) work too.
export function initConfirm() {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-confirm], input[type=submit][data-confirm]');

        if (button && !window.confirm(button.dataset.confirm)) {
            event.preventDefault();
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;

        if (form.matches('form[data-confirm]') && !window.confirm(form.dataset.confirm)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    document.addEventListener('change', (event) => {
        const field = event.target.closest('[data-auto-submit]');

        if (!field || !field.form) {
            return;
        }

        if (field.dataset.confirm && !window.confirm(field.dataset.confirm)) {
            field.form.reset();

            return;
        }

        field.form.requestSubmit();
    });
}
