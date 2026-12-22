@props(['groups'])
{{-- groups: heading => [label, url] pairs. Every page in the cluster renders it, so each page links to all the others. --}}
<nav aria-label="All pages" class="border-t border-line bg-surface">
    <div class="mx-auto grid max-w-6xl grid-cols-2 gap-x-8 gap-y-10 px-6 py-12 text-[13px] md:grid-cols-4">
        @foreach ($groups as $heading => $links)
            <div>
                <h2 class="text-[13px] font-semibold">{{ $heading }}</h2>
                <ul class="mt-3 space-y-2 text-fg-muted">
                    @foreach ($links as [$label, $url])
                        <li><a href="{{ $url }}" class="hover:text-fg">{{ $label }}</a></li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>
</nav>
