<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

/**
 * Фото нет: не загружалось, удалено или принадлежит другому диалогу. Подробностей нет намеренно:
 * по ответу нельзя узнать, есть ли фото в чужом диалоге.
 */
final class PhotoNotFound extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Фото не найдено.');
    }
}
