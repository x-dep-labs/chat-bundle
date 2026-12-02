<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

/**
 * Диалога нет: он удалён по сроку хранения или по запросу. Проект начинает новый и сообщает человеку.
 */
final class ConversationNotFound extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Диалог не найден.');
    }
}
