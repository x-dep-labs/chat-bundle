<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

/**
 * Приводит фото к одному виду: JPEG не больше max_side по длинной стороне, повёрнутый по EXIF, на белом фоне,
 * без метаданных исходника (EXIF, XMP, ICC — и координат съёмки в них).
 *
 * Сначала дешёвые проверки по байтам и заголовку ({@see inspect()}), потом декодирование ({@see convert()}):
 * между ними PhotoStore проверяет квоты.
 *
 * @internal
 */
final readonly class Normalizer
{
    private const array TYPES = [\IMAGETYPE_JPEG => 'jpeg', \IMAGETYPE_PNG => 'png', \IMAGETYPE_WEBP => 'webp'];

    public function __construct(
        private int $maxUploadBytes,
        private int $maxPixels,
        private int $maxSide,
        private int $jpegQuality,
    ) {
    }

    /**
     * Размер файла, тип по сигнатуре, размеры по заголовку — без декодирования.
     *
     * @return array{type: string, width: int, height: int}
     *
     * @throws PhotoRejected
     */
    public function inspect(string $bytes): array
    {
        if (\strlen($bytes) > $this->maxUploadBytes) {
            throw new PhotoRejected(PhotoRejected::TOO_BIG);
        }
        $type = self::signature($bytes);
        $size = null === $type ? false : @getimagesizefromstring($bytes);
        if (null === $type || false === $size || (self::TYPES[$size[2]] ?? null) !== $type) {
            throw new PhotoRejected(PhotoRejected::NOT_IMAGE);
        }
        [$width, $height] = $size;
        if ($width < 1 || $height < 1) {
            throw new PhotoRejected(PhotoRejected::NOT_IMAGE);
        }
        if ($width * $height > $this->maxPixels) {
            throw new PhotoRejected(PhotoRejected::TOO_MANY_PIXELS);
        }

        return ['type' => $type, 'width' => $width, 'height' => $height];
    }

    /**
     * Декодирует, уменьшает, поворачивает по EXIF, заливает прозрачность белым и кодирует в JPEG.
     *
     * @param array{type: string, width: int, height: int} $header результат inspect()
     *
     * @return array{bytes: string, width: int, height: int}
     *
     * @throws PhotoRejected
     */
    public function convert(string $bytes, array $header): array
    {
        $source = self::quietly(static fn (): \GdImage|false => imagecreatefromstring($bytes));
        if (!$source instanceof \GdImage) {
            throw new PhotoRejected(PhotoRejected::DECODE_FAILED);
        }
        $orientation = 'jpeg' === $header['type'] ? self::orientation($bytes) : 1;

        [$width, $height] = [imagesx($source), imagesy($source)];
        $scale = min(1.0, $this->maxSide / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        // Белый холст: прозрачные места PNG и WebP становятся белыми, а не чёрными.
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        unset($source);

        $canvas = self::oriented($canvas, $orientation);
        $stream = fopen('php://memory', 'w+');
        if (false === $stream || !imagejpeg($canvas, $stream, $this->jpegQuality)) {
            throw new PhotoRejected(PhotoRejected::DECODE_FAILED);
        }
        rewind($stream);
        $jpeg = (string) stream_get_contents($stream);
        fclose($stream);

        return ['bytes' => $jpeg, 'width' => imagesx($canvas), 'height' => imagesy($canvas)];
    }

    private static function signature(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'png',
            \strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && 'WEBP' === substr($bytes, 8, 4) => 'webp',
            default => null,
        };
    }

    /** EXIF Orientation; 1 — если тега нет или EXIF не читается. */
    private static function orientation(string $bytes): int
    {
        $stream = fopen('php://memory', 'w+');
        if (false === $stream) {
            return 1;
        }
        fwrite($stream, $bytes);
        rewind($stream);
        // Предупреждения EXIF не делают фото битым: без тега фото просто не поворачивается.
        set_error_handler(static fn (): bool => true);
        try {
            $exif = exif_read_data($stream);
        } finally {
            restore_error_handler();
        }
        fclose($stream);
        $value = \is_array($exif) ? ($exif['Orientation'] ?? 1) : 1;

        return \is_int($value) && $value >= 1 && $value <= 8 ? $value : 1;
    }

    private static function oriented(\GdImage $image, int $orientation): \GdImage
    {
        if (\in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, \in_array($orientation, [4, 5], true) ? \IMG_FLIP_VERTICAL : \IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 6, 7 => -90,
            8 => 90,
            default => 0,
        };
        if (0 === $angle) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, (int) imagecolorallocate($image, 255, 255, 255));

        return $rotated instanceof \GdImage ? $rotated : $image;
    }

    /**
     * Вызов GD или EXIF, у которого предупреждение — признак битого файла: libjpeg на обрезанном файле
     * предупреждает и всё равно отдаёт картинку. Предупреждение превращается в отказ.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T|false
     */
    private static function quietly(\Closure $call): mixed
    {
        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        });
        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }

        return $warned ? false : $result;
    }
}
