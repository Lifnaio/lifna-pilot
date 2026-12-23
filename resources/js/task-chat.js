import { initNewMessages } from './new-message';
import { initQuestionCards } from './question-card';

// Refreshes the chat while the agent is replying, and sends on Enter.
export function initTaskChat() {
    document.querySelectorAll('form[data-chat-composer] [data-lifna-composer-input]').forEach(sendOnEnter);

    const keepPlace = initNewMessages() ?? ((refresh) => refresh());

    const poll = async () => {
        const chat = document.getElementById('task-chat');
        const url = chat?.dataset.pollUrl;
        if (!url) return;

        try {
            const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (response.ok) {
                const html = await response.text();
                keepPlace(() => { chat.outerHTML = html; });
                const fresh = document.getElementById('task-chat');
                const progress = fresh?.querySelector('template[data-progress]');
                if (progress) {
                    document.getElementById('task-progress')?.replaceWith(progress.content.cloneNode(true));
                    progress.remove();
                }
                const status = fresh?.querySelector('template[data-task-status]');
                if (status) {
                    document.getElementById('task-status')?.replaceWith(status.content.cloneNode(true));
                    status.remove();
                }
                if (fresh) initQuestionCards(fresh);
                if (!fresh?.dataset.pollUrl) return;
            }
        } catch {
            // Network blip: try again on the next tick.
        }
        setTimeout(poll, 2500);
    };

    setTimeout(poll, 2500);
}

function sendOnEnter(field) {
    // Safari fires the Enter that confirms an IME candidate after compositionend, with
    // isComposing false, so track composition ourselves and also honour keyCode 229.
    let composing = false;
    field.addEventListener('compositionstart', () => { composing = true; });
    field.addEventListener('compositionend', () => { composing = false; });

    field.addEventListener('keydown', (event) => {
        // Ctrl+Enter and Cmd+Enter are the shared composer's own, so they aren't handled twice.
        if (event.key !== 'Enter' || event.shiftKey || event.altKey || event.ctrlKey || event.metaKey) return;
        if (event.isComposing || composing || event.keyCode === 229) return;
        event.preventDefault();

        const form = field.form;
        if (!form || 'sending' in form.dataset) return;

        // Clicking Send, rather than requestSubmit(), runs the same path as the button and
        // still works in browsers without requestSubmit(), where Enter used to do nothing.
        const send = form.querySelector('[data-lifna-composer-send]');
        if (send) send.click();
        else if (form.requestSubmit) form.requestSubmit();
        else form.submit();
    });
}
