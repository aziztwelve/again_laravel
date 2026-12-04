{{-- Письмо «Возврат по заказу». Тело письма; шапку с логотипом и подвал добавляет emails.shell. --}}
@php
    $btn = 'display:inline-block;padding:14px 28px;background:#292725;color:#ffffff;text-decoration:none;font-size:15px;line-height:20px;font-weight:bold';
    $support = \App\Support\EmailBranding::SUPPORT_EMAIL;
@endphp
<h1 style="margin:0 0 16px;font-size:24px;line-height:32px;font-weight:bold;color:#292725">Мы оформили возврат</h1>

<p style="margin:0 0 12px">{{ $greeting }}</p>
<p style="margin:0 0 12px">Мы оформили возврат {{ $money }} по заказу №{{ $orderNumber }}.</p>
<p style="margin:0 0 24px">Деньги придут на ту же карту или счёт, с которых была оплата. Срок зачисления зависит от вашего банка.</p>

@if($orderUrl)
    <p style="margin:0 0 28px"><a href="{{ $orderUrl }}" style="{{ $btn }}">Посмотреть заказ</a></p>
@endif

<p style="margin:0 0 4px;font-size:18px;line-height:26px;font-weight:bold">Есть вопросы?</p>
<p style="margin:0 0 24px">Напишите нам: <a href="mailto:{{ $support }}" style="color:#292725;text-decoration:underline">{{ $support }}</a></p>

<p style="margin:0">С заботой о вас,<br><strong>Команда AGAIN</strong></p>
