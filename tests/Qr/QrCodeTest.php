<?php

declare(strict_types=1);

namespace Tests\Qr;

use PHPUnit\Framework\TestCase;
use Prosper202\Qr\QrCode;

final class QrCodeTest extends TestCase
{
    /**
     * Length of the text => the version it needs, and the SHA-256 of the
     * modules another encoder (Python's qrcode 8, level M, byte mode, the
     * same mask) draws for it: rows of 0 and 1, a newline after each.
     */
    private const REFERENCE = [
        1 => [1, '3d0cad7a5c1a4342abc487c06aad5b4ce1309359b40f144ce7711b4e59041312'],
        14 => [1, 'd58a3054a4e5ff1750d77a11c7307166c71e61abd387b0758c3de703833c9e12'],
        15 => [2, '8e1d8102f80c4e8e249b6fe084835af68b241537c756e4cdf255cd44c9f4ba25'],
        26 => [2, '6a3991123cda8bbdc77a493df3ccfff2625d8b98ecbcef10fbf850c6ea8d5d24'],
        42 => [3, '72b50a3ef8456682b7d7f832190e32cd76c1022378f48b9ab2a9c8d11e224dc4'],
        62 => [4, '9a019e3fb23097b1669ac1c0374326d60329bd552acbb2d53c65a59c16067fb5'],
        84 => [5, '5fd7ca4b78fa65bfc44b62765a6a91bb59593fafa5e5ee6c672b6fdfb108710b'],
        106 => [6, '2ac07a7881619be5f9a76e468dd7f3dee5d0aae477657ec6b4e038800d47a607'],
        122 => [7, '304ee4cc33a69cded8c1bd7d5641932fe05909e54308ef53d9b7e29d7b34af72'],
        152 => [8, '5d238f46c893f231da5f3166e68aa800d7b64a12b3a4aa6abe3da5692ef7d6a7'],
        180 => [9, '39a68a1565f2488a50beb0b4d1619192847024dbfcec8082dc4c6e32f8f8c823'],
        213 => [10, 'ab2777159899f1e090d7ed567d7b3cca6b532cb9360a0b8ba049108fdc34bb40'],
        251 => [11, 'dd4ca6eac9328f977a48ff6ec5a0265cb64dd40f710b47b96fe0284588abe3cb'],
        287 => [12, '58671ae33794bf1f4d71a934600cb83eea5087eac5b6362c0d062cf85e99f619'],
        331 => [13, '8b35bb089386e4b9defb15f73b88e58e615862c118cefacb2ba8780c09692bb3'],
        362 => [14, '07e8951ac323465322e50c6279ae1f14d49d501717e96901b94ea6f322aa2cf3'],
        412 => [15, '10499d4f386d3e560756ede0f196eeeb69babf1a9da221f573aa4bbae4666838'],
        450 => [16, '273bb29665919ae54449bd1136f0b83ebb3d31914c9cf88cae2125bc7738bcb0'],
        504 => [17, 'e4647946cbbc32179624fdab290c6a321dcc64512f6b292ee0f766fb6f80b16c'],
        560 => [18, 'f40b109adb6288e8eb72350b45b4bd575d328200fcb43dec454f1137ce37568e'],
        624 => [19, '0cb8f4f79bbf19db30f3b43db6a4fa8a08971cd99fbf4fef38a22bba7286e289'],
        666 => [20, '61f01f9189881403fcbcd9badcfcb45f124194e282f6a4b1e6cb932b66dd2bc7'],
    ];

    private static function text(int $length): string
    {
        $text = '';
        for ($i = 0; $i < $length; $i++) {
            $text .= chr(33 + ($i * $i + 7 * $i + $length) % 94);
        }

        return $text;
    }

    public function testEveryVersionIsDrawnAsAnotherEncoderDrawsIt(): void
    {
        $versions = [];
        foreach (self::REFERENCE as $length => [$version, $hash]) {
            $drawn = '';
            foreach (QrCode::of(self::text($length))->modules() as $row) {
                self::assertCount(17 + 4 * $version, $row, "$length bytes");
                $drawn .= implode('', array_map(static fn (bool $dark): string => $dark ? '1' : '0', $row)) . "\n";
            }
            self::assertSame($hash, hash('sha256', $drawn), "$length bytes, version $version");
            $versions[$version] = true;
        }
        self::assertSame(range(1, 20), array_keys($versions));
    }

    public function testTheSvgDrawsTheSameModulesInsideAWhiteMargin(): void
    {
        $code = QrCode::of('otpauth://totp/x');
        $svg = $code->svg(208, 'A "code"');
        $modules = $code->modules();
        $side = count($modules) + 8;
        self::assertStringContainsString("viewBox=\"0 0 $side $side\"", $svg);
        self::assertStringContainsString("<rect width=\"$side\" height=\"$side\" fill=\"#fff\"/>", $svg);
        self::assertStringContainsString('aria-label="A &quot;code&quot;"', $svg);
        $drawn = array_fill(0, count($modules), array_fill(0, count($modules), false));
        self::assertGreaterThan(50, preg_match_all('/M(\d+) (\d+)h(\d+)v1h-\3z/', $svg, $runs, PREG_SET_ORDER));
        foreach ($runs as [, $x, $y, $length]) {
            for ($i = 0; $i < (int) $length; $i++) {
                $drawn[(int) $y - 4][(int) $x - 4 + $i] = true;
            }
        }
        self::assertSame($modules, $drawn);
    }

    public function testWhatDoesNotFitIsRefused(): void
    {
        $this->expectException(\LengthException::class);
        QrCode::of(self::text(QrCode::MAX_BYTES + 1));
    }
}
