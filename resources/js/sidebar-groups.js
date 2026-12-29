// A group someone folds stays folded on the next page, in this browser.
export function initSidebarGroups(storage = window.localStorage) {
    const KEY = 'pilot-task-groups';
    const read = () => {
        try {
            return JSON.parse(storage.getItem(KEY)) ?? {};
        } catch {
            return {};
        }
    };
    const folded = read();

    document.querySelectorAll('[data-sidebar-tasks] [data-task-group]').forEach((group) => {
        const key = group.dataset.taskGroup;
        if (folded[key]) group.open = false;
        group.querySelector('summary')?.addEventListener('click', () => {
            // The click hasn't opened or closed it yet.
            try {
                storage.setItem(KEY, JSON.stringify({ ...read(), [key]: group.open }));
            } catch {
                // Storage can be full or refused; the group still folds on this page.
            }
        });
    });
}
