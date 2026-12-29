// The theme choice in the account menu. lifna-ui's own script keeps the choice and applies it (window.lifnaSetTheme).
export function initThemeMenu() {
    const options = [...document.querySelectorAll('[data-theme-option]')];
    const sync = () => {
        const chosen = document.documentElement.dataset.themePreference || 'system';
        options.forEach((option) => option.setAttribute('aria-checked', String(option.dataset.themeOption === chosen)));
    };

    options.forEach((option) => option.addEventListener('click', () => {
        window.lifnaSetTheme?.(option.dataset.themeOption);
        sync();
    }));
    sync();
}
