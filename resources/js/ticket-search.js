// The ticket searches on New task and the Tickets page: a pasted link names one ticket, so it opens without a second press.
export function initTicketSearch() {
    const form = document.querySelector('[data-ticket-search]');
    const input = form?.querySelector('input[name="q"], input[name="text"]');
    if (!input) return;

    input.addEventListener('paste', () => {
        // The field has the pasted text only once the event is over.
        setTimeout(() => {
            if (/^\s*https?:\/\/\S+\s*$/i.test(input.value)) form.requestSubmit();
        });
    });
}
