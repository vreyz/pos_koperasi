{{-- Kop surat PDF, sama dengan Components/Cooperative/Letterhead.jsx. Tabel karena pembuat PDF tidak mengenal flex. --}}
@php
    $logos = $store['logos'] ?? [];
    $height = $logoHeight ?? 56;
    $side = 'width:15%; vertical-align:middle; text-align:center; border:0; background:#fff; padding:0 0 6px 0;';
    $contact = implode(' · ', array_filter([$store['phone'] ? 'Telp. '.$store['phone'] : '', $store['email'], $store['website']]));
@endphp
<table style="width:100%; table-layout:fixed; border-collapse:collapse; margin:0; color:#000;">
    <tr>
        @if ($logos)<td style="{{ $side }}"><img src="{{ $logos[0] }}" alt="" style="height:{{ $height }}px; width:auto;"></td>@endif
        <td style="width:{{ $logos ? '70%' : '100%' }}; text-align:center; vertical-align:middle; border:0; background:#fff; padding:0 0 6px 0;">
            <div style="font-size:{{ $nameSize ?? 19 }}px; font-weight:bold; line-height:1.2;">{{ mb_strtoupper($store['name']) }}</div>
            @if ($store['address'])<div style="font-size:11px; line-height:1.3; margin-top:2px;">{{ $store['address'] }}</div>@endif
            @if ($contact)<div style="font-size:11px; line-height:1.3;">{{ $contact }}</div>@endif
        </td>
        @if ($logos)<td style="{{ $side }}">@isset($logos[1])<img src="{{ $logos[1] }}" alt="" style="height:{{ $height }}px; width:auto;">@endisset</td>@endif
    </tr>
</table>
<div style="border-top:2px solid #000; border-bottom:0.5px solid #000; height:1.5px; margin-bottom:10px;"></div>
