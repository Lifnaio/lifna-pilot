{{-- Stand-in for lifna-ui's code-input (Lifnaio/lifna-ui#13), copied unchanged. Use <x-lifna::code-input> and delete this file once a lifna-ui release includes it. --}}
@props(['id' => 'code', 'name' => 'code', 'length' => 6, 'error' => null, 'invalid' => false])
{{-- One field for a one-time code. One input, not a box per digit, so paste, autofill from a password manager or a
     text message, and screen readers all work; spaced monospaced digits make it read like boxes. --}}
<x-lifna::input :id="$id" :name="$name" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" :maxlength="$length" :error="$error" :invalid="$invalid"
    placeholder="{{ str_repeat('·', $length) }}"
    {{ $attributes->class(['!h-12 text-center font-mono !text-xl tracking-[0.5em] placeholder:tracking-[0.5em]']) }} data-lifna-code-input />
