const STORAGE_KEY = 'pilot-sidebar-collapsed';

export function initSidebar() {
    const sidebar = document.getElementById('sidebar');
    if (!sidebar) return;

    const backdrop = document.querySelector('[data-sidebar-backdrop]');

    const setCollapsed = (collapsed) => {
        sidebar.dataset.collapsed = String(collapsed);
        document.querySelectorAll('[data-sidebar-collapse]').forEach((button) => {
            button.setAttribute('aria-expanded', String(!collapsed));
            button.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
        });
        localStorage.setItem(STORAGE_KEY, String(collapsed));
    };

    const setMobileOpen = (open) => {
        sidebar.dataset.open = String(open);
        backdrop?.classList.toggle('hidden', !open);
    };

    setCollapsed(sidebar.dataset.collapsed === 'true');

    document.querySelectorAll('[data-sidebar-collapse]').forEach((button) => {
        button.addEventListener('click', () => setCollapsed(sidebar.dataset.collapsed !== 'true'));
    });
    document.querySelectorAll('[data-sidebar-open]').forEach((button) => button.addEventListener('click', () => setMobileOpen(true)));
    document.querySelectorAll('[data-sidebar-close]').forEach((button) => button.addEventListener('click', () => setMobileOpen(false)));
    backdrop?.addEventListener('click', () => setMobileOpen(false));

    const menus = Array.from(document.querySelectorAll('[data-menu]'));
    const closeAll = (except) => menus.forEach((menu) => {
        if (menu === except) return;
        menu.querySelector('[data-menu-panel]')?.classList.add('hidden');
        menu.querySelectorAll('[data-menu-toggle]').forEach((t) => t.setAttribute('aria-expanded', 'false'));
    });

    menus.forEach((menu) => {
        const panel = menu.querySelector('[data-menu-panel]');
        menu.querySelectorAll('[data-menu-toggle]').forEach((toggle) => {
            toggle.addEventListener('click', (event) => {
                event.stopPropagation();
                const open = panel.classList.contains('hidden');
                closeAll(menu);
                panel.classList.toggle('hidden', !open);
                menu.querySelectorAll('[data-menu-toggle]').forEach((t) => t.setAttribute('aria-expanded', String(open)));
            });
        });
    });

    document.addEventListener('click', (event) => {
        if (!menus.some((menu) => menu.contains(event.target))) closeAll();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeAll();
            setMobileOpen(false);
        }
    });
}
