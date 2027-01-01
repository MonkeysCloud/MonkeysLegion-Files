<?php
declare(strict_types=1);

namespace MonkeysLegion\Files\Tests\Unit\Image;

use MonkeysLegion\Files\Image\ImageManipulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('gd')]
#[RequiresPhpExtension('exif')]
final class AutoOrientTest extends TestCase
{
    /** @param array{int, int} $red Where the red corner of the stored picture belongs */
    #[DataProvider('orientations')]
    public function testGdTurnsAPhotoUpright(int $orientation, bool $turned, array $red): void
    {
        $image = new ImageManipulator(self::photo($orientation));
        $image->autoOrient()->autoOrient();

        $this->assertSame($turned ? [40, 80] : [80, 40], [$image->width, $image->height]);

        $result = imagecreatefromstring($image->encode('png'));
        $this->assertNotFalse($result);
        $color = imagecolorsforindex($result, (int) imagecolorat($result, $red[0], $red[1]));
        $this->assertGreaterThan(200, $color['red']);
        $this->assertLessThan(80, $color['blue']);
    }

    /** @return iterable<string, array{int, bool, array{int, int}}> */
    public static function orientations(): iterable
    {
        yield 'upright' => [1, false, [5, 5]];
        yield 'mirrored' => [2, false, [74, 5]];
        yield 'upside down' => [3, false, [74, 34]];
        yield 'flipped' => [4, false, [5, 34]];
        yield 'transposed' => [5, true, [5, 5]];
        yield 'turned left' => [6, true, [34, 5]];
        yield 'transversed' => [7, true, [34, 74]];
        yield 'turned right' => [8, true, [5, 74]];
    }

    /** A blue JPEG with a red top left corner and an EXIF orientation. */
    private static function photo(int $orientation): string
    {
        $image = imagecreatetruecolor(80, 40);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 0, 0, 255));
        imagefilledrectangle($image, 0, 0, 15, 15, (int) imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();
        $exif = "Exif\0\0MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, $orientation, 0) . pack('N', 0);

        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }
}
