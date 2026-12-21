// Stand-in for the log viewer's part of lifna-ui's shared behaviours (Lifnaio/lifna-ui#12, v0.3.1): wrap, expand,
// copy and download act on the lines on the page, never a URL of their own. Delete with the ui/log-viewer stand-in.
export function initLogViewer() {
    document.addEventListener('click', (event) => {
        const el = event.target;
        const log = el.closest?.('[data-lifna-log]');
        if (!log) return;

        const logText = () => Array.from(log.querySelectorAll('[data-log-line]')).map((li) => {
            const time = li.querySelector('[data-log-time]');
            const text = li.querySelector('[data-log-text]')?.cloneNode(true);
            text?.querySelectorAll('.sr-only').forEach((n) => n.remove());
            return (time ? `${time.textContent} ` : '') + (text ? text.textContent : '');
        }).join('\n');

        const wrap = el.closest('[data-log-wrap]');
        if (wrap) {
            const on = log.dataset.wrap !== 'true';
            log.dataset.wrap = on ? 'true' : 'false';
            wrap.setAttribute('aria-pressed', on ? 'true' : 'false');
            return;
        }

        const expand = el.closest('[data-log-expand]');
        if (expand) {
            const open = log.dataset.expanded !== 'true';
            log.dataset.expanded = open ? 'true' : 'false';
            expand.setAttribute('aria-expanded', open ? 'true' : 'false');
            const label = expand.querySelector('[data-log-expand-label]');
            if (label) label.textContent = open ? 'Collapse' : 'Expand';
            return;
        }

        const copy = el.closest('[data-log-copy]');
        if (copy && navigator.clipboard) {
            navigator.clipboard.writeText(logText()).then(() => {
                const label = copy.querySelector('[data-copy-label]');
                if (label) {
                    const was = label.textContent;
                    label.textContent = 'Copied';
                    setTimeout(() => { label.textContent = was; }, 1600);
                }
                window.lifnaAnnounce?.('Log copied to clipboard');
            }, () => {});
            return;
        }

        const download = el.closest('[data-log-download]');
        if (download) {
            const url = URL.createObjectURL(new Blob([`${logText()}\n`], { type: 'text/plain' }));
            const a = document.createElement('a');
            a.href = url;
            a.download = download.dataset.logDownload || 'output.log';
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 0);
        }
    });
}
