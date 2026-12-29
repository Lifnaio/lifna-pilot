// "Latest message": a way back to the end of a long conversation for someone reading further up. It gives way to "New
// message" (new-message.js), and to the buttons of a card pinned to the bottom of the screen, which it would cover.
const PINNED = '[data-plan-actions], [data-decision] > .sticky, [data-question-card] .sticky, [data-jira-comment] .sticky';

export function initThreadEnd(thread) {
    const jump = document.querySelector('[data-to-latest]');
    const flag = document.querySelector('[data-new-message]');
    if (!jump) return;

    const covers = () => {
        const end = thread.getBoundingClientRect().bottom;
        return [...thread.querySelectorAll(PINNED)].some((bar) => {
            const box = bar.getBoundingClientRect();
            return box.height > 0 && box.top < end && box.bottom > end - 64;
        });
    };
    const update = () => {
        const left = thread.scrollHeight - thread.clientHeight - thread.scrollTop;
        jump.hidden = left < thread.clientHeight || !(flag?.hidden ?? true) || covers();
    };

    jump.querySelector('button').addEventListener('click', () => {
        const pressed = document.activeElement === jump.querySelector('button');
        thread.scrollTop = thread.scrollHeight;
        update();
        // The button has gone, so from the keyboard focus moves to the conversation it led to.
        if (pressed) thread.focus({ preventScroll: true });
    });

    let waiting = false;
    thread.addEventListener('scroll', () => {
        if (waiting) return;
        waiting = true;
        requestAnimationFrame(() => { waiting = false; update(); });
    }, { passive: true });
    new ResizeObserver(update).observe(thread);
    if (flag) new MutationObserver(update).observe(flag, { attributes: true, attributeFilter: ['hidden'] });
    update();
}
