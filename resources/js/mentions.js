// "@" in the chat box suggests teammates. Picking one writes "@Full Name", which the server reads
// as a mention: the message becomes a note to them and anyone new is added to the task.
export function initMentions() {
    document.querySelectorAll('[data-mention-people]').forEach((holder) => {
        // The list sits on the composer's form; the field is its text box.
        const field = holder.matches('textarea') ? holder : holder.querySelector('textarea[name="body"]');
        if (!field) return;
        const people = JSON.parse(holder.dataset.mentionPeople || '[]');
        if (!people.length) return;

        const list = document.createElement('ul');
        list.setAttribute('role', 'listbox');
        list.dataset.mentionList = '';
        list.className = 'absolute bottom-full left-2 z-20 mb-2 hidden max-h-64 w-72 overflow-y-auto rounded-card bg-surface p-1 shadow-overlay ring-1 ring-line';
        field.parentElement.classList.add('relative');
        field.parentElement.appendChild(list);

        let matches = [];
        let active = 0;
        let start = -1;

        const close = () => {
            list.classList.add('hidden');
            matches = [];
            start = -1;
        };

        const render = () => {
            list.replaceChildren(...matches.map((person, index) => {
                const item = document.createElement('li');
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', index === active ? 'true' : 'false');
                item.className = `flex cursor-pointer items-center gap-2 rounded-control px-2 py-1.5 text-sm ${index === active ? 'bg-accent-soft' : ''}`;
                const initial = document.createElement('span');
                initial.className = 'flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-subtle text-xs font-semibold text-fg-muted';
                initial.textContent = person.name.charAt(0).toUpperCase();
                const text = document.createElement('span');
                text.className = 'min-w-0 flex-1';
                const name = document.createElement('span');
                name.className = 'block truncate text-fg';
                name.textContent = person.name;
                const hint = document.createElement('span');
                hint.className = 'block text-xs text-fg-muted';
                hint.textContent = person.hint;
                text.append(name, hint);
                item.append(initial, text);
                item.addEventListener('mousedown', (event) => {
                    event.preventDefault();
                    pick(person);
                });
                return item;
            }));
            list.classList.toggle('hidden', matches.length === 0);
        };

        const pick = (person) => {
            const before = field.value.slice(0, start);
            const after = field.value.slice(field.selectionStart);
            const inserted = `@${person.name} `;
            field.value = before + inserted + after;
            const caret = before.length + inserted.length;
            field.setSelectionRange(caret, caret);
            close();
            field.focus();
        };

        field.addEventListener('input', () => {
            const upToCaret = field.value.slice(0, field.selectionStart);
            const found = upToCaret.match(/(?:^|[\s(])@([^\s@]{0,30}(?: [^\s@]{0,30})?)$/u);
            if (!found) return close();

            const term = found[1].toLowerCase();
            start = upToCaret.length - found[1].length - 1;
            matches = people.filter((person) => person.name.toLowerCase().startsWith(term) || person.name.toLowerCase().includes(` ${term}`)).slice(0, 8);
            active = 0;
            render();
        });

        // Capture phase, so picking with Enter wins over Enter-to-send.
        field.addEventListener('keydown', (event) => {
            if (!matches.length) return;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                active = (active + (event.key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length;
                render();
            } else if (event.key === 'Enter' || event.key === 'Tab') {
                event.preventDefault();
                event.stopImmediatePropagation();
                pick(matches[active]);
            } else if (event.key === 'Escape') {
                event.preventDefault();
                close();
            }
        }, true);

        field.addEventListener('blur', () => setTimeout(close, 100));
    });
}
