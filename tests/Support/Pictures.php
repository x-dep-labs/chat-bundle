<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests\Support;

/**
 * Снимки для тестов, собранные GD на лету: в репозитории нет двоичных файлов.
 */
final class Pictures
{
    public static function jpeg(int $width = 64, int $height = 48): string
    {
        return self::encode(self::striped($width, $height), 'jpeg');
    }

    public static function png(int $width = 40, int $height = 30, bool $transparent = false): string
    {
        $image = self::striped($width, $height);
        if ($transparent) {
            imagesavealpha($image, true);
            imagealphablending($image, false);
            imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        }

        return self::encode($image, 'png');
    }

    public static function webp(int $width = 40, int $height = 30): string
    {
        return self::encode(self::striped($width, $height), 'webp');
    }

    /**
     * JPEG с EXIF: Orientation и координаты съёмки (GPSLatitudeRef = N), как у снимка с телефона.
     * Левая половина красная — по ней видно, куда повернулось фото.
     */
    public static function phoneJpeg(int $orientation, int $width = 60, int $height = 20): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 0, 0, 255));
        imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height - 1, (int) imagecolorallocate($image, 255, 0, 0));
        $jpeg = self::encode($image, 'jpeg');

        // TIFF little-endian: IFD0 с Orientation и ссылкой на GPS IFD, затем GPS IFD с GPSLatitudeRef.
        $ifd0 = pack('v', 2)
            .pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
            .pack('vvVV', 0x8825, 4, 1, 8 + 2 + 2 * 12 + 4)
            .pack('V', 0);
        $gps = pack('v', 1).pack('vvVa4', 0x0001, 2, 2, "N\0\0\0").pack('V', 0);
        $tiff = 'II'.pack('vV', 42, 8).$ifd0.$gps;
        $app1 = "Exif\0\0".$tiff;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', \strlen($app1) + 2).$app1.substr($jpeg, 2);
    }

    /** Заголовок PNG с размерами без самой картинки: проверка размеров до декодирования. */
    public static function hugePngHeader(int $width, int $height): string
    {
        $ihdr = 'IHDR'.pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1A\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));
    }

    /** Цвет пикселя: [r, g, b]. */
    public static function color(string $bytes, int $x, int $y): array
    {
        $image = imagecreatefromstring($bytes);
        \assert($image instanceof \GdImage);
        $rgb = imagecolorat($image, $x, $y);

        return [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
    }

    private static function striped(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        for ($x = 0; $x < $width; $x += 4) {
            imagefilledrectangle($image, $x, 0, min($x + 1, $width - 1), $height - 1, (int) imagecolorallocate($image, 200, 100, 50));
        }

        return $image;
    }

    private static function encode(\GdImage $image, string $type): string
    {
        ob_start();
        match ($type) {
            'jpeg' => imagejpeg($image, null, 90),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 90),
        };

        return (string) ob_get_clean();
    }
}
