@props(['url'])
<tr>
    <td class="header">
        <a href="{{ $url }}" class="header-link" target="_blank" rel="noopener">
            {{-- PNG at an absolute URL: Gmail and Outlook drop inline SVG and data: URIs. --}}
            <img src="{{ asset('images/pilot-icon-192.png') }}" class="brand-mark" width="34" height="34" alt="">
            <span class="brand-wordmark">Lifna <span class="brand-accent">Pilot</span></span>
        </a>
    </td>
</tr>
