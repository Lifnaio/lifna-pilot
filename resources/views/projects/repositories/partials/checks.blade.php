{{-- What the file check found. Needs $items (checks from the health report), $repository, $project and $canCreateTask. --}}
<ul class="divide-y divide-line">
    @foreach ($items as $check)
        @php($suggestion = \App\Services\Repositories\RepositoryHealthScanner::suggestion($check['key']))
        @continue(! $suggestion)
        <li class="flex flex-wrap items-start gap-x-3 gap-y-1 py-3">
            <iconify-icon icon="{{ $check['status'] === 'risk' ? 'lucide:shield-alert' : 'lucide:circle-dashed' }}" @class(['mt-0.5 text-lg', 'text-danger-fg' => $check['status'] === 'risk', 'text-fg-subtle' => $check['status'] !== 'risk'])></iconify-icon>
            <div class="min-w-0 flex-1 basis-[calc(100%-3rem)] sm:basis-0">
                <p class="text-sm font-medium text-fg">{{ $check['status'] === 'risk' ? 'A .env file is committed' : 'Missing: '.$suggestion['label'] }}</p>
                <p class="text-sm text-fg-muted">{{ $suggestion['why'] }}</p>
            </div>
            @if ($canCreateTask)
                <form method="POST" action="{{ route('projects.repositories.suggestions.task', [$project, $repository, $check['key']]) }}" class="max-sm:pl-5">
                    @csrf
                    <x-lifna::button size="sm" variant="ghost" icon="lucide:sparkles">Create task</x-lifna::button>
                </form>
            @endif
        </li>
    @endforeach
</ul>
