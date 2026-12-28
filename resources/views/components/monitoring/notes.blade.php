@props(['capabilities'])
@if ($notes = array_filter($capabilities, fn ($capability) => isset($capability['note'])))
    <section aria-labelledby="limits">
        <h2 id="limits" class="mb-2 text-sm font-semibold text-fg">What these checks can't tell you</h2>
        <dl class="max-w-3xl space-y-2 text-sm">@foreach ($notes as $capability)<div><dt class="inline font-medium text-fg">{{ $capability['label'] }}:</dt> <dd class="inline text-fg-muted">{{ $capability['note'] }}</dd></div>@endforeach</dl>
    </section>
@endif
