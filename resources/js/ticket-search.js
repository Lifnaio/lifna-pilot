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

    // A Jira project's own statuses only, once one is chosen. The server ignores one the project doesn't have.
    const project = form.querySelector('[data-jira-project-filter]');
    const status = form.querySelector('select[name="status"]');
    const narrow = () => {
        status.querySelectorAll('option[data-jira-projects]').forEach((option) => {
            const has = !project.value || option.dataset.jiraProjects.split(' ').includes(project.value);
            option.hidden = option.disabled = !has;
            if (!has && option.selected) status.value = 'open';
        });
    };
    if (project && status) {
        project.addEventListener('change', narrow);
        narrow();
    }
}
