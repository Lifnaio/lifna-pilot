{{-- One viewer for every design on the page; designs.js fills it from the picture that was pressed. --}}
<x-lifna::dialog id="design-view" title="Design" description="Design" class="!max-w-5xl">
    <div class="mb-3 flex max-w-full flex-wrap gap-px rounded-control border border-line bg-subtle p-0.5" role="group" aria-label="Design" data-design-switch hidden></div>
    <img src="" alt="" class="mx-auto max-w-full rounded-control border border-line" data-design-picture>
    <div class="rounded-control border border-line bg-subtle px-4 py-10 text-center text-sm" data-design-picture-missing hidden>
        <iconify-icon icon="lucide:image-off" class="text-2xl text-fg-muted" aria-hidden="true"></iconify-icon>
        <p class="mt-2 font-medium text-fg">This saved picture isn't available</p>
        <p class="mt-1 text-fg-muted">Pilot can no longer find the file it kept for this version. The design in Figma may have changed since.</p>
    </div>
    <x-slot:footer>
        <form method="POST" action="" class="mr-auto" data-design-remove data-confirm="Take this design off the task? It stays in Figma." hidden>
            @csrf
            @method('DELETE')
            <x-lifna::button variant="ghost" icon="lucide:x" class="max-sm:h-10">Remove</x-lifna::button>
        </form>
        <x-lifna::button href="https://www.figma.com" target="_blank" rel="noopener noreferrer" variant="secondary" class="max-sm:h-10" data-design-figma><x-lifna::brand-logo brand="figma" size="sm" class="-ml-0.5" />Open in Figma</x-lifna::button>
    </x-slot:footer>
</x-lifna::dialog>
@if ($figmaAvailable && $canEditDesigns && $figmaConnection)
    <x-lifna::dialog id="add-design" title="Add a design" :data-open-on-load="session('design_error') ? '' : null">
        <form id="add-design-form" method="POST" action="{{ route('projects.tasks.designs.store', [$project, $task]) }}">
            @csrf
            <label for="design-url" class="text-sm font-medium text-fg">Link to a frame in Figma</label>
            <x-lifna::input id="design-url" name="url" type="url" required maxlength="2000" :value="old('url')" placeholder="https://www.figma.com/design/…" class="mt-1.5" aria-describedby="design-url-help{{ session('design_error') ? ' design-url-error' : '' }}" />
            @if (session('design_error'))
                <p id="design-url-error" class="mt-1.5 text-xs text-danger-fg" role="alert">{{ session('design_error') }}</p>
            @endif
            <p id="design-url-help" class="mt-1.5 text-xs text-fg-muted">In Figma, right-click the frame, choose Copy/Paste as, then Copy link to selection.</p>
        </form>
        <x-slot:footer>
            <x-lifna::button type="button" variant="ghost" class="max-sm:h-10" data-lifna-close>Cancel</x-lifna::button>
            <x-lifna::button form="add-design-form" class="max-sm:h-10">Add design</x-lifna::button>
        </x-slot:footer>
    </x-lifna::dialog>
@endif
@if ($designsDue ?? false)
    {{-- Sent by designs.js once the page is up, so nobody waits for Figma to see their task. --}}
    <form method="POST" action="{{ route('projects.tasks.designs.check', [$project, $task]) }}" data-designs-check hidden>@csrf</form>
@endif
