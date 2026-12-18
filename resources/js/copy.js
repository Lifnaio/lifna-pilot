// Copy buttons: <button data-copy="text">, with an optional [data-copy-label] inside that reads "Copied" after.
export function initCopy() {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-copy]');
        if (!button) return;

        navigator.clipboard?.writeText(button.dataset.copy).then(() => {
            const label = button.querySelector('[data-copy-label]');
            if (label) label.textContent = 'Copied';
        });
    });
}
