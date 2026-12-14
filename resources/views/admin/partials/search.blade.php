<form method="GET" class="flex items-end gap-2 px-5 pb-4">
    <div class="w-full max-w-xs">
        <x-lifna::label for="search" class="sr-only">{{ $label }}</x-lifna::label>
        <x-lifna::input id="search" name="search" type="search" :value="$search" :placeholder="$label" maxlength="100" />
    </div>
    <x-lifna::button size="sm" variant="secondary" icon="lucide:search">Search</x-lifna::button>
</form>
