<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\RedEnvelopeGift;
use App\Models\RedEnvelopeIssue;
use App\Services\RedEnvelope\RedEnvelopeMailBuilder;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

/**
 * Предпросмотр письма «Красный конверт» без выдачи подарка: пишет HTML в файл и, если указан адрес, отправляет
 * тестовое письмо. Ничего не сохраняет в базе и никого не привязывает к промокоду.
 *
 * Пример: php artisan red-envelope:preview КРАСНЫЙ500 --name=Анна --html=/tmp/letter.html --to=me@example.com
 */
class PreviewRedEnvelopeMailCommand extends Command
{
    protected $signature = 'red-envelope:preview {code : код промокода подарка, например RED1500}
        {--name= : имя в обращении (пусто — письмо без имени)}
        {--guest : письмо клиенту без входа в ЛК (с подсказкой про вход)}
        {--html= : сохранить HTML письма в этот файл}
        {--to= : отправить тестовое письмо на этот адрес}';

    protected $description = 'Предпросмотр и тестовая отправка письма «Красный конверт»';

    public function handle(RedEnvelopeMailBuilder $builder): int
    {
        $gift = RedEnvelopeGift::query()
            ->whereHas('promoCode', fn ($query) => $query->where('code', $this->argument('code')))
            ->with(['envelope', 'promoCode'])
            ->first();
        if (! $gift) {
            $this->error('Подарок с таким кодом в конвертах не найден.');

            return self::FAILURE;
        }

        $issue = new RedEnvelopeIssue(['red_envelope_id' => $gift->red_envelope_id, 'red_envelope_gift_id' => $gift->id]);
        $issue->setRelation('envelope', $gift->envelope);
        $issue->setRelation('gift', $gift);
        $issue->setRelation('order', null);
        $issue->setRelation('client', new Client(['verified_at' => $this->option('guest') ? null : now()]));

        $content = $builder->build($issue, (string) $this->option('name'));
        $this->info('Тема: '.$content['subject']);
        $this->line($content['message']);

        if ($path = $this->option('html')) {
            file_put_contents($path, $content['html']);
            $this->info("HTML сохранён: {$path}");
        }

        if ($to = $this->option('to')) {
            Mail::html($content['html'], fn (Message $message) => $message->to($to)->subject('[ТЕСТ] '.$content['subject']));
            $this->info("Тестовое письмо отправлено на {$to}");
        }

        return self::SUCCESS;
    }
}
