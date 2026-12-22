@php($attachments = $task->attachments())
<x-task.details-card title="Files" collapsible :open="false" :summary="$attachments === [] ? 'None' : trans_choice('{1} :count file|[2,*] :count files', count($attachments))">
    <div class="px-3.5 py-3">
    @if ($attachments === [])
        <p class="text-xs text-fg-muted">{{ $task->ticket_files_checked_at ? 'The ticket has no attached files.' : 'Not checked yet.' }}</p>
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
        <x-lifna::dialog id="attachment-dialog" title="File" size="lg" class="!max-w-4xl" data-attachment-dialog>
            <div data-attachment-content class="-mx-5 -my-4 flex min-h-48 bg-subtle"></div>
            <x-slot:footer>
                <x-lifna::button variant="secondary" size="sm" icon="lucide:external-link" href="#" target="_blank" rel="noopener noreferrer" data-attachment-jira>Open in Jira</x-lifna::button>
            </x-slot:footer>
        </x-lifna::dialog>
    @endif
    {{-- In the body, not the summary row: a button inside <summary> is a control inside a control. --}}
    @if ($canStartTasks)
        <form method="POST" action="{{ route('projects.tasks.ticket-files', [$project, $task]) }}" class="mt-3">
            @csrf
            <x-lifna::button type="submit" size="sm" variant="secondary" icon="lucide:refresh-cw">Check Jira for new files</x-lifna::button>
        </form>
    @endif
    </div>
</x-task.details-card>
