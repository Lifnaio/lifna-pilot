{{--
    A drawn stand-in for a screenshot, used only by the demonstration's data. It is a picture of a light web page, so its
    colours stay the same in dark mode, as a real screenshot's would.
--}}
@props(['name'])
@php
    $alt = ['checkout-good' => 'Drawing of the delivery page: Continue to payment is dark and can be pressed', 'checkout-broken' => 'Drawing of the delivery page: Continue to payment is grey and an error sits under the postcode',
        'lot-good' => 'Drawing of the lot page: the bid button is beside the photograph', 'lot-moved' => 'Drawing of the lot page: a larger photograph pushes the bid button below it'][$name] ?? 'Drawing of a page';
@endphp
<svg viewBox="0 0 320 220" role="img" aria-label="{{ $alt }}" {{ $attributes->merge(['class' => 'block h-auto w-full']) }} font-family="ui-sans-serif, system-ui, sans-serif">
    <rect width="320" height="220" fill="#ffffff" /><rect width="320" height="26" fill="#f4f4f5" />
    @if (str_starts_with($name, 'checkout'))
        <text x="14" y="17" font-size="9" font-weight="600" fill="#27272a">Fernhill Pottery</text><text x="306" y="17" font-size="8" text-anchor="end" fill="#71717a">Basket (1)</text>
        <text x="14" y="48" font-size="12" font-weight="600" fill="#18181b">Delivery</text>
        <text x="14" y="64" font-size="7" fill="#52525b">Full name</text><rect x="14" y="68" width="180" height="18" rx="3" fill="#fff" stroke="#a1a1aa" /><text x="20" y="80" font-size="8" fill="#27272a">Test Customer</text>
        <text x="14" y="100" font-size="7" fill="#52525b">Postcode</text><rect x="14" y="104" width="90" height="18" rx="3" fill="#fff" stroke="{{ $name === 'checkout-broken' ? '#b91c1c' : '#a1a1aa' }}" /><text x="20" y="116" font-size="8" fill="#27272a">TE1 1ST</text>
        @if ($name === 'checkout-broken')<text x="14" y="132" font-size="7" fill="#b91c1c">We couldn't check this postcode.</text>@endif
        <text x="14" y="148" font-size="7" fill="#52525b">Delivery</text><rect x="14" y="152" width="180" height="18" rx="3" fill="#fff" stroke="#a1a1aa" /><text x="20" y="164" font-size="8" fill="#27272a">Standard, £3.95</text>
        <rect x="14" y="184" width="124" height="22" rx="3" fill="{{ $name === 'checkout-broken' ? '#e4e4e7' : '#18181b' }}" /><text x="76" y="198" font-size="8.5" font-weight="600" text-anchor="middle" fill="{{ $name === 'checkout-broken' ? '#71717a' : '#ffffff' }}">Continue to payment</text>
        <rect x="212" y="40" width="94" height="84" rx="3" fill="#fafafa" stroke="#e4e4e7" /><text x="220" y="56" font-size="8" font-weight="600" fill="#27272a">Your order</text><text x="220" y="72" font-size="7" fill="#52525b">Stoneware mug</text><text x="298" y="72" font-size="7" text-anchor="end" fill="#52525b">£24.00</text><text x="220" y="112" font-size="8" font-weight="600" fill="#27272a">Total</text><text x="298" y="112" font-size="8" font-weight="600" text-anchor="end" fill="#27272a">£27.95</text>
    @else
        @php($moved = $name === 'lot-moved')
        <text x="14" y="17" font-size="9" font-weight="600" fill="#27272a">Saltmarsh Auctions</text><text x="306" y="17" font-size="8" text-anchor="end" fill="#71717a">Lot 2207</text>
        <rect x="14" y="38" width="{{ $moved ? 292 : 160 }}" height="{{ $moved ? 122 : 150 }}" fill="#e7e5e4" />
        <g transform="translate({{ $moved ? 160 : 94 }} {{ $moved ? 99 : 113 }})"><rect x="-13" y="-50" width="26" height="100" fill="#78716c" /><rect x="-17" y="-54" width="34" height="34" fill="#57534e" /><circle cy="-37" r="12" fill="#fafaf9" /><path d="M0-44v7l5 3" stroke="#292524" fill="none" /><rect x="-7" y="-12" width="14" height="42" fill="#a8a29e" /></g>
        @if ($moved)
            <text x="14" y="177" font-size="10" font-weight="600" fill="#18181b">Longcase clock</text><text x="14" y="190" font-size="7.5" fill="#52525b">Current bid £240</text>
            <rect x="14" y="197" width="292" height="23" rx="3" fill="#18181b" /><text x="160" y="212" font-size="8.5" font-weight="600" text-anchor="middle" fill="#fff">Place bid</text>
        @else
            <text x="188" y="52" font-size="11" font-weight="600" fill="#18181b">Longcase clock</text><text x="188" y="68" font-size="7.5" fill="#52525b">Oak, about 1790</text><text x="188" y="94" font-size="7.5" fill="#52525b">Current bid</text><text x="188" y="110" font-size="14" font-weight="600" fill="#18181b">£240</text>
            <rect x="188" y="124" width="118" height="24" rx="3" fill="#18181b" /><text x="247" y="139" font-size="8.5" font-weight="600" text-anchor="middle" fill="#fff">Place bid</text><text x="188" y="166" font-size="7" fill="#71717a">Ends Friday, 14:00</text>
        @endif
    @endif
</svg>
