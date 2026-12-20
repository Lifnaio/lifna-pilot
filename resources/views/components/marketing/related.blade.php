@props(['items'])
{{-- items: [kind, title, text, href]. A numbered list rather than cards, so the links read as a path through the subject. --}}
<ol {{ $attributes->class(['mt-8 grid gap-x-8 md:grid-cols-3']) }}>
    @foreach ($items as $i => [$kind, $title, $text, $href])
        <li class="border-t border-line">
            <a href="{{ $href }}" class="group block py-5">
                <span class="block font-mono text-xs text-fg-subtle">{{ str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) }} · {{ $kind }}</span>
                <span class="mt-1.5 block text-[15px] font-semibold group-hover:underline group-hover:underline-offset-4">{{ $title }}</span>
                <span class="mt-1 block text-sm leading-relaxed text-fg-muted">{{ $text }}</span>
            </a>
        </li>
    @endforeach
</ol>
