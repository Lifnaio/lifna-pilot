{{-- Escaped first, then this installation's own addresses become links, so the email can be acted on without copying. --}}
@php
    $html = preg_replace_callback('~'.preg_quote(e(url('/')), '~').'(?:&amp;|[^\s&()\[\]<>])*~', fn ($link) => '<a href="'.$link[0].'" class="text-accent-fg underline underline-offset-2 [overflow-wrap:anywhere]" data-no-prefetch>'.$link[0].'</a>', e($text));
@endphp
<div class="mt-3 whitespace-pre-wrap text-sm text-fg [overflow-wrap:anywhere]">{!! $html !!}</div>
