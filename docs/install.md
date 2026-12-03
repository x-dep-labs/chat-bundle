# Установка x-dep/chat-bundle

Модуль хранит диалоги ассистента `x-dep/ai-bundle`: сообщения, фото, владельца, срок хранения. Ход диалога (модель, бюджет, осмотр фото) остаётся в ai-bundle; `Chat` — фасад поверх его `Conversation`.

Что модуль гарантирует и чего не обещает — [guarantees.md](guarantees.md).

## Что нужно

- PHP 8.4+ с расширениями `gd` (JPEG, PNG и WebP), `exif`, `mbstring`. Проверка: `php -m` и `php -r 'var_dump(gd_info()["WebP Support"]);'`.
- Symfony 7.4 или 8.1+, Doctrine ORM 3.5+, MySQL 8.
- `x-dep/ai-bundle` ^2.1, настроенный по его `docs/install.md`: ключ, модели, навык.
- Каталог для фото вне корня сайта, доступный PHP на запись.

## 1. Настройка

Срок хранения и каталог фото обязательны: модуль не выбирает их за проект. Поэтому настройку создайте до установки пакета, иначе `cache:clear` в конце `composer require` остановится с ошибкой «The child config "retention_days" under "xdep_chat" must be configured».

```yaml
# config/packages/xdep_chat.yaml
xdep_chat:
    retention_days: 90                                   # обязательно: срок после последней активности диалога
    storage_dir: '%kernel.project_dir%/var/chat-photos'  # обязательно: вне public/
    # messages: true                                     # модуль хранит и сообщения (по умолчанию)
    # photos:
    #     max_upload_bytes: 15728640   # 15 МиБ — предел входного файла
    #     max_pixels: 16000000         # предел по заголовку, до декодирования
    #     max_side: 1568               # длинная сторона хранимого фото
    #     jpeg_quality: 85
    #     per_owner_day: 50            # фото за скользящие сутки на владельца (у гостя — на диалог)
    #     max_total_bytes: 5368709120  # 5 ГиБ на все фото; сверх — отказ quota
```

