// Shows a page that Pilot renders in a dialog instead of leaving the task or list behind it.
// Ctrl, Cmd, Shift and middle clicks still follow the link, as does a browser without scripts.
export function initFragmentDialog({ dialog, content, trigger, urlOf, loading, failed }) {
    if (!dialog || typeof dialog.showModal !== 'function') return;

    let current = null;

    const message = (text) => {
        content.innerHTML = '';
        const p = document.createElement('p');
        p.className = 'p-6 text-sm text-fg-muted';
        p.setAttribute('role', 'status');
        p.textContent = text;
        content.append(p);
    };

    document.addEventListener('click', async (event) => {
        const link = event.target.closest(trigger);
        if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();

        // A new object each time, so a slow answer from an earlier opening never fills a later one.
        const request = {};
        current = request;
        message(loading);
        // Through Lifna UI, so Escape puts focus back on the link.
        window.lifnaOpenDialog(dialog.id, link);
        // Keep the page behind the dialog still while the dialog scrolls.
        document.documentElement.classList.add('overflow-hidden');

        try {
            // Never stored: the same address can also be a whole page, which Back must not replace with this part of it.
            const response = await fetch(urlOf(link), { cache: 'no-store', headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
            // Redirected means somewhere else, such as the sign-in page once a session has ended.
            if (!response.ok || response.redirected) throw new Error(String(response.status));
            const html = await response.text();
            // Rendered by Pilot with every outside value escaped.
            if (current === request) content.innerHTML = html;
        } catch {
            if (current === request) message(failed);
        }
    });

    // A click on the backdrop lands on the dialog itself, outside its content box.
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
    dialog.addEventListener('close', () => {
        current = null;
        content.innerHTML = '';
        document.documentElement.classList.remove('overflow-hidden');
    });
}
