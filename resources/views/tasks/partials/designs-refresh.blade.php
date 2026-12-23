@include('tasks.partials.designs')
{{-- Read out when it arrives, unlike the same notice already on a page as it loads. --}}
@include('tasks.partials.design-changed', ['fresh' => true])
