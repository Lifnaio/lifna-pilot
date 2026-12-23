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
            <a href="{{ $url }}" target="_blank" rel="noopener" class="block overflow-hidden rounded-control border border-line bg-subtle hover:border-line-strong" title="{{ $image->filename }}" data-attachment="image" data-filename="{{ $image->filename }}">
                <img src="{{ $url }}" alt="Screenshot {{ $image->filename }}" loading="lazy" width="{{ $image->width }}" height="{{ $image->height }}" class="h-32 w-auto max-w-[16rem] object-cover object-top">
            </a>
        @endforeach
    </div>
@endif
