// Parts of a page that wait on other services, such as the tickets to pick up next, load after
// the page so it never waits on Jira or GitHub. The fragment is rendered by Pilot with every value escaped.
export function initLazyFragments() {
    document.querySelectorAll('[data-lazy-fragment]').forEach(async (target) => {
        try {
            const response = await fetch(target.dataset.lazyFragment, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error(String(response.status));
            target.innerHTML = await response.text();
        } catch {
            target.querySelector('[data-lazy-loading]')?.replaceChildren(target.dataset.lazyError ?? 'This could not be loaded. Please refresh the page.');
        }
    });
}
