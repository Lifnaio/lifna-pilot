// The search at the top of every page. lifna-ui's palette opens it, moves through it and filters the places in the page;
// this adds what the server finds, tasks first. Tickets arrive after, because Jira, GitHub and GitLab take longer.
const TASK_LINK = /\/tasks\/\d+(?:$|[?#])/;

export function initGlobalSearch({ wait = 150, ticketWait = 500 } = {}) {
    const root = document.querySelector('[data-global-search]');
    const dialog = root?.querySelector('dialog');
    const input = dialog?.querySelector('[role="combobox"]');
    const list = dialog?.querySelector('[role="listbox"]');
    if (!input || !list) return;

    const empty = dialog.querySelector('[data-command-empty]');
    const count = dialog.querySelector('[data-command-count]');
    const found = document.createElement('div');
    found.dataset.searchResults = '';
    list.prepend(found);

    let timers = [];
    let request = null;
    let ticketsDue = false;

    const options = () => [...list.querySelectorAll('[role="option"]')].filter((option) => !option.hidden);

    const get = async (url, query, signal) => {
        const response = await fetch(`${url}?${new URLSearchParams({ q: query })}`, { signal, headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
        // A signed-out session answers with the login page, which must not land in the list.
        if (!response.ok || response.redirected) throw new Error(String(response.status));
        return response.text();
    };

    // The page's own copy of anything the server found, and its opening list of tasks, would only repeat the results.
    const hideRepeats = () => {
        const links = new Set([...found.querySelectorAll('a')].map((link) => link.href));
        list.querySelectorAll('[data-command-group]').forEach((group) => {
            if (found.contains(group)) return;
            group.querySelectorAll('a[role="option"]').forEach((option) => {
                if (links.has(option.href) || TASK_LINK.test(option.href)) option.hidden = true;
            });
            group.hidden = !group.querySelector('[role="option"]:not([hidden])');
        });
    };

    const settle = (message) => {
        const shown = options();
        // Someone already moving through the list keeps their place; otherwise the best match is ready for Enter.
        const active = shown.find((option) => option.dataset.moved !== undefined) ?? shown[0];
        list.querySelectorAll('[role="option"]').forEach((option) => option.setAttribute('aria-selected', String(option === active)));
        if (active) input.setAttribute('aria-activedescendant', active.id);
        else input.removeAttribute('aria-activedescendant');
        empty.hidden = shown.length > 0 || message !== undefined;
        count.textContent = message ?? (shown.length === 1 ? count.dataset.one : count.dataset.many).replace(':count', shown.length);
    };

    // Nothing found yet isn't nothing found while the tickets are still to come.
    const settled = () => settle(ticketsDue && options().length === 0 ? 'Searching tickets…' : undefined);

    const search = async (query, signal) => {
        try {
            const html = await get(root.dataset.globalSearch, query, signal);
            const tickets = found.querySelector('[data-search-tickets-slot]')?.innerHTML ?? '';
            found.innerHTML = html;
            // Tickets can answer first.
            if (found.dataset.ticketsFor === query) found.querySelector('[data-search-tickets-slot]').innerHTML = tickets;
            found.dataset.for = query;
            hideRepeats();
            settled();
        } catch (error) {
            if (error.name !== 'AbortError') settle('Tasks could not be searched. Please try again.');
        }
    };

    const searchTickets = async (query, signal) => {
        try {
            const html = await get(root.dataset.searchTickets, query, signal);
            let slot = found.querySelector('[data-search-tickets-slot]');
            if (!slot) {
                slot = document.createElement('div');
                slot.dataset.searchTicketsSlot = '';
                found.append(slot);
            }
            slot.innerHTML = html;
            found.dataset.ticketsFor = query;
        } catch { /* the tasks and places are still there, and New task explains what is wrong with tickets */ }
        if (signal.aborted) return;
        ticketsDue = false;
        if (found.dataset.for === query) settled();
    };

    const changed = () => {
        const query = input.value.trim();
        timers.forEach(clearTimeout);
        request?.abort();
        list.querySelectorAll('[data-moved]').forEach((option) => delete option.dataset.moved);
        delete found.dataset.for;
        delete found.dataset.ticketsFor;

        if (!query) {
            found.replaceChildren();
            settle();
            return;
        }

        request = new AbortController();
        const { signal } = request;
        ticketsDue = Boolean(root.dataset.searchTickets);
        // The last results stay, narrowed by lifna-ui, until the new ones arrive, so the list doesn't blink.
        if (found.childElementCount) hideRepeats();
        settle('Searching…');
        timers = [setTimeout(() => search(query, signal), wait)];
        if (root.dataset.searchTickets) timers.push(setTimeout(() => searchTickets(query, signal), ticketWait));
    };

    // After lifna-ui's own filter, which listens on the document.
    input.addEventListener('input', () => setTimeout(changed));
    input.addEventListener('keydown', (event) => {
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
        setTimeout(() => {
            list.querySelectorAll('[data-moved]').forEach((option) => delete option.dataset.moved);
            const active = list.querySelector('[role="option"][aria-selected="true"]');
            if (active) active.dataset.moved = '';
        });
    });
    // lifna-ui empties the box when it closes without saying so.
    dialog.addEventListener('close', () => setTimeout(changed));
}
