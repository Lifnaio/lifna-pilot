import { initQuestionCards } from './question-card';

// Refreshes the chat while the agent is replying, and sends on Enter.
export function initTaskChat() {
    document.querySelectorAll('[data-submit-on-enter]').forEach((field) => {
        field.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                field.form.requestSubmit();
            }
        });
    });

    const poll = async () => {
        const chat = document.getElementById('task-chat');
        const url = chat?.dataset.pollUrl;
        if (!url) return;

        try {
            const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (response.ok) {
                chat.outerHTML = await response.text();
                const fresh = document.getElementById('task-chat');
                const progress = fresh?.querySelector('template[data-progress]');
                if (progress) {
                    document.getElementById('task-progress')?.replaceWith(progress.content.cloneNode(true));
                    progress.remove();
                }
                if (fresh) initQuestionCards(fresh);
                if (!fresh?.dataset.pollUrl) {
                    document.getElementById('latest')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    return;
                }
            }
        } catch {
            // Network blip: try again on the next tick.
        }
        setTimeout(poll, 2500);
    };

    setTimeout(poll, 2500);
}
