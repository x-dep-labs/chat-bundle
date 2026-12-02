<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Провайдер модели для тестов: на осмотр (запрос с response_format) отвечает наблюдениями из очереди,
 * на ход — готовым текстом. Запоминает тела запросов.
 */
final class Provider
{
    public const string ANSWER = 'Вижу фото, спасибо.';

    /** @var list<array<string, mixed>> */
    public array $looks = [];
    /** @var list<array<string, mixed>> */
    public array $chats = [];
    /** @var list<list<array<string, mixed>>> */
    public array $observations = [];

    /** @param array<string, mixed> $options */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        $body = json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR);
        if (isset($body['response_format'])) {
            $this->looks[] = $body;
            $observations = array_shift($this->observations) ?? throw new \LogicException('Ответа осмотра не задано.');
            $reply = Sse::of((string) json_encode(['images' => $observations], \JSON_UNESCAPED_UNICODE), 7);
        } else {
            $this->chats[] = $body;
            $reply = Sse::of(self::ANSWER);
        }

        return new MockResponse(str_split($reply, 23), ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream']]);
    }

    /** @return array<string, bool|int|string> */
    public static function seen(string $kind = 'object', bool $sensitive = false): array
    {
        return ['kind' => $kind, 'items' => 1, 'xdep_sensitive' => $sensitive];
    }
}