Если ai-bundle хранил переписку сам (`xdep_ai.conversation_store: doctrine`), сначала прочитайте [переход с хранилища ai-bundle](#переход-с-хранилища-ai-bundle).

## 2. Пакет и бандл

```bash
composer require x-dep/chat-bundle
```

Flex внесёт бандл в `config/bundles.php`. Без Flex добавьте его после ai-bundle:

```php
// config/bundles.php
XDep\AiBundle\XDepAiBundle::class => ['all' => true],
XDep\ChatBundle\XDepChatBundle::class => ['all' => true],
```

При `messages: true` модуль сам становится хранилищем переписки ai-bundle. Ключа `xdep_ai.conversation_store` в настройке проекта быть не должно, даже пустого: иначе сборка остановится с текстом «x-dep/chat-bundle хранит переписку сам (xdep_chat.messages: true): уберите xdep_ai.conversation_store.» Так у проекта одно хранилище.

Активность диалога — создание, запись сообщения, загрузка фото. Диалог без активности дольше `retention_days` удаляется целиком.

## 3. Таблицы и очистка

```bash
php bin/console doctrine:migrations:migrate
```

Миграции создают `xdep_chat_conversation`, `xdep_chat_message`, `xdep_chat_photo`. Очистку запускайте раз в сутки:

```cron
15 3 * * * cd /path/to/project && php bin/console xdep:chat:purge --no-interaction
```

Команда удаляет диалоги старше срока вместе с сообщениями и фото, затем строки и файлы, которые остались без диалога после сбоя (старше суток). Печатает, сколько чего удалила.

## 4. PHP для загрузки фото

Фото с телефона весит 2–8 МБ. Настройки PHP-FPM:

```ini
upload_max_filesize = 16M
post_max_size = 20M
memory_limit = 256M   ; декодирование снимка 16 Мп занимает около 70 МБ
```

`max_upload_bytes` модуля не должен превышать `upload_max_filesize`: иначе PHP отбросит файл раньше и человек не получит понятного текста.

## 5. Контроллеры

Модуль не навязывает маршрутов: адреса, вход и CSRF — у проекта. Ниже готовые файлы для проекта, где человек входит через `symfony/security-bundle` (его ставит ai-bundle). Скопируйте их как есть и поменяйте ключ навыка в `ChatController::SKILL`. Эти файлы берёт проверка установки модуля: она кладёт их в чистый проект и проходит загрузку, показ фото, ход с фото, «Стоп» и вход.

Ограничители частоты — из пакета `symfony/rate-limiter`:

```bash
composer require symfony/rate-limiter
```

```yaml
# config/packages/rate_limiter.yaml
framework:
    rate_limiter:
        # 20 фото в минуту на человека (у гостя — на диалог) и 60 в час на адрес.
        chat_photos_per_owner: { policy: sliding_window, limit: 20, interval: '1 minute' }
        chat_photos_per_ip: { policy: sliding_window, limit: 60, interval: '1 hour' }
```

### Диалог в сессии

Диалог создаётся при первой реплике или загрузке, а не при показе страницы: роботы и случайные заходы не плодят пустых диалогов. Id диалога хранится в серверной сессии и от клиента не принимается: на непредсказуемости id держится доступ к фото.

```php
<?php
// src/Chat/ChatSession.php

declare(strict_types=1);

namespace App\Chat;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use XDep\AiBundle\Turn\Subject;
use XDep\ChatBundle\Chat;

/** Диалог текущего человека. Id живёт только в серверной сессии. */
final class ChatSession
{
    public const string KEY = 'chat_id';

    public function __construct(
        private readonly Chat $chat,
        private readonly RequestStack $requests,
        private readonly Security $security,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {
    }

    /** Текущий диалог, если он есть и не удалён по сроку. */
    public function current(): ?string
    {
        $id = $this->requests->getSession()->get(self::KEY);

        return \is_string($id) && $this->chat->exists($id) ? $id : null;
    }

    /** Текущий диалог или новый. $fresh = true, если прежний удалён и начат новый. */
    public function conversation(?bool &$fresh = null): string
    {
        $session = $this->requests->getSession();
        $id = $this->current();
        $fresh = null === $id && $session->has(self::KEY);
        if (null === $id) {
            $id = $this->chat->start($this->owner());
            $session->set(self::KEY, $id);
        }

        return $id;
    }

    /** Владелец диалогов: по нему работают claim() и «удалить мои данные». */
    public function owner(): ?string
    {
        $user = $this->security->getUser();

        return null === $user ? null : self::ownerOf($user->getUserIdentifier());
    }

    public static function ownerOf(string $userIdentifier): string
    {
        return 'client:'.$userIdentifier;
    }

    /**
     * Собеседник для ai-bundle: по нему считаются пределы человека. Метка уходит провайдеру и в журнал,
     * поэтому это отпечаток, по которому нельзя узнать ни логин, ни адрес.
     */
    public function subject(?string $clientIp): Subject
    {
        $user = $this->security->getUser();
        if (null !== $user) {
            return Subject::person($user->getUserIdentifier(), $this->label('user', $user->getUserIdentifier()));
        }

        return Subject::guest($this->label('guest', (string) $clientIp));
    }

    private function label(string $kind, string $value): string
    {
        return $kind.'-'.substr(hash_hmac('sha256', $kind.':'.$value, $this->secret), 0, 16);
    }
}
```

Если `$fresh` истинно, покажите человеку: «Прежний разговор удалён. Начнём заново.»

### Вход

Гость, который вошёл в кабинет, продолжает тот же диалог, и диалог получает владельца. После этого «удалить мои данные» (`forgetOwner()`) найдёт и его.

```php
<?php
// src/Chat/ChatLoginListener.php

declare(strict_types=1);

namespace App\Chat;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use XDep\ChatBundle\Chat;

#[AsEventListener]
final class ChatLoginListener
{
    public function __construct(private readonly Chat $chat)
    {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        $id = $request->hasSession() ? $request->getSession()->get(ChatSession::KEY) : null;
        if (\is_string($id) && !$this->chat->claim($id, ChatSession::ownerOf($event->getUser()->getUserIdentifier()))) {
            // У диалога уже другой владелец или его нет: начать новый, не смешивая переписку разных людей.
            $request->getSession()->remove(ChatSession::KEY);
        }
    }
}
```

### Поток ответа

`SseListener` реализует `TurnListener` ai-bundle и пишет ход событиями `text/event-stream`. «Стоп» приходит отдельным запросом и ставит флаг в кеше; слушатель читает его не чаще пяти раз в секунду.

```php
<?php
// src/Chat/SseListener.php

declare(strict_types=1);

namespace App\Chat;

use XDep\AiBundle\Tool\Widget;
use XDep\AiBundle\Turn\TurnListener;

final class SseListener implements TurnListener
{
    private float $checked = 0.0;

    /** @param \Closure(): bool $stopped нажал ли человек «Стоп» */
    public function __construct(private readonly \Closure $stopped)
    {
    }

    public function stage(string $code, string $label): void
    {
        $this->send('stage', ['code' => $code, 'label' => $label]);
    }

    public function text(string $chunk): void
    {
        $this->send('delta', ['text' => $chunk]);
    }

    public function widget(string $tool, Widget $widget): void
    {
        // Данные виджета собирает сервис проекта (docs/extending.md ai-bundle); здесь — только имя инструмента.
        $this->send('widget', ['tool' => $tool]);
    }

    public function keepGoing(): bool
    {
        if (microtime(true) - $this->checked >= 0.2) {
            $this->checked = microtime(true);
            if (($this->stopped)()) {
                return false;
            }
        }

        return 0 === connection_aborted();
    }

    /** @param array<string, mixed> $data */
    public function send(string $event, array $data): void
    {
        echo 'event: '.$event."\n".'data: '.json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
        if ('cli' !== \PHP_SAPI) {
            flush();
        }
    }
}
```

### Загрузка, ход, «Стоп» и показ фото

Страница передаёт токен `{{ csrf_token('chat') }}` в заголовке `X-CSRF-Token`. Ход начинает `POST /chat/send` с JSON `{"text": "...", "photos": ["<id>"], "key": "<id хода>"}`; `key` — случайная строка страницы, по ней `POST /chat/stop` с `{"key": "<id хода>"}` останавливает ход.

```php
<?php
// src/Controller/ChatController.php

declare(strict_types=1);

namespace App\Controller;

use App\Chat\ChatSession;
use App\Chat\SseListener;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use XDep\AiBundle\Image\SeenImage;
use XDep\ChatBundle\Chat;
use XDep\ChatBundle\ConversationNotFound;
use XDep\ChatBundle\PhotoNotFound;
use XDep\ChatBundle\PhotoRejected;
use XDep\ChatBundle\PhotoStore;

#[Route('/chat')]
final class ChatController extends AbstractController
{
    /** Ключ навыка из xdep_ai.skills; навыку с фото нужен ключ images. */
    private const string SKILL = 'assistant';
    private const string GONE = 'Прежний разговор удалён. Начнём заново.';

    public function __construct(
        private readonly ChatSession $session,
        private readonly Chat $chat,
        private readonly PhotoStore $photos,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    #[Route('/photos', name: 'chat_photo_upload', methods: ['POST'])]
    public function upload(
        Request $request,
        #[Target('chat_photos_per_owner')] RateLimiterFactoryInterface $ownerLimiter,
        #[Target('chat_photos_per_ip')] RateLimiterFactoryInterface $ipLimiter,
    ): JsonResponse {
        $this->checkCsrf($request);
        $id = $this->session->conversation();
        $owner = $ownerLimiter->create($this->session->owner() ?? 'conversation:'.$id)->consume();
        $ip = $ipLimiter->create((string) $request->getClientIp())->consume();
        if (!$owner->isAccepted() || !$ip->isAccepted()) {
            return new JsonResponse(['error' => 'Слишком много фото подряд. Подождите минуту.'], 429);
        }
        $file = $request->files->get('photo');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return new JsonResponse(['error' => 'Файл не дошёл. Попробуйте ещё раз.'], 422);
        }
        try {
            $photo = $this->photos->accept($id, (string) file_get_contents($file->getPathname()));
        } catch (PhotoRejected $rejected) {
            return new JsonResponse(['error' => $rejected->text()], 422);
        }

        return new JsonResponse(['id' => $photo->id, 'url' => $this->generateUrl('chat_photo', ['photo' => $photo->id])]);
    }

    /** Фото чужого диалога не отдаётся: PhotoNotFound не различает «нет» и «чужое». */
    #[Route('/photos/{photo}', name: 'chat_photo', methods: ['GET'])]
    public function show(string $photo): Response
    {
        $id = $this->session->current();
        try {
            $bytes = null === $id ? throw new PhotoNotFound() : $this->photos->read($id, $photo);
        } catch (PhotoNotFound) {
            throw $this->createNotFoundException();
        }

        return new Response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Route('/send', name: 'chat_send', methods: ['POST'])]
    public function send(Request $request): Response
    {
        $this->checkCsrf($request);
        $payload = $request->toArray();
        $text = trim(\is_string($payload['text'] ?? null) ? $payload['text'] : '');
        $photoIds = array_values(array_unique(array_filter(\is_array($payload['photos'] ?? null) ? $payload['photos'] : [], 'is_string')));
        $key = \is_string($payload['key'] ?? null) ? $payload['key'] : '';
        if ('' === $text && [] === $photoIds) {
            return new JsonResponse(['error' => 'Напишите сообщение или приложите фото.'], 422);
        }
        $fresh = false;
        $id = $this->session->conversation($fresh);
        $subject = $this->session->subject($request->getClientIp());
        // Сессия закрывается до потока: иначе, пока идёт ответ, запрос «Стоп» той же вкладки ждал бы её.
        $request->getSession()->save();

        $response = new StreamedResponse(function () use ($id, $text, $photoIds, $key, $fresh, $subject): void {
            $listener = new SseListener(fn (): bool => '' !== $key && $this->cache->hasItem(self::stopKey($id, $key)));
            if ($fresh) {
                // Фото прежнего диалога удалены вместе с ним: реплика к ним не относится.
                $listener->send('done', ['status' => 'refused', 'text' => self::GONE, 'photos' => []]);

                return;
            }
            try {
                $reply = $this->chat->reply($id, self::SKILL, $text, $photoIds, $subject, $listener);
            } catch (PhotoNotFound) {
                $listener->send('done', ['status' => 'refused', 'text' => 'Фото не найдено. Загрузите его ещё раз.', 'photos' => []]);

                return;
            } catch (ConversationNotFound) {
                $listener->send('done', ['status' => 'refused', 'text' => self::GONE, 'photos' => []]);

                return;
            }
            // Отказ осмотра (image_rejected, image_sensitive и другие) — обычный итог хода: текст для человека в result->text.
            $listener->send('done', [
                'status' => $reply->result->status,
                'reason' => $reply->result->reason,
                'text' => $reply->result->text,
                'photos' => array_map(static fn (SeenImage $image): array => ['id' => $image->id, 'verdict' => $image->verdict], $reply->result->images),
            ]);
        });
        $response->headers->set('Content-Type', 'text/event-stream; charset=utf-8');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    #[Route('/stop', name: 'chat_stop', methods: ['POST'])]
    public function stop(Request $request): Response
    {
        $this->checkCsrf($request);
        $id = $this->session->current();
        $key = $request->toArray()['key'] ?? null;
        if (null !== $id && \is_string($key) && '' !== $key) {
            $flag = $this->cache->getItem(self::stopKey($id, $key));
            $this->cache->save($flag->set(true)->expiresAfter(300));
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function checkCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid('chat', (string) $request->headers->get('X-CSRF-Token'))) {
            // 403, а не приглашение войти: гость тоже пишет в чат.
            throw new AccessDeniedHttpException('Страница устарела. Обновите её.');
        }
    }

    private static function stopKey(string $conversationId, string $key): string
    {
        return 'chat_stop.'.hash('sha256', $conversationId."\n".$key);
    }
}
```

Странице специалиста нужны свои права: она читает фото по id диалога из заявки (`PhotoStore::read($conversationId, $photoId)`), а не из сессии.

### Уменьшение на клиенте

Модуль принимает файлы до 15 МиБ и уменьшает их сам. Уменьшение в браузере ускоряет загрузку по мобильной сети:

```js
async function shrink(file, side = 1568) {
    const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    const scale = Math.min(1, side / Math.max(bitmap.width, bitmap.height));
    const canvas = new OffscreenCanvas(Math.round(bitmap.width * scale), Math.round(bitmap.height * scale));
    const context = canvas.getContext('2d');
    context.fillStyle = '#fff';   // прозрачный PNG не станет чёрным
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    return canvas.convertToBlob({ type: 'image/jpeg', quality: 0.85 });
}
```

Фото HEIC с iPhone браузер при выборе файла обычно отдаёт как JPEG. Если пришёл HEIC, модуль ответит `not_image` с текстом «Это не фотография. Подойдут JPEG, PNG или WebP.»

## 6. Удаление по запросу человека

```php
$chat->forgetOwner('client:42');   // все диалоги человека с сообщениями и фото
$chat->forget($conversationId);    // один диалог
```

## Режим `messages: false`: переписку хранит проект

Проект, у которого переписка живёт в CRM, подключает свой адаптер `ConversationStore` (`docs/conversations.md` ai-bundle), а chat-bundle хранит только диалоги и фото:

```yaml
xdep_ai:
    conversation_store: App\Chat\CrmConversationStore
xdep_chat:
    messages: false
    retention_days: 90
    storage_dir: '%kernel.project_dir%/var/chat-photos'
```

Без `xdep_ai.conversation_store` сборка остановится с текстом «xdep_chat.messages: false: укажите своё хранилище в xdep_ai.conversation_store.»

В этом режиме:
- `Chat::messages()` и `acceptedPhotos()` читают переписку из хранилища проекта;
- `forget()`, `forgetOwner()` и очистка удаляют диалоги и фото, а сообщения в CRM удаляет проект по своим правилам;
- диалог нужно создавать через `Chat::start()`: строгие методы `Chat` и `PhotoStore` не знают диалогов, которых нет в `xdep_chat_conversation`.

## Переход с хранилища ai-bundle

Проект, у которого стоит `xdep_ai.conversation_store: doctrine` (переписка в `xdep_ai_message`), переходит так:

1. Поставьте пакет и задайте `xdep_chat`, как выше.
2. Уберите ключ `conversation_store` из `xdep_ai`.
3. Выкатите и примените миграции до приёма трафика. Миграция переноса копирует `xdep_ai_message` в таблицы модуля, если таблица модуля пуста. Исходная таблица не меняется.
4. Сразу после выкатки запустите `php bin/console xdep:chat:import-ai-messages`: команда перенесёт сообщения, которые старый код записал в момент выкатки. Повторный запуск переносит только недостающее; код 1 — у каких-то диалогов перенесено не всё (их id в выводе).
5. Перенесённые диалоги получают владельца, только когда проект назначит его через `claim()` по своим связям. Диалоги старше `retention_days` удалит первая же очистка: это и есть срок хранения.

Id перенесённых диалогов задавал проект, и они могут быть предсказуемыми. Новые диалоги создавайте только через `start()`.

Таблицу `xdep_ai_message` удалите сами, когда убедитесь, что перенос полный: ai-bundle уберёт её в 3.0.

## Проверка

```bash
php bin/console lint:container
php bin/console debug:config xdep_chat
php bin/console doctrine:migrations:status
```

После первой загрузки фото в `storage_dir` появляется каталог с именем из 64 шестнадцатеричных знаков, права `drwx------`, внутри файл `<uuid>.jpg` с правами `-rw-------`.

Для пробного запуска `php bin/console xdep:chat:purge` используйте отдельную копию базы и `storage_dir`. Команда удаляет просроченные диалоги и оставшиеся без связей данные и файлы.
