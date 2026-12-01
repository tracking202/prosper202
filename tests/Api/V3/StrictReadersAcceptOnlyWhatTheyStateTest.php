<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controller;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\CalendarDate;
use Api\V3\Support\PathId;
use Api\V3\Support\QueryInt;
use Api\V3\Support\RequestFlag;
use PHPUnit\Framework\TestCase;
use Prosper202\Http\PostedId;
use Tests\Support\Property;

/**
 * Each strict reader of a request value accepts exactly the texts its rule
 * names and reads each as the number, flag or day it writes; everything else
 * is refused (documentation/invariants/api.md, API-01 to API-07, API-13).
 *
 * The real reader is run on every string of up to four characters over an
 * alphabet chosen to hold what a lenient reader lets through (a sign, a
 * space, a newline, a fraction, an exponent, a hex prefix, a leading zero),
 * and on the edges of the 64-bit range. The oracle is written from the rule,
 * not from the reader: a different expression of the same set.
 */
final class StrictReadersAcceptOnlyWhatTheyStateTest extends TestCase
{
    private const ALPHABET = ['0', '1', '9', '-', '+', ' ', '.', 'e', 'x', "\n", "\0"];

    private const EDGES = [
        '9223372036854775806', '9223372036854775807', '9223372036854775808', '9223372036854775817',
        '09223372036854775807', '18446744073709551616', '99999999999999999999', '999999999999999999',
        '1000000000000000000', '-9223372036854775808', '-9223372036854775809', '+9223372036854775807',
        '-09223372036854775808', '0x1A', '1e3', '1_000', '١٢', '１２', '12abc', ' 12', '12 ', "12\n", '1.0', '007',
    ];

    /** @return \Generator<int, string> */
    private static function shortStrings(int $maxLength = 4): \Generator
    {
        $level = [''];
        yield '';
        for ($n = 1; $n <= $maxLength; $n++) {
            $next = [];
            foreach ($level as $prefix) {
                foreach (self::ALPHABET as $c) {
                    $next[] = $prefix . $c;
                    yield $prefix . $c;
                }
            }
            $level = $next;
        }
        yield from self::EDGES;
    }

    /** The decimal text of a whole number from 1 to PHP_INT_MAX, written the one way (string) writes it. */
    private static function isCanonicalPositiveId(string $s): bool
    {
        if ($s === '' || !ctype_digit($s) || $s[0] === '0' || strlen($s) > 19) {
            return false;
        }

        return strlen($s) < 19 || strcmp($s, '9223372036854775807') <= 0;
    }

    public function testAPathIdIsTheCanonicalTextOfAPositiveInteger(): void
    {
        $accepted = 0;
        $count = Property::exhaust(
            'PathId::of() answers n exactly for the canonical text of n in 1..PHP_INT_MAX and a 404 otherwise',
            self::shortStrings(),
            static function (string $s) use (&$accepted): void {
                try {
                    $id = PathId::of(['id' => $s]);
                } catch (NotFoundException) {
                    self::assertFalse(self::isCanonicalPositiveId($s), 'a canonical id was refused');

                    return;
                }
                $accepted++;
                self::assertTrue(self::isCanonicalPositiveId($s), 'a text that is not a canonical id was accepted');
                self::assertSame($s, (string) $id, 'the id read re-prints to the text sent');
            }
        );
        self::assertSame(16105 + count(self::EDGES), $count);
        // 1, 9, then the two-, three- and four-digit texts over {0,1,9} that do not start with 0, and four edges.
        self::assertSame(2 + 6 + 18 + 54 + 4, $accepted);
    }

    public function testAPostedIdIsTheCanonicalTextOfAPositiveInteger(): void
    {
        Property::exhaust(
            'PostedId::read() answers n exactly for the canonical text of n in 1..PHP_INT_MAX and null otherwise',
            self::shortStrings(),
            static function (string $s): void {
                $id = PostedId::read($s);
                self::assertSame(self::isCanonicalPositiveId($s), $id !== null);
                if ($id !== null) {
                    self::assertSame($s, (string) $id);
                }
            }
        );
        foreach ([5, 5.0, true, null, ['5'], new \stdClass()] as $notText) {
            self::assertNull(PostedId::read($notText), 'only a string is a posted id');
        }
    }

