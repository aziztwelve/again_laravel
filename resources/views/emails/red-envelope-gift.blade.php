{{-- Письмо «Красный конверт»: сертификат на следующую покупку. Тело письма; шапку с логотипом и подвал добавляет emails.shell. --}}
@php
    $btn = 'display:inline-block;padding:14px 28px;background:#292725;color:#ffffff;text-decoration:none;font-size:15px;line-height:20px;font-weight:bold;letter-spacing:1px';
@endphp
@if($preheader !== '')
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;color:#ffffff">{{ $preheader }}</div>
@endif

<p style="margin:0 0 20px;font-size:18px;line-height:26px">{{ $intro }}</p>

@if($imageUrl)
    <p style="margin:0 0 20px"><a href="{{ $link }}"><img src="{{ $imageUrl }}" alt="{{ $imageAlt }}" width="552" style="display:block;border:0;width:100%;max-width:552px;height:auto"></a></p>
@endif

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 20px">
    <tr>
        <td align="center" style="padding:18px 16px;border:2px dashed #c8102e;background:#fff6f6">
            <div style="font-size:14px;line-height:20px;color:#7a756e">Промокод</div>
            <div style="font-size:30px;line-height:40px;font-weight:bold;letter-spacing:3px;color:#c8102e">{{ $code }}</div>
            <div style="font-size:15px;line-height:22px;color:#292725">{{ $validity }}</div>
        </td>
    </tr>
</table>

@if($loginHint)
    <p style="margin:0 0 12px"><strong>{{ $loginHint }}</strong></p>
@endif

@foreach($body as $paragraph)
    <p style="margin:0 0 12px">{{ $paragraph }}</p>
@endforeach

@foreach($prize as $paragraph)
    <p style="margin:0 0 12px">{{ $paragraph }}</p>
@endforeach

@if($signoff !== '')
    <p style="margin:12px 0 24px"><strong>{{ $signoff }}</strong></p>
@endif

<p style="margin:0 0 24px"><a href="{{ $link }}" style="{{ $btn }}">{{ $button }}</a></p>

@if($footnoteHtml !== '')
    <p style="margin:0;font-size:12px;line-height:18px;color:#7a756e">{!! $footnoteHtml !!}</p>
@endif
