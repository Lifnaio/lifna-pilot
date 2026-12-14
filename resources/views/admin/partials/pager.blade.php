@if ($paginator->hasPages())
    <nav class="flex items-center justify-between border-t border-slate-100 px-5 py-3 text-sm" aria-label="Pages">
        <span class="text-slate-500">Showing {{ $paginator->firstItem() }} to {{ $paginator->lastItem() }} of {{ number_format($paginator->total()) }}</span>
        <span class="flex gap-2">
            @if ($paginator->previousPageUrl())
                <x-lifna::button size="sm" variant="secondary" icon="lucide:chevron-left" :href="$paginator->previousPageUrl()">Previous</x-lifna::button>
            @endif
            @if ($paginator->nextPageUrl())
                <x-lifna::button size="sm" variant="secondary" :href="$paginator->nextPageUrl()">Next</x-lifna::button>
            @endif
        </span>
    </nav>
@endif