    /**
     * QueryInt's whole set: up to 18 digits, nothing else, inside the range.
     * Leading zeros are the one way two texts name one number ("007" is 7).
     *
     * @dataProvider ranges
     */
    public function testAQueryIntIsDigitsInsideItsRange(int $min, int $max): void
    {
        Property::exhaust(
            "QueryInt::param() over [$min, $max] accepts exactly 1-18 digits whose value is in the range",
            self::shortStrings(),
            static function (string $s) use ($min, $max): void {
                $digits = $s !== '' && ctype_digit($s) && strlen($s) <= 18;
                $value = $digits ? (int) ltrim($s, '0') : null;
                $expected = $s === '' ? -7 : ($digits && $value >= $min && $value <= $max ? $value : null);
                try {
                    $read = QueryInt::param(['n' => $s], 'n', -7, $min, $max);
                } catch (ValidationException $e) {
                    self::assertNull($expected, 'a number in the range was refused');
                    self::assertArrayHasKey('n', $e->getFieldErrors(), 'the refusal names the parameter');

                    return;
                }
                self::assertSame($expected, $read);
                if ($s !== '') {
                    self::assertSame(ltrim($s, '0') === '' ? '0' : ltrim($s, '0'), (string) $read);
                }
            }
        );
    }

    /** @return array<string, array{int, int}> */
    public static function ranges(): array
    {
        return ['a page size' => [1, 500], 'an offset' => [0, PHP_INT_MAX], 'one value' => [9, 9], 'a window' => [2, 150]];
    }

