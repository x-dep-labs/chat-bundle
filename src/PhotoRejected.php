<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

/**
 * Фото не принято. {@see $reason} — для кода проекта, {@see text()} — для человека.
 */
final class PhotoRejected extends \RuntimeException
{
    public const string TOO_BIG = 'too_big';
    public const string NOT_IMAGE = 'not_image';
    public const string TOO_MANY_PIXELS = 'too_many_pixels';
    public const string QUOTA = 'quota';
    public const string DECODE_FAILED = 'decode_failed';

    private const array TEXTS = [
        self::TOO_BIG => 'Файл слишком большой. Отправьте, пожалуйста, фото поменьше.',
        self::NOT_IMAGE => 'Это не фотография. Подойдут JPEG, PNG или WebP.',
        self::TOO_MANY_PIXELS => 'У снимка слишком большое разрешение. Уменьшите его, пожалуйста.',
        self::QUOTA => 'Сейчас нельзя загрузить больше фото. Попробуйте позже.',
        self::DECODE_FAILED => 'Не удалось открыть фото. Попробуйте другое.',
    ];

    public function __construct(public readonly string $reason)
    {
        if (!isset(self::TEXTS[$reason])) {
            throw new \InvalidArgumentException(\sprintf('Неизвестная причина отказа «%s».', $reason));
        }
        parent::__construct('Фото не принято: '.$reason);
    }

    /** Что сказать человеку: что не так и что сделать. */
    public function text(): string
    {
        return self::TEXTS[$this->reason];
    }
}
