@php
    $bags = collect(isset($errors) ? $errors->getBags() : []);
    $fields = $bags->flatMap(fn ($bag) => $bag->keys())->unique()->values();
    $messages = $bags->flatMap(fn ($bag) => $bag->all())->unique()->values();
@endphp
@if ($fields->isNotEmpty())
    {{-- Read by resources/js/form-errors.js to bring the first error into view after a failed save. --}}
    <script type="application/json" id="form-errors">@json(['fields' => $fields, 'messages' => $messages])</script>
@endif
