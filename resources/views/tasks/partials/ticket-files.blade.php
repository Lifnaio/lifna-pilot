@php($attachments = $task->attachments())
<x-lifna::card title="Files">
    @if ($canStartTasks)
        <x-slot:actions>
            <form method="POST" action="{{ route('projects.tasks.ticket-files', [$project, $task]) }}">
                @csrf
                <button type="submit" class="inline-flex items-center rounded-md p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" title="Check Jira for new files">
                    <iconify-icon icon="lucide:refresh-cw"></iconify-icon><span class="sr-only">Check Jira for new files</span>
                </button>
            </form>
        </x-slot:actions>
    @endif
    @if ($attachments === [])
        <p class="text-sm text-slate-500">{{ $task->ticket_files_checked_at ? 'The ticket has no attached files.' : 'Not checked yet. Use the refresh button to look for files on the ticket.' }}</p>
    @else
        <ul class="-my-1 space-y-2 text-sm" data-ticket-files>
            @foreach ($attachments as $file)
                <li class="flex items-start gap-2">
                    <iconify-icon icon="lucide:paperclip" class="mt-0.5 flex-shrink-0 text-slate-400"></iconify-icon>
                    <div class="min-w-0">
                        <a href="{{ $project->organisation->jira_site_url }}/secure/attachment/{{ $file['id'] }}/{{ rawurlencode($file['filename']) }}" target="_blank" rel="noopener noreferrer" class="block break-words font-medium text-purple-700 hover:underline"
                            @if ($kind = \App\Services\Tasks\AttachmentPreview::kind($file)) data-attachment-preview="{{ route('projects.tasks.ticket-files.show', [$project, $task, $file['id']]) }}" data-attachment-kind="{{ $kind }}" @endif>{{ $file['filename'] }}</a>
                        <p class="text-xs text-slate-500">{{ \Illuminate\Support\Number::fileSize($file['size']) }}</p>
                    </div>
                </li>
            @endforeach
        </ul>
        <p class="mt-3 text-xs text-slate-500">The agent can open text files, PDFs, Word documents and images when it needs them. Images, PDFs and text files open here when you click them. Pilot reads files from Jira each time and never keeps a copy.</p>
        {{-- Filled by resources/js/attachment-preview.js; without JavaScript, file names still open Jira. --}}
        <dialog data-attachment-dialog aria-labelledby="attachment-dialog-title"
            class="w-full max-w-4xl overflow-hidden rounded-2xl border border-slate-200 bg-white p-0 shadow-2xl shadow-slate-950/20 backdrop:bg-slate-900/40">
            <div class="flex items-center gap-3 border-b border-slate-200 px-5 py-3">
                <h2 id="attachment-dialog-title" data-attachment-title class="min-w-0 flex-1 truncate text-sm font-semibold text-slate-900"></h2>
                <a data-attachment-jira href="#" target="_blank" rel="noopener noreferrer" class="inline-flex flex-shrink-0 items-center gap-1 text-sm font-medium text-purple-700 hover:underline">
                    <iconify-icon icon="lucide:external-link"></iconify-icon> Open in Jira
                </a>
                <button type="button" data-attachment-close aria-label="Close"
                    class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700">
                    <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
                </button>
            </div>
            <div data-attachment-content class="flex max-h-[80vh] min-h-48 overflow-auto bg-slate-50"></div>
        </dialog>
    @endif
</x-lifna::card>
