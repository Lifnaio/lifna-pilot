// The "Add person" menu by Send: filter by name, and close on Escape or a click elsewhere.
export function initAddPerson() {
    document.querySelectorAll('[data-add-person]').forEach((menu) => {
        const search = menu.querySelector('[data-add-person-search]');
        const options = [...menu.querySelectorAll('[data-add-person-option]')];
        const none = menu.querySelector('[data-add-person-none]');

        menu.addEventListener('toggle', () => {
            if (menu.open) (search ?? options[0]?.querySelector('button'))?.focus();
        });

        search?.addEventListener('input', () => {
            const term = search.value.trim().toLowerCase();
            let shown = 0;
            options.forEach((option) => {
                const match = option.dataset.addPersonOption.includes(term);
                option.hidden = !match;
                shown += match ? 1 : 0;
            });
            none?.classList.toggle('hidden', shown > 0);
        });

        // Enter in the search box adds the only match instead of submitting the chat message.
        search?.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            const visible = options.filter((option) => !option.hidden);
            if (visible.length === 1) visible[0].querySelector('button').click();
        });

        menu.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                menu.open = false;
                menu.querySelector('summary').focus();
            }
        });

        document.addEventListener('click', (event) => {
            if (menu.open && !menu.contains(event.target)) menu.open = false;
        });
    });
}
