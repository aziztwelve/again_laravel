<?php

namespace App\Services\Delivery\Pochta;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Клиент API «Отправка» Почты России.
 *
 * Авторизация двумя заголовками: `Authorization: AccessToken <токен>` и
 * `X-User-Authorization: Basic base64(логин:пароль)`. Секреты в логи не пишем:
 * при ошибке в лог попадают только путь, статус и начало ответа.
 */
class PochtaClient
{
    public function __construct(private array $settings)
    {
    }

    public function configured(): bool
    {
        return (bool) ($this->settings['enabled'] ?? false)
            && filled($this->settings['token'] ?? null)
            && filled($this->settings['login'] ?? null)
            && filled($this->settings['password'] ?? null);
    }

    /** @return array{successful: bool, status: int, data: mixed} */
    public function request(string $method, string $path, array $payload = [], array $query = []): array
    {
        if (! $this->configured()) {
            return ['successful' => false, 'status' => 503, 'data' => ['message' => 'Интеграция Почты России не настроена.']];
        }

        $url = rtrim((string) ($this->settings['base_url'] ?? 'https://otpravka-api.pochta.ru'), '/').'/'.ltrim($path, '/');
        $options = $method === 'GET' ? ['query' => $query + $payload] : ['query' => $query, 'json' => $payload];

        try {
            $response = Http::withHeaders($this->headers())->acceptJson()->timeout(15)->connectTimeout(5)->send($method, $url, $options);
        } catch (ConnectionException) {
            Log::warning('Pochta API: нет соединения', ['path' => $path]);

            return ['successful' => false, 'status' => 503, 'data' => ['message' => 'Не удалось подключиться к API Почты России.']];
        }

        if (! $response->successful()) {
            Log::warning('Pochta API: ошибка', ['path' => $path, 'status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);
        }

        return ['successful' => $response->successful(), 'status' => $response->status(), 'data' => $response->json() ?? []];
    }

    /**
     * Файл от API (PDF формы, zip-архив документов). Обычный `request()` ждёт JSON, а здесь нужны сырые байты
     * и таймаут побольше: Почта собирает документы дольше, чем отвечает на расчёт тарифа.
     *
     * @return array{successful: bool, status: int, body: string, content_type: ?string, error: array<string, mixed>}
     */
    public function download(string $path, array $query = []): array
    {
        if (! $this->configured()) {
            return ['successful' => false, 'status' => 503, 'body' => '', 'content_type' => null, 'error' => []];
        }

        $url = rtrim((string) ($this->settings['base_url'] ?? 'https://otpravka-api.pochta.ru'), '/').'/'.ltrim($path, '/');

        try {
            $response = Http::withHeaders($this->headers())->accept('*/*')->timeout(60)->connectTimeout(5)->get($url, $query);
        } catch (ConnectionException) {
            Log::warning('Pochta API: нет соединения при выгрузке файла', ['path' => $path]);

            return ['successful' => false, 'status' => 503, 'body' => '', 'content_type' => null, 'error' => []];
        }

        if (! $response->successful()) {
            Log::warning('Pochta API: ошибка при выгрузке файла', ['path' => $path, 'status' => $response->status()]);
        }

        return [
            'successful' => $response->successful(),
            'status' => $response->status(),
            'body' => $response->successful() ? $response->body() : '',
            'content_type' => $response->header('Content-Type') ?: null,
            // Почта объясняет отказ в JSON: {"code", "sub-code", "desc"} — например, документы партии до электронной Ф103.
            'error' => $response->successful() ? [] : (array) ($response->json() ?? []),
        ];
    }

    private function headers(): array
    {
        return [
            'Authorization' => 'AccessToken '.$this->settings['token'],
            'X-User-Authorization' => 'Basic '.base64_encode($this->settings['login'].':'.$this->settings['password']),
            'Content-Type' => 'application/json;charset=UTF-8',
        ];
    }
}
