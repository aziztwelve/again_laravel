<?php

namespace App\Enums;

/** Каналы трафика с названиями из раздела InSales «Источники посещений». */
enum TrafficChannel: string
{
    case DIRECT = 'direct';
    case SOCIAL = 'social';
    case ORGANIC = 'organic';
    case ADS = 'adv';
    case REDIRECT = 'redirect';
    case EMAIL = 'email';
    case MESSENGER = 'messenger';
    case AI = 'ai';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::DIRECT => 'Прямой трафик',
            self::SOCIAL => 'Социальные сети',
            self::ORGANIC => 'Органический поиск (SEO)',
            self::ADS => 'Реклама',
            self::REDIRECT => 'Переходы с сайтов',
            self::EMAIL => 'E-mail рассылка',
            self::MESSENGER => 'Мессенджеры',
            self::AI => 'AI / автоопределение',
            self::OTHER => 'Прочее',
        };
    }

    public static function fromLabel(string $label): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->label() === trim($label)) {
                return $case;
            }
        }

        return null;
    }
}
