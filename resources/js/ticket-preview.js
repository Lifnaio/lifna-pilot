import { initFragmentDialog } from './fragment-dialog';

// Clicking a Jira ticket on the Tickets tab previews it in a dialog instead of leaving Pilot.
export function initTicketPreview() {
    const dialog = document.querySelector('[data-jira-preview-dialog]');

    initFragmentDialog({
        dialog,
        content: dialog?.querySelector('[data-jira-preview-content]'),
        trigger: '[data-jira-preview]',
        urlOf: (link) => link.dataset.jiraPreview,
        loading: 'Loading the ticket from Jira…',
        failed: 'The preview could not be loaded. Please try again.',
    });
}
