{{-- Filled by resources/js/ticket-preview.js; without JavaScript, ticket titles still open Jira. --}}
<dialog data-jira-preview-dialog aria-label="Ticket preview"
    class="w-full max-w-2xl overflow-hidden rounded-card border border-line bg-surface p-0 shadow-overlay backdrop:bg-black/40">
    <div class="relative max-h-[85vh] overflow-y-auto">
        <button type="button" data-jira-preview-close aria-label="Close preview"
            class="absolute right-3 top-3 z-10 flex h-9 w-9 items-center justify-center rounded-control text-fg-subtle hover:bg-subtle hover:text-fg-muted">
            <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
        </button>
        <div data-jira-preview-content></div>
    </div>
</dialog>
