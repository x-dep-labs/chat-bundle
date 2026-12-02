<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests\Support;

use XDep\AiBundle\Image\AsImageInspector;
use XDep\AiBundle\Image\ImageInspector;
use XDep\AiBundle\Image\ImageVerdict;

/**
 * Осмотр для тестов: принимает фото с предметом, остальное отклоняет.
 */
#[AsImageInspector(
    key: 'item',
    instructions: 'Определи, есть ли на фото предмет.',
    schema: [
        'kind' => ['type' => 'string', 'enum' => ['object', 'nothing']],
        'items' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10],
    ],
)]
final class ItemInspector implements ImageInspector
{
    public function verdict(array $observation): ImageVerdict
    {
        return 'nothing' === $observation['kind']
            ? ImageVerdict::reject('На фото не видно предмета.')
            : ImageVerdict::accept('предмет');
    }
}
