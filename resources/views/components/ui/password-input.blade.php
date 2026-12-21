{{-- Stand-in for lifna-ui's password-input (Lifnaio/lifna-ui#13), copied unchanged. Use <x-lifna::password-input> and delete this file once a lifna-ui release includes it. --}}
@props(['id', 'name' => null, 'autocomplete' => 'current-password', 'hint' => null, 'error' => null, 'invalid' => false])
{{-- A password field with a Show button inside it, built on input. The button names itself (its hidden text says
     "password", aria-pressed says whether it is shown), never submits, and the behaviours script swaps the type.
     Without JavaScript the button does nothing and the field stays a plain password field. --}}
<div class="relative" data-lifna-password>
    <x-lifna::input :id="$id" :name="$name ?? $id" type="password" :autocomplete="$autocomplete" :hint="$hint" :error="$error" :invalid="$invalid"
        {{ $attributes->class(['pr-16']) }} />
    <button type="button" data-lifna-password-toggle aria-controls="{{ $id }}" aria-pressed="false"
        class="absolute right-1 top-1 inline-flex h-8 items-center rounded-[5px] px-2 text-xs font-medium text-fg-muted hover:bg-subtle hover:text-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent sm:top-0.5 sm:h-7"><span data-lifna-password-word>Show</span><span class="sr-only"> password</span></button>
</div>
<x-lifna::behaviours />
