// Only a new email address needs the current password, so the box appears once the address changes.
// The server asks for it either way.
export function initProfileForm(root = document) {
    const form = root.querySelector('[data-profile-form]');
    const email = form?.querySelector('[name="email"]');
    const password = form?.querySelector('[data-email-password]');
    if (!email || !password) return;

    const saved = form.dataset.savedEmail;
    const update = () => {
        password.hidden = email.value.trim() === saved;
        // A password left behind in a hidden box would be sent for nothing.
        if (password.hidden) password.querySelector('input').value = '';
    };

    email.addEventListener('input', update);
    update();
}
