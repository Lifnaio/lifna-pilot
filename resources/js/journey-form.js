// Steps and checks of a browser journey: add and remove rows. Without this script the page offers spare empty rows,
// which the server ignores, so the buttons stay hidden and nothing here is needed to save.
export function initJourneyForm(root = document) {
    root.querySelectorAll('[data-journey-form] [data-rows]').forEach((group) => {
        const list = group.querySelector('[data-row-list]');
        const add = group.querySelector('[data-add-row]');
        const status = group.querySelector('[data-row-status]');
        const noun = group.dataset.rows === 'steps' ? 'step' : 'check';
        const rows = () => [...list.querySelectorAll('[data-row]')];
        const filled = (row) => [...row.querySelectorAll('input')].some((input) => input.value.trim() !== '');
        const template = rows().at(-1).cloneNode(true);

        const number = () => rows().forEach((row, i) => {
            row.querySelectorAll('[name]').forEach((field) => { field.name = field.name.replace(/\[\d+\]/, `[${i}]`); });
            row.querySelectorAll('[aria-label]').forEach((field) => { field.setAttribute('aria-label', field.getAttribute('aria-label').replace(/\d+$/, i + 1)); });
            row.querySelector('[data-remove-row]').hidden = rows().length === 1;
        });

        // The spare rows are for people without scripts; one is enough when there is an Add button.
        rows().slice(1).reverse().forEach((row) => { if (!filled(row)) row.remove(); });
        number();
        add.hidden = false;

        add.addEventListener('click', () => {
            const row = template.cloneNode(true);
            list.append(row);
            number();
            row.querySelector('select, input').focus();
            status.textContent = `Added ${noun} ${rows().length}.`;
        });
        list.addEventListener('click', (event) => {
            const button = event.target.closest('[data-remove-row]');
            if (!button) return;
            const row = button.closest('[data-row]');
            const at = rows().indexOf(row);
            row.remove();
            number();
            // Focus would fall back to the top of the page with the removed button.
            (rows()[at] ?? rows().at(-1)).querySelector('select, input').focus();
            status.textContent = `Removed ${noun} ${at + 1}.`;
        });
    });
}
