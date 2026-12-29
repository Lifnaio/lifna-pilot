// The sidebar's search narrows the task list under it as you type. It only sees the tasks in that list, so while it is in
// use a link under the matches (and Enter) searches every task, finished ones included, on the All tasks page.

// Accents and case don't count, so "cafe" finds "Café".
const plain = (text) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

// Every word has to appear, in any order: "basket robin" finds the basket task that is with Stephen.
export function matcher(query) {
    const words = plain(query).split(/\s+/).filter(Boolean);
    return (text) => {
        const plainText = plain(text);
        return words.every((word) => plainText.includes(word));
    };
}

// A group someone folds stays folded on the next page, in this browser. A search opens every group, which isn't remembered.
export function initSidebarGroups(storage = window.localStorage) {
    const KEY = 'pilot-task-groups';
    const read = () => {
        try {
            return JSON.parse(storage.getItem(KEY)) ?? {};
        } catch {
            return {};
        }
    };
    const folded = read();

    document.querySelectorAll('[data-sidebar-tasks] [data-task-group]').forEach((group) => {
        const key = group.dataset.taskGroup;
        if (folded[key]) group.open = false;
        group.querySelector('summary')?.addEventListener('click', () => {
            // The click hasn't opened or closed it yet.
            if (document.querySelector('[data-sidebar-search] input[type="search"]')?.value.trim()) return;
            try {
                storage.setItem(KEY, JSON.stringify({ ...read(), [key]: group.open }));
            } catch {
                // Storage can be full or refused; the group still folds on this page.
            }
        });
    });
}

export function initSidebarSearch() {
    const form = document.querySelector('[data-sidebar-search]');
    const list = document.querySelector('[data-sidebar-tasks]');
    if (!form || !list) return;

    const input = form.querySelector('input[type="search"]');
    const clear = form.querySelector('[data-sidebar-search-clear]');
    const status = list.querySelector('[data-sidebar-search-status]');
    const everywhere = list.querySelector('[data-sidebar-search-all]');
    const whole = list.querySelectorAll('[data-sidebar-empty], [data-sidebar-more]');
    const groups = [...list.querySelectorAll('[data-task-group]')].map((element) => {
        const count = element.querySelector('[data-task-group-summary] [data-sidebar-hide]');
        return { element, count, total: count?.textContent, open: element.open, items: [...element.querySelectorAll('[data-task-item]')] };
    });
    let last = '';

    const apply = () => {
        const query = input.value.trim();
        if (query === last) return;
        // Which groups the person had folded away, to put back once the search is cleared.
        if (!last) groups.forEach((group) => { group.open = group.element.open; });
        last = query;

        const matches = matcher(query);
        let found = 0;
        groups.forEach((group) => {
            const shown = group.items.filter((item) => {
                item.hidden = !matches(item.dataset.search ?? '');
                return !item.hidden;
            }).length;
            found += shown;
            group.element.hidden = shown === 0;
            group.element.open = query ? true : group.open;
            if (group.count) group.count.textContent = query ? shown : group.total;
        });

        whole.forEach((element) => { element.hidden = query !== ''; });
        clear.hidden = !query;
        everywhere.hidden = !query;
        if (query) {
            everywhere.href = `${form.action}?${new URLSearchParams(new FormData(form))}`;
            everywhere.querySelector('[data-query]').textContent = query;
        }
        // Read out as it changes; seen only when there is nothing else to see.
        status.textContent = !query ? '' : found === 0 ? 'Nothing in this list matches.' : `${found} ${found === 1 ? 'task matches' : 'tasks match'}`;
        status.classList.toggle('sr-only', !query || found > 0);
    };

    const reset = () => {
        input.value = '';
        apply();
        input.focus();
    };

    input.addEventListener('input', apply);
    clear.addEventListener('click', reset);
    input.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !input.value) return;
        // The first Escape clears the search; the next one closes the menu on a phone.
        event.preventDefault();
        event.stopPropagation();
        reset();
    });
    // Someone may have typed before the scripts loaded.
    apply();
}
