@php($attachments = $task->attachments())
@php($links = $task->ticketLinks())
<x-lifna::card title="Files and links">
    @if ($canChat)
        <x-slot:actions>
            <form method="POST" action="{{ route('projects.tasks.ticket-files', [$project, $task]) }}">
                @csrf
                <button type="submit" class="inline-flex items-center rounded-md p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" title="Check Jira for new files and links">
                    <iconify-icon icon="lucide:refresh-cw"></iconify-icon><span class="sr-only">Check Jira for new files and links</span>
                </button>
            </form>
        </x-slot:actions>
    @endif
    @if ($attachments === [] && $links === [])
        <p class="text-sm text-slate-500">{{ $task->ticket_files_checked_at ? 'The ticket has no attached files or links.' : 'Not checked yet. Use the refresh button to look for files and links on the ticket.' }}</p>
    @else
        <ul class="-my-1 space-y-2 text-sm" data-ticket-files>
            @foreach ($attachments as $file)
                <li class="flex items-start gap-2">
                    <iconify-icon icon="lucide:paperclip" class="mt-0.5 flex-shrink-0 text-slate-400"></iconify-icon>
                    <div class="min-w-0">
                        <a href="{{ $project->organisation->jira_site_url }}/secure/attachment/{{ $file['id'] }}/{{ rawurlencode($file['filename']) }}" target="_blank" rel="noopener noreferrer" class="block break-words font-medium text-purple-700 hover:underline">{{ $file['filename'] }}</a>
                        <p class="text-xs text-slate-500">{{ \Illuminate\Support\Number::fileSize($file['size']) }}</p>
                    </div>
                </li>
            @endforeach
            @foreach ($links as $link)
                <li class="flex items-start gap-2">
                    <iconify-icon icon="lucide:link-2" class="mt-0.5 flex-shrink-0 text-slate-400"></iconify-icon>
                    <div class="min-w-0">
                        <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="block break-words font-medium text-purple-700 hover:underline">{{ mb_strlen($link['text']) >= 6 ? $link['text'] : \Illuminate\Support\Str::limit(preg_replace('#^https?://#i', '', $link['url']), 60) }}</a>
                        <p class="truncate text-xs text-slate-500" title="{{ $link['url'] }}">{{ parse_url($link['url'], PHP_URL_HOST) }}</p>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
    @if ($attachments !== [])
        <p class="mt-3 text-xs text-slate-500">The agent can open text files, PDFs, Word documents and images when it needs them. Pilot reads them from Jira each time and never keeps a copy.</p>
    @endif
</x-lifna::card>
