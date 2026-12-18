// Clicking a ticket file on the task page shows it in a dialog, fetched through Pilot so nobody
// needs to be signed in to Jira in the browser. Ctrl, Cmd, Shift and middle clicks still open Jira.
export function initAttachmentPreview() {
    const dialog = document.querySelector('[data-attachment-dialog]');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    const content = dialog.querySelector('[data-attachment-content]');
    const title = dialog.querySelector('[data-attachment-title]');
    const jira = dialog.querySelector('[data-attachment-jira]');
    let current = null;
    let objectUrl = null;

    const message = (text) => {
        content.innerHTML = '';
        const p = document.createElement('p');
        p.className = 'm-auto p-6 text-sm text-slate-500';
        p.textContent = text;
        content.append(p);
    };

    const show = async (kind, blob) => {
        content.innerHTML = '';

        if (kind === 'text') {
            const pre = document.createElement('pre');
            pre.className = 'w-full self-stretch whitespace-pre-wrap break-words bg-white p-5 font-mono text-xs text-slate-800';
            pre.textContent = await blob.text();
            content.append(pre);
            return;
        }

        objectUrl = URL.createObjectURL(blob);

        if (kind === 'pdf') {
            const frame = document.createElement('iframe');
            frame.className = 'h-[80vh] w-full self-stretch';
            frame.title = title.textContent;
            frame.src = objectUrl;
            content.append(frame);
            return;
        }

        const img = document.createElement('img');
        img.className = 'm-auto max-h-[75vh] max-w-full object-contain';
        img.alt = title.textContent;
        img.src = objectUrl;
        content.append(img);
    };

    document.addEventListener('click', async (event) => {
        const link = event.target.closest('[data-attachment-preview]');
        if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();

        const url = link.dataset.attachmentPreview;
        current = url;
        title.textContent = link.textContent.trim();
        jira.href = link.href;
        message('Loading the file from Jira…');
        dialog.showModal();
        document.documentElement.classList.add('overflow-hidden');

        try {
            const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (current !== url) return;
            // Pilot answers 422 with a sentence to show when Jira won't give the file.
            if (response.status === 422) return message(await response.text());
            if (!response.ok) throw new Error(String(response.status));
            const blob = await response.blob();
            if (current === url) await show(link.dataset.attachmentKind, blob);
        } catch {
            if (current === url) message('The file could not be loaded. Please try again, or open it in Jira.');
        }
    });

    dialog.querySelector('[data-attachment-close]')?.addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
    dialog.addEventListener('close', () => {
        current = null;
        content.innerHTML = '';
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = null;
        document.documentElement.classList.remove('overflow-hidden');
    });
}
