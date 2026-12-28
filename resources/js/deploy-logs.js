import { initFragmentDialog } from './fragment-dialog';

// View in Pilot on the Preview card shows the deploy logs over the task instead of leaving it.
export function initDeployLogs() {
    const dialog = document.querySelector('[data-deploy-logs-dialog]');

    initFragmentDialog({
        dialog,
        content: dialog?.querySelector('[data-deploy-logs-content]'),
        trigger: '[data-preview-deploys-link]',
        urlOf: (link) => link.href,
        loading: 'Loading the deploy logs…',
        failed: 'The deploy logs could not be loaded. Close this and try again.',
    });
}
