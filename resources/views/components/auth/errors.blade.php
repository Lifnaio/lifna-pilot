@props(['labels' => [], 'title' => null])
{{-- A refused form, as the approved sign-in designs show it: a danger alert at the top of the card naming what to fix,
     each item a link to its field, while every field also keeps its own message. --}}
@if ($errors->any())
    @php
        $items = collect($errors->getMessages())->map(fn ($messages, $field) => ['field' => $field, 'label' => $labels[$field] ?? null, 'message' => $messages[0]]);
        $count = $items->count();
    @endphp
    <x-lifna::alert tone="danger" class="mb-5" :title="$title ?? ($count === 1 ? $items->first()['message'] : 'Fix '.$count.' things to carry on')" data-auth-errors>
        @if ($count > 1)
            <ul class="mt-1 list-disc space-y-0.5 pl-4">
                @foreach ($items as $item)
                    <li>@if ($item['label'])<a href="#{{ $item['field'] }}" class="underline underline-offset-2">{{ $item['label'] }}</a>: @endif{{ $item['message'] }}</li>
                @endforeach
            </ul>
        @elseif ($slot->isNotEmpty())
            {{ $slot }}
        @endif
    </x-lifna::alert>
@endif
