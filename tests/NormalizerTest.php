<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use XDep\ChatBundle\Normalizer;
use XDep\ChatBundle\PhotoRejected;
use XDep\ChatBundle\Tests\Support\Pictures;

final class NormalizerTest extends TestCase
{
    private Normalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new Normalizer(200_000, 1_000_000, 100, 85);
    }

    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        yield 'JPEG' => [Pictures::jpeg()];
        yield 'PNG' => [Pictures::png()];
        yield 'WebP' => [Pictures::webp()];
    }

    #[DataProvider('formats')]
    public function testEveryFormatBecomesJpeg(string $bytes): void
    {
        $photo = $this->normalize($bytes);

        self::assertStringStartsWith("\xFF\xD8\xFF", $photo['bytes']);
        self::assertSame(\IMAGETYPE_JPEG, getimagesizefromstring($photo['bytes'])[2] ?? null);
    }

    public function testLongSideIsReducedKeepingProportions(): void
    {
        $photo = $this->normalize(Pictures::jpeg(400, 200));

        self::assertSame([100, 50], [$photo['width'], $photo['height']]);
    }

    public function testSmallPhotoIsNotEnlarged(): void
    {
        $photo = $this->normalize(Pictures::jpeg(64, 48));

        self::assertSame([64, 48], [$photo['width'], $photo['height']]);
    }

    public function testPhoneMetadataIsDroppedAndOrientationApplied(): void
    {
        $source = Pictures::phoneJpeg(6);
        self::assertSame(6, @exif_read_data('data://image/jpeg;base64,'.base64_encode($source))['Orientation'] ?? null, 'Снимок для теста собран с EXIF.');

        $photo = $this->normalize($source);

        self::assertStringNotContainsString('Exif', $photo['bytes']);
        self::assertStringNotContainsString("N\0\0\0", substr($photo['bytes'], 0, 200));
        // Orientation 6: снимок поворачивается по часовой стрелке, красная левая половина становится верхней.
        self::assertSame([20, 60], [$photo['width'], $photo['height']]);
        self::assertGreaterThan(200, Pictures::color($photo['bytes'], 10, 5)[0]);
        self::assertLessThan(60, Pictures::color($photo['bytes'], 10, 55)[0]);
    }

    public function testTransparencyBecomesWhite(): void
    {
        $photo = $this->normalize(Pictures::png(transparent: true));

        self::assertSame([255, 255, 255], array_map(static fn (int $c): int => min(255, $c + 2), Pictures::color($photo['bytes'], 5, 5)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejected(): iterable
    {
        yield 'больше предела' => [str_repeat("\xFF\xD8\xFF", 70_000), PhotoRejected::TOO_BIG];
        yield 'текст' => ['просто текст', PhotoRejected::NOT_IMAGE];
        yield 'код под видом JPEG' => ["\xFF\xD8\xFF<?php echo 1;", PhotoRejected::NOT_IMAGE];
        yield 'HEIC' => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic", PhotoRejected::NOT_IMAGE];
        yield 'GIF' => ["GIF89a\x01\x00\x01\x00\x00\x00\x00;", PhotoRejected::NOT_IMAGE];
        yield 'PNG по заголовку 10000×10000' => [Pictures::hugePngHeader(10_000, 10_000), PhotoRejected::TOO_MANY_PIXELS];
        yield 'обрезанный JPEG' => [substr(Pictures::jpeg(64, 48), 0, 400), PhotoRejected::DECODE_FAILED];
    }

    #[DataProvider('rejected')]
    public function testBadFileIsRejectedWithItsReason(string $bytes, string $reason): void
    {
        try {
            $this->normalize($bytes);
            self::fail('Файл принят.');
        } catch (PhotoRejected $rejected) {
            self::assertSame($reason, $rejected->reason);
            self::assertNotSame('', $rejected->text());
        }
    }

    public function testHugeHeaderIsRefusedWithoutDecoding(): void
    {
        $normalizer = new Normalizer(15 * 1024 * 1024, 16_000_000, 1568, 85);
        $header = Pictures::hugePngHeader(10_000, 10_000);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            $normalizer->inspect($header);
            self::fail('Заголовок принят.');
        } catch (PhotoRejected $rejected) {
            self::assertSame(PhotoRejected::TOO_MANY_PIXELS, $rejected->reason);
        }
        self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /** Предельный снимок с телефона проходит при обычном memory_limit. */
    #[RunInSeparateProcess]
    public function testLargestAllowedPhotoFitsIntoUsualMemoryLimit(): void
    {
        ini_set('memory_limit', '256M');
        $normalizer = new Normalizer(15 * 1024 * 1024, 16_000_000, 1568, 85);
        $source = Pictures::phoneJpeg(6, 4000, 4000);

        $photo = $normalizer->convert($source, $normalizer->inspect($source));

        self::assertSame([1568, 1568], [$photo['width'], $photo['height']]);
    }

    public function testUnknownReasonIsAProgrammingError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PhotoRejected('whatever');
    }

    /** @return array{bytes: string, width: int, height: int} */
    private function normalize(string $bytes): array
    {
        return $this->normalizer->convert($bytes, $this->normalizer->inspect($bytes));
    }
}
