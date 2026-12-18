{{-- Filled by resources/js/ticket-preview.js; without JavaScript, ticket titles still open Jira. --}}
<dialog data-jira-preview-dialog aria-label="Ticket preview"
    class="w-full max-w-2xl overflow-hidden rounded-2xl border border-slate-200 bg-white p-0 shadow-2xl shadow-slate-950/20 backdrop:bg-slate-900/40">
    <div class="relative max-h-[85vh] overflow-y-auto">
        <button type="button" data-jira-preview-close aria-label="Close preview"
            class="absolute right-3 top-3 z-10 flex h-9 w-9 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700">
            <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
        </button>
        <div data-jira-preview-content></div>
    </div>
</dialog>
