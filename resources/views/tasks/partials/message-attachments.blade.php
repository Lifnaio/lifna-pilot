@if ($message->files->isNotEmpty())
    <div class="mt-1.5 flex flex-wrap gap-1.5" data-message-files>
        @foreach ($message->files as $file)
            <a href="{{ route('projects.tasks.files.show', [$project, $task, $file]) }}" class="inline-flex h-7 max-w-full items-center gap-1.5 rounded-control border border-line bg-surface px-2 font-mono text-xs text-fg-muted hover:border-line-strong hover:text-fg" data-attachment="file" data-filename="{{ $file->filename }}" download>
                <iconify-icon icon="lucide:paperclip" class="flex-shrink-0 text-xs" aria-hidden="true"></iconify-icon><span class="truncate">{{ $file->filename }}</span><span class="sr-only">, download</span>
            </a>
        @endforeach
    </div>
@endif
@if ($message->images->isNotEmpty())
    <div class="mt-2 flex flex-wrap gap-2" data-chat-images-shown>
        @foreach ($message->images as $image)
            @php($url = route('projects.tasks.images.show', [$project, $task, $image]))
            <div class="relative">
                <a href="{{ $url }}" target="_blank" rel="noopener" class="block overflow-hidden rounded-control border border-line bg-subtle hover:border-line-strong" title="{{ $image->filename }}" data-attachment="image" data-filename="{{ $image->filename }}">
                    <img src="{{ $url }}" alt="Screenshot {{ $image->filename }}" loading="lazy" width="{{ $image->width }}" height="{{ $image->height }}" class="h-32 w-auto max-w-[16rem] object-cover object-top">
                </a>
                @if ($image->user_id === auth()->id())
                    <form method="POST" action="{{ route('projects.tasks.images.destroy', [$project, $task, $image]) }}" class="absolute right-1 top-1" data-confirm="Delete this screenshot? It can't be undone, and the agent may already have seen it.">
                        @csrf
                        @method('DELETE')
                        <x-lifna::button type="submit" size="sm" variant="secondary" icon="lucide:trash-2" class="!px-2 max-sm:h-10 max-sm:w-10" title="Delete screenshot" data-delete-screenshot><span class="sr-only">Delete screenshot {{ $image->filename }}</span></x-lifna::button>
                    </form>
                @endif
            </div>
        @endforeach
    </div>
@endif
@if ($message->removed_images > 0)
    <p class="mt-2 inline-flex items-center gap-1.5 text-xs text-fg-muted" data-screenshots-removed><iconify-icon icon="lucide:image-off" aria-hidden="true"></iconify-icon> {{ $message->removed_images === 1 ? 'Screenshot deleted' : $message->removed_images.' screenshots deleted' }} by {{ $message->user?->name ?? 'a former member' }}</p>
@endif
@if ($message->attachedDesigns->isNotEmpty())
    <ul class="mt-2 flex flex-wrap gap-2" data-message-designs>
        @foreach ($message->attachedDesigns as $design)
            <li class="flex w-full max-w-sm items-center gap-3 rounded-control border border-line bg-surface p-2" data-attachment="design" data-design-id="{{ $design->id }}">
                @if ($design->latestSnapshot)
                    <x-figma.frame :project="$project" :task="$task" :design="$design" :snapshot="$design->latestSnapshot" class="h-12 w-[5.3rem] flex-shrink-0" />
                @endif
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-medium text-fg" data-design-name>{{ $design->label() }}</span>
                    <span class="flex items-center gap-1.5 text-xs text-fg-muted"><x-lifna::brand-logo brand="figma" size="xs" /><span class="truncate" data-design-file>{{ $design->file_name ?? 'Not opened yet' }}</span></span>
                </span>
            </li>
        @endforeach
    </ul>
@endif
