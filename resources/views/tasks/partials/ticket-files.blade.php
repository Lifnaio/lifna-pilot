@php($attachments = $task->attachments())
<x-task.details-card title="Files" collapsible :open="false" :summary="$attachments === [] ? 'None' : trans_choice('{1} :count file|[2,*] :count files', count($attachments))">
    @if ($canStartTasks)
        <x-slot:verdict>
            <form method="POST" action="{{ route('projects.tasks.ticket-files', [$project, $task]) }}">
                @csrf
                <button type="submit" class="-my-1.5 inline-flex h-8 w-8 items-center justify-center rounded-control text-fg-muted hover:bg-subtle hover:text-fg [@media(pointer:coarse)]:h-10 [@media(pointer:coarse)]:w-10" title="Check Jira for new files">
                    <iconify-icon icon="lucide:refresh-cw"></iconify-icon><span class="sr-only">Check Jira for new files</span>
                </button>
            </form>
        </x-slot:verdict>
    @endif
    <div class="px-3.5 py-3">
    @if ($attachments === [])
        <p class="text-xs text-fg-muted">{{ $task->ticket_files_checked_at ? 'The ticket has no attached files.' : 'Not checked yet. Use the refresh button to look for files on the ticket.' }}</p>
    @else
        <ul class="space-y-2 text-sm" data-ticket-files>
            @foreach ($attachments as $file)
                <li class="flex items-start gap-2">
                    <iconify-icon icon="lucide:paperclip" class="mt-0.5 flex-shrink-0 text-fg-subtle"></iconify-icon>
                    <div class="min-w-0">
                        <a href="{{ $project->organisation->jira_site_url }}/secure/attachment/{{ $file['id'] }}/{{ rawurlencode($file['filename']) }}" target="_blank" rel="noopener noreferrer" class="block break-words font-medium text-accent-fg hover:underline"
                            @if ($kind = \App\Services\Tasks\AttachmentPreview::kind($file)) data-attachment-preview="{{ route('projects.tasks.ticket-files.show', [$project, $task, $file['id']]) }}" data-attachment-kind="{{ $kind }}" @endif>{{ $file['filename'] }}</a>
                        <p class="text-xs text-fg-muted">{{ \Illuminate\Support\Number::fileSize($file['size']) }}</p>
                    </div>
                </li>
            @endforeach
        </ul>
        <p class="mt-3 text-xs text-fg-muted">The agent can open text files, PDFs, Word documents and images when it needs them. Images, PDFs and text files open here when you click them. Pilot reads files from Jira each time and never keeps a copy.</p>
        {{-- Filled by resources/js/attachment-preview.js; without JavaScript, file names still open Jira. --}}
        <dialog data-attachment-dialog aria-labelledby="attachment-dialog-title"
            class="w-full max-w-4xl overflow-hidden rounded-card border border-line bg-surface p-0 shadow-overlay backdrop:bg-black/40">
            <div class="flex items-center gap-3 border-b border-line px-5 py-3">
                <h2 id="attachment-dialog-title" data-attachment-title class="min-w-0 flex-1 truncate text-sm font-semibold text-fg"></h2>
                <a data-attachment-jira href="#" target="_blank" rel="noopener noreferrer" class="inline-flex flex-shrink-0 items-center gap-1 text-sm font-medium text-accent-fg hover:underline">
                    <iconify-icon icon="lucide:external-link"></iconify-icon> Open in Jira
                </a>
                <button type="button" data-attachment-close aria-label="Close"
                    class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-control text-fg-subtle hover:bg-subtle hover:text-fg-muted">
                    <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
                </button>
            </div>
            <div data-attachment-content class="flex max-h-[80vh] min-h-48 overflow-auto bg-subtle"></div>
        </dialog>
    @endif
    </div>
</x-task.details-card>
