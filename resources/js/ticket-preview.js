// Clicking a Jira ticket on the Tickets tab previews it in a dialog instead of leaving Pilot.
// Ctrl, Cmd, Shift and middle clicks still open Jira, as a link would.
export function initTicketPreview() {
    const dialog = document.querySelector('[data-jira-preview-dialog]');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    const content = dialog.querySelector('[data-jira-preview-content]');
    let current = null;

    const loading = (text) => {
        content.innerHTML = '';
        const p = document.createElement('p');
        p.className = 'p-6 text-sm text-slate-500';
        p.textContent = text;
        content.append(p);
    };

    document.addEventListener('click', async (event) => {
        const link = event.target.closest('[data-jira-preview]');
        if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();

        const url = link.dataset.jiraPreview;
        current = url;
        loading('Loading the ticket from Jira…');
        dialog.showModal();
        // Keep the list behind the dialog still while the preview scrolls.
        document.documentElement.classList.add('overflow-hidden');

        try {
            const response = await fetch(url, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
            if (current !== url) return;
            if (!response.ok) throw new Error(String(response.status));
            // The fragment is rendered by Pilot with every Jira value escaped.
            content.innerHTML = await response.text();
        } catch {
            if (current === url) loading('The preview could not be loaded. Please try again.');
        }
    });

    dialog.querySelector('[data-jira-preview-close]')?.addEventListener('click', () => dialog.close());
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
