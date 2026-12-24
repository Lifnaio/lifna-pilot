@props(['items'])
<ul class="mt-8 grid gap-8 md:grid-cols-3">
    @foreach ($items as $tier)
        <li @class([
            'flex flex-col border-t-2 pt-5',
            'border-accent' => $tier['featured'] ?? false,
            'border-line-strong' => !($tier['featured'] ?? false),
        ])>
            <h3 class="text-[15px] font-semibold">{{ $tier['name'] }}</h3>
            <p class="mt-2 font-mono text-2xl">{{ $tier['price'] }}</p>
            <p class="text-[13px] text-fg-subtle">{{ $tier['per'] }}</p>
            @if ($tier['offer'] ?? null)
                <p class="mt-2 text-sm font-semibold text-fg" data-launch-offer>{{ $tier['offer'] }}</p>
                <p class="text-[13px] text-fg-subtle">{{ $tier['terms'] }}</p>
            @endif
            <ul class="mt-4 flex-1 list-disc space-y-1.5 pl-5 text-sm text-fg-muted">
                @foreach ($tier['list'] as $line)
                    <li>{{ $line }}</li>
                @endforeach
            </ul>
            <x-lifna::button :variant="($tier['featured'] ?? false) ? 'primary' : 'secondary'" :href="$tier['cta'][1]" class="mt-6 self-start">{{ $tier['cta'][0] }}</x-lifna::button>
        </li>
    @endforeach
</ul>
