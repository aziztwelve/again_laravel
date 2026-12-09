{{-- Письмо «Доплата по заказу». Тело письма; шапку с логотипом и подвал добавляет emails.shell. --}}
@php
    $btn = 'display:inline-block;padding:14px 28px;background:#292725;color:#ffffff;text-decoration:none;font-size:15px;line-height:20px;font-weight:bold';
    $support = \App\Support\EmailBranding::SUPPORT_EMAIL;
@endphp
<h1 style="margin:0 0 16px;font-size:24px;line-height:32px;font-weight:bold;color:#292725">Нужна доплата по заказу</h1>

<p style="margin:0 0 12px">{{ $greeting }}</p>
<p style="margin:0 0 12px">По заказу №{{ $orderNumber }} нужна доплата {{ $money }}: сумма заказа теперь {{ $total }}.</p>
@if($reason)
    <p style="margin:0 0 12px">Что изменилось: {{ $reason }}</p>
@endif
<p style="margin:0 0 24px">Оплатить остаток можно на странице заказа тем же способом, которым вы платили раньше.</p>

@if($orderUrl)
    <p style="margin:0 0 28px"><a href="{{ $orderUrl }}" style="{{ $btn }}">Оплатить доплату</a></p>
@endif

<p style="margin:0 0 4px;font-size:18px;line-height:26px;font-weight:bold">Есть вопросы?</p>
<p style="margin:0 0 24px">Напишите нам: <a href="mailto:{{ $support }}" style="color:#292725;text-decoration:underline">{{ $support }}</a></p>

<p style="margin:0">С заботой о вас,<br><strong>Команда AGAIN</strong></p>