    public function testAQueryIntReadsOnlyAStringOrAnInt(): void
    {
        self::assertSame(12, QueryInt::param(['n' => 12], 'n', 0, 0, 100));
        foreach ([12.0, true, false, ['12'], -3] as $value) {
            try {
                QueryInt::param(['n' => $value], 'n', 0, 0, 100);
                self::fail('accepted ' . var_export($value, true));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Every text of up to five characters over the letters of "true" and
     * "false" in both cases, the two digits and a space, of which exactly 50
     * are flags.
     */
    public function testAFlagIsOneOfFiftyTexts(): void
    {
        $alphabet = str_split('trueTRUEfalsFALS01 ');
        self::assertCount(19, $alphabet);
        $true = 0;
        $false = 0;
        $walk = static function (string $prefix, int $left) use (&$walk, $alphabet, &$true, &$false): void {
            $flag = RequestFlag::read($prefix);
            if ($flag === true) {
                $true++;
                self::assertContains(strtolower($prefix), ['true', '1']);
            } elseif ($flag === false) {
                $false++;
                self::assertContains(strtolower($prefix), ['false', '0']);
            }
            if ($left === 0) {
                return;
            }
            foreach ($alphabet as $c) {
                $walk($prefix . $c, $left - 1);
            }
        };
        $walk('', 5);
        // "1" and the 2^4 spellings of true by case; "0" and the 2^5 of false.
        self::assertSame(1 + 16, $true);
        self::assertSame(1 + 32, $false);

        foreach ([[true, true], [false, false], [1, true], [0, false]] as [$value, $expected]) {
            self::assertSame($expected, RequestFlag::read($value));
        }
        foreach ([2, -1, 1.0, 0.0, null, [], 'yes', 'on', ' true', "true\n", 'ｔｒｕｅ', 'TRUE '] as $value) {
            self::assertNull(RequestFlag::read($value), var_export($value, true) . ' is not a flag');
        }
    }

    /** The base controller's own readers, on a resource with one field of each kind. */
    private static function read(string $field, mixed $value): mixed
    {
        $controller = (new \ReflectionClass(StrictReaderFields::class))->newInstanceWithoutConstructor();
        $validate = new \ReflectionMethod(Controller::class, 'validatePayload');

        try {
            return $validate->invoke($controller, [$field => $value])[$field];
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->getFieldErrors());

            return new \UnexpectedValueException('refused');
        }
    }

    public function testAnIntegerFieldReadsASignedDecimalTextAsItsValue(): void
    {
        $accepted = 0;
        Property::exhaust(
            "an 'i' field accepts exactly [+-]digits that fit a 64-bit integer and stores that number",
            self::shortStrings(),
            static function (string $s) use (&$accepted): void {
                $read = self::read('whole', $s);
                $shape = preg_match('/^[+-]?[0-9]+$/D', $s) === 1;
                $magnitude = $shape ? ltrim(ltrim($s, '+-'), '0') : '';
                $negative = $shape && $s[0] === '-';
                $limit = $negative ? '9223372036854775808' : '9223372036854775807';
                $fits = $shape && (strlen($magnitude) < 19 || (strlen($magnitude) === 19 && strcmp($magnitude, $limit) <= 0));
                if (!$fits) {
                    self::assertInstanceOf(\UnexpectedValueException::class, $read, 'accepted a text that is no 64-bit whole number');

                    return;
                }
                $accepted++;
                self::assertIsInt($read);
                $canonical = $magnitude === '' ? '0' : ($negative ? '-' : '') . $magnitude;
                self::assertSame($canonical, (string) $read, 'the number stored is the number written');
            }
        );
        // 120 unsigned and 78 signed texts over {0,1,9}, and nine of the edges.
        self::assertSame(120 + 78 + 9, $accepted);
    }

    public function testAnIntegerFieldReadsAFloatOnlyWhenItIsThatInteger(): void
    {
        $twoTo63 = 9223372036854775808.0;
        $below = 9223372036854774784.0; // the largest double under 2^63
        self::assertSame(9223372036854774784, self::read('whole', $below));
        self::assertSame(PHP_INT_MIN, self::read('whole', -$twoTo63));
        self::assertSame(100, self::read('whole', 1e2));
        self::assertSame(0, self::read('whole', -0.0));
        self::assertSame(9007199254740993 - 1, self::read('whole', 9007199254740992.0));
        foreach ([$twoTo63, -9223372036854777856.0, 1e19, 0.5, -1.5, 1e-9, NAN, INF, -INF, true, false, [], [1]] as $value) {
            self::assertInstanceOf(\UnexpectedValueException::class, self::read('whole', $value), var_export($value, true));
        }
    }

    /**
     * A 'd' field reads a number's text as an 'i' field does, with a
     * fraction allowed: an optional sign, digits, and optionally a point
     * followed by digits. It took PHP's numeric strings (white space around
     * the number, an exponent, ".5", "10."), so " 1.5\n" was 1.5 where " 7"
     * in an 'i' field was a 422 (API-06). Every decimal reader of a request
     * is DecimalText; LtvBody's is held to the same set here.
     */
    public function testADecimalFieldReadsExactlySignedDigitsWithAnOptionalFraction(): void
    {
        $accepted = 0;
        Property::exhaust(
            "a 'd' field accepts exactly [+-]digits[.digits] and stores that number",
            self::shortStrings(),
            static function (string $s) use (&$accepted): void {
                $read = self::read('amount', $s);
                $unsigned = $s !== '' && ($s[0] === '+' || $s[0] === '-') ? substr($s, 1) : $s;
                $parts = explode('.', $unsigned);
                $shape = count($parts) <= 2 && ctype_digit($parts[0]) && (count($parts) === 1 || ctype_digit($parts[1]));
                $ltv = self::readLtv($s);
                if (!$shape) {
                    self::assertInstanceOf(\UnexpectedValueException::class, $read, 'accepted a text that is no decimal number');
                    self::assertNull($ltv, 'LtvBody accepted a text the base refuses');

                    return;
                }
                $accepted++;
                self::assertIsFloat($read);
                self::assertSame((float) $s, $read, 'the number stored is the number written');
                self::assertSame($read, $ltv === null ? null : (float) $ltv, 'LtvBody reads it as the base does');
            }
        );
        // The 198 whole numbers over {0,1,9} of up to four characters, the
        // fractions d.d (9), dd.d and d.dd (54) and ±d.d (18), and 15 edges
        // (every digit-only edge, signed or not, and '1.0').
        self::assertSame(198 + 9 + 54 + 18 + 15, $accepted);
        foreach ([NAN, INF, -INF, true, false, [], '0x1A', '1e999', '١٢', ' 1.5', "1.5\n", '1e1', '.5', '10.'] as $value) {
            self::assertInstanceOf(\UnexpectedValueException::class, self::read('amount', $value), var_export($value, true));
        }
    }

    /**
     * A value with more decimal places than its column is refused, not
     * rounded by the column (API-13): for every k from -20000 to 20000,
     * k/1000 sent as a JSON number and as its text to a field of scale 2 is
     * accepted exactly when k is a multiple of ten, and then stored as k/1000.
     */
    public function testADecimalFieldRefusesMoreDecimalPlacesThanItsScale(): void
    {
        $accepted = 0;
        for ($k = -20000; $k <= 20000; $k++) {
            $text = ($k < 0 ? '-' : '') . intdiv(abs($k), 1000) . '.' . sprintf('%03d', abs($k) % 1000);
            foreach ([$k / 1000.0, $text] as $sent) {
                $read = self::read('cents', $sent);
                if ($k % 10 !== 0) {
                    self::assertInstanceOf(\UnexpectedValueException::class, $read, var_export($sent, true) . ' has three decimal places');
                    continue;
                }
                self::assertSame($k / 1000.0, $read, var_export($sent, true));
                $accepted++;
            }
        }
        self::assertSame(2 * 4001, $accepted);
        // Trailing zeros are no places of the number; the edges of the range.
        self::assertSame(1.5, self::read('cents', '1.5000'));
        self::assertSame(999999.99, self::read('cents', 999999.99));
        self::assertInstanceOf(\UnexpectedValueException::class, self::read('cents', 999999.995));
        self::assertInstanceOf(\UnexpectedValueException::class, self::read('cents', 0.004));
    }

    /** LtvBody's number reader on $value, as its error-collecting caller sees it: the number or null. */
    private static function readLtv(mixed $value): ?float
    {
        $errors = [];
        $number = new \ReflectionMethod(\Api\V3\Support\LtvBody::class, 'number');
        $args = [['unit_price' => $value], 'unit_price', &$errors, [-PHP_FLOAT_MAX, PHP_FLOAT_MAX, 'any']];
        $read = $number->invokeArgs(null, $args);
        self::assertSame($read === null, $errors !== [] || $value === null);

        return $read;
    }

    public function testADateIsARealDayOfTheYears1000To9999(): void
    {
        $days = [0, 31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $valid = 0;
        for ($y = 0; $y <= 9999; $y++) {
            $leap = ($y % 4 === 0 && $y % 100 !== 0) || $y % 400 === 0;
            for ($m = 0; $m <= 13; $m++) {
                $last = $m >= 1 && $m <= 12 ? $days[$m] + ($m === 2 && $leap ? 1 : 0) : 0;
                for ($d = 0; $d <= 32; $d++) {
                    $text = sprintf('%04d-%02d-%02d', $y, $m, $d);
                    $expected = $y >= 1000 && $d >= 1 && $d <= $last;
                    if (CalendarDate::isValid($text) !== $expected) {
                        self::fail("CalendarDate::isValid('$text') is not " . var_export($expected, true));
                    }
                    $valid += $expected ? 1 : 0;
                }
            }
        }
        // 9000 years of 365 days and the leap days of 1000..9999.
        self::assertSame(9000 * 365 + 2182, $valid);

        Property::exhaust(
            'no short text is a date',
            self::shortStrings(),
            static fn (string $s) => self::assertFalse(CalendarDate::isValid($s))
        );
        foreach (['2026-1-05', '2026-01-5', ' 2026-01-05', "2026-01-05\n", '2026/01/05', '2026-01-05T00:00', '+026-01-05', '２０２６-01-05'] as $text) {
            self::assertFalse(CalendarDate::isValid($text), $text);
        }
    }
}
