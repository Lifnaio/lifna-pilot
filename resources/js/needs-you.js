import { livePatch } from './live-patch';

const EVERY = 5000; // at most one refresh in this many milliseconds, however often the window gains focus

// Keeps the bell true on a page that stays open. The number on the app icon follows the tasks by itself, so without this
// the icon could show 1 beside a bell that still said nothing was waiting.
export function initNeedsYou() {
    const bell = document.querySelector('[data-bell]');
    if (!bell?.dataset.bell) return;

    const patch = livePatch(bell);
    let last = Date.now();
    let asked = 0;

    const refresh = async ({ now = false } = {}) => {
        if (document.visibilityState !== 'visible' || (!now && Date.now() - last < EVERY)) return;
        last = Date.now();
        const turn = ++asked;

        try {
            const response = await fetch(bell.dataset.bell, { cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) return;
            const fresh = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-bell]');
            // Not the bell, such as the sign-in page once a session has ended, or an answer a later question has overtaken.
            if (fresh && turn === asked) patch(fresh);
        } catch {
            // Offline: the next focus or interval tries again.
        }
    };

    document.addEventListener('visibilitychange', () => refresh());
    window.addEventListener('focus', () => refresh());
    window.addEventListener('online', () => refresh());
    window.addEventListener('pageshow', (event) => event.persisted && refresh({ now: true }));
    // Pilot finished what it was doing on the task that is open (task-chat.js).
    document.addEventListener('pilot:settled', () => refresh({ now: true }));
    // The service worker just showed a notification, which changes the number on the icon too.
    navigator.serviceWorker?.addEventListener('message', (event) => event.data?.type === 'lifna:notified' && refresh({ now: true }));
    if (bell.dataset.bellEvery) setInterval(refresh, bell.dataset.bellEvery * 1000);
}
