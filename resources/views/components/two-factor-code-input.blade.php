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
        class="block w-full rounded-lg shadow-sm text-lg font-mono tracking-[0.4em] text-center {{ $invalid ? 'border-red-300 focus:border-red-600 focus:ring-red-600' : 'border-slate-300 focus:border-purple-700 focus:ring-purple-700' }}">

    <div data-code-boxes class="hidden gap-2 sm:gap-3 {{ $align === 'start' ? 'justify-start' : 'justify-center' }}" role="group"
        aria-label="{{ $length }}-digit code">
        @for ($i = 0; $i < $length; $i++)
            <input type="text" inputmode="numeric" maxlength="1" aria-label="Digit {{ $i + 1 }}" data-code-box
                @if ($i === 0) autocomplete="one-time-code" @else autocomplete="off" @endif
                class="h-14 w-11 rounded-lg border-2 text-center font-mono text-2xl font-semibold text-slate-900 shadow-sm transition-colors focus:ring-2 focus:ring-purple-700/20 sm:w-12 {{ $invalid ? 'border-red-400 bg-red-50' : 'border-slate-300 bg-white focus:border-purple-700' }}">
        @endfor
    </div>
</div>
