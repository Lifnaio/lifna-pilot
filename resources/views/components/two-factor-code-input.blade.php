@props([
    'name' => 'code',
    'id' => null,
    'length' => 6,
    'autofocus' => false,
    'align' => 'center',
    'invalid' => false,
])

<div data-code-input data-code-length="{{ $length }}">
    {{-- Plain field for browsers without JavaScript; the bundled script swaps in the boxes. --}}
    <input id="{{ $id ?? $name }}" name="{{ $name }}" type="text" inputmode="numeric" pattern="[0-9 ]*" maxlength="{{ $length + 1 }}"
        autocomplete="one-time-code" required @if ($autofocus) autofocus @endif data-code-value @if ($invalid) aria-invalid="true" @endif
        class="block w-full rounded-control shadow-surface text-lg font-mono tracking-[0.4em] text-center {{ $invalid ? 'border-danger-line focus:border-danger focus:ring-danger' : 'border-line-control focus:border-accent focus:ring-accent' }}">

    <div data-code-boxes class="hidden gap-2 sm:gap-3 {{ $align === 'start' ? 'justify-start' : 'justify-center' }}" role="group"
        aria-label="{{ $length }}-digit code">
        @for ($i = 0; $i < $length; $i++)
            <input type="text" inputmode="numeric" maxlength="1" aria-label="Digit {{ $i + 1 }}" data-code-box
                @if ($i === 0) autocomplete="one-time-code" @else autocomplete="off" @endif
                class="h-14 w-11 rounded-control border-2 text-center font-mono text-2xl font-semibold text-fg shadow-surface transition-colors focus:ring-2 focus:ring-accent/20 sm:w-12 {{ $invalid ? 'border-danger bg-danger-soft' : 'border-line-control bg-surface focus:border-accent' }}">
        @endfor
    </div>
</div>
