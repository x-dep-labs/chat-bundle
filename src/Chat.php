<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

use Psr\Log\LoggerInterface;
use XDep\AiBundle\Conversation\Conversation;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\Message;
use XDep\AiBundle\Conversation\Reply;
use XDep\AiBundle\Image\SeenImage;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnListener;

/**
 * Диалоги проекта: создание, владелец, ход с фото, переписка, удаление по сроку и по запросу.
 *
 * Строгий вход: диалог должен существовать, иначе ConversationNotFound. Сессия с id удалённого диалога
 * не воскрешает его молча: проект начинает новый диалог и говорит об этом человеку.
 */
final readonly class Chat
{
    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        private Conversations $conversations,
        private Conversation $conversation,
        private ConversationStore $store,
        private PhotoStore $photos,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Новый диалог. Id — случайный UUID v4: храните его в серверной сессии, от клиента не принимайте.
     *
     * @param string|null $owner кто владеет диалогом в терминах проекта («client:42»); null — гость
     */
    public function start(?string $owner = null): string
    {
        return $this->conversations->create(self::owner($owner));
    }

    /** Гость вошёл: его диалог получает владельца. false — у диалога уже другой владелец или диалога нет. */
    public function claim(string $conversationId, string $owner): bool
    {
        return $this->conversations->claim($conversationId, (string) self::owner($owner));
    }

    public function exists(string $conversationId): bool
    {
        return $this->conversations->exists($conversationId);
    }

    /**
     * Ход диалога с фото, принятыми через PhotoStore::accept(). Фото, на котором осмотр увидел документ
     * или банковскую карту, удаляется сразу.
     *
     * @param list<string> $photoIds не больше 10, без повторов
     *
     * @throws ConversationNotFound
     * @throws PhotoNotFound
     */
    public function reply(string $conversationId, string $skillKey, string $userText, array $photoIds = [],
        ?Subject $subject = null, ?TurnListener $listener = null, ?string $requestedTool = null): Reply
    {
        if (!$this->exists($conversationId)) {
            throw new ConversationNotFound();
        }
        $images = $this->photos->images($conversationId, $photoIds);
        $reply = $this->conversation->reply($conversationId, $skillKey, $userText, $subject, $listener, $requestedTool, $images);
        foreach ($reply->result->images as $image) {
            if (SeenImage::SENSITIVE !== $image->verdict) {
                continue;
            }
            try {
                $this->photos->delete($conversationId, $image->id);
            } catch (\Throwable $error) {
                $this->logger?->error('Фото с документом не удалилось: {class} в {file}:{line}. Файл уберёт xdep:chat:purge.', [
                    'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
                ]);
            }
        }

        return $reply;
    }

    /**
     * Реплика сотрудника в диалоге. Модель увидит её в следующем ходе.
     *
     * @throws ConversationNotFound
     * @throws \RuntimeException    хранилище не приняло сообщение
     */
    public function staffSaid(string $conversationId, string $text, string $who = 'Сотрудник'): void
    {
        if (!$this->exists($conversationId)) {
            throw new ConversationNotFound();
        }
        if (!$this->conversation->staffSaid($conversationId, $text, $who)) {
            throw new \RuntimeException('Хранилище переписки не приняло сообщение.');
        }
    }

    /**
     * Вся переписка диалога — для людей и для передачи в CRM. При xdep_chat.messages: false читается из хранилища проекта.
     *
     * @return list<Message>
     */
    public function messages(string $conversationId): array
    {
        return $this->store->load($conversationId);
    }

    /**
     * Id фото, которые осмотр принял в ходах диалога и которые ещё хранятся, без повторов, по порядку.
     *
     * @return list<string>
     */
    public function acceptedPhotos(string $conversationId): array
    {
        $ids = [];
        foreach ($this->messages($conversationId) as $message) {
            foreach ($message->images() as $image) {
                if ($image->accepted() && !\in_array($image->id, $ids, true)) {
                    $ids[] = $image->id;
                }
            }
        }

        return $this->photos->stored($conversationId, $ids);
    }

    /** @return list<ConversationInfo> от новых к старым */
    public function conversationsOf(string $owner): array
    {
        return $this->conversations->ofOwner($owner);
    }

    /**
     * Удаляет диалог со всеми сообщениями и фото. При xdep_chat.messages: false сообщения в хранилище проекта
     * удаляет проект.
     */
    public function forget(string $conversationId): bool
    {
        return 1 === $this->conversations->delete([$conversationId]);
    }

    /** Удаляет все диалоги владельца (запрос человека на удаление данных). Возвращает число диалогов. */
    public function forgetOwner(string $owner): int
    {
        return $this->conversations->delete(array_map(static fn (ConversationInfo $c): string => $c->id, $this->conversations->ofOwner($owner)));
    }

    private static function owner(?string $owner): ?string
    {
        if (null !== $owner && ('' === $owner || mb_strlen($owner) > Conversations::MAX_ID)) {
            throw new \InvalidArgumentException('Владелец диалога — от 1 до 191 знака или null.');
        }

        return $owner;
    }
}
