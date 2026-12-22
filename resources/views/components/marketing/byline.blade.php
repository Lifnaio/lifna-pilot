@props(['author', 'role', 'checked', 'href' => null, 'updated' => null])
@php
    // A named author and a visible check date: readers and search engines both weigh who stands behind a claim and how fresh it is.
    $date = fn(string $d) => \Illuminate\Support\Carbon::parse($d);
@endphp
<p {{ $attributes->class(['flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-fg-subtle']) }}>
    <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-subtle text-[11px] font-semibold text-fg-muted"
        aria-hidden="true">{{ mb_substr($author, 0, 1) }}</span>
    <span>By
        @if ($href)
            <a href="{{ $href }}" class="text-fg-muted underline decoration-line-strong underline-offset-4 hover:decoration-fg">{{ $author }}</a>,
        @else
            <span class="text-fg-muted">{{ $author }}</span>,
        @endif
        {{ $role }}
    </span>
    <span aria-hidden="true">·</span>
    <span>Checked <time datetime="{{ $date($checked)->toDateString() }}">{{ $date($checked)->format('j M Y') }}</time></span>
    @if ($updated)
        <span aria-hidden="true">·</span>
        <span>Updated <time datetime="{{ $date($updated)->toDateString() }}">{{ $date($updated)->format('j M Y') }}</time></span>
    @endif
</p>
