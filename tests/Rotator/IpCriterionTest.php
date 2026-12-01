<?php

declare(strict_types=1);

namespace Tests\Rotator;

use PHPUnit\Framework\TestCase;
use Prosper202\Rotator\IpCriterion;

/**
 * A redirector rule's IP criterion: one address however it is spelled, on
 * the rule's side and the visitor's.
 */
final class IpCriterionTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> rule value, visitor address, matches */
    public static function ruleMatches(): iterable
    {
        yield 'the same text' => ['203.0.113.50', '203.0.113.50', true];
        yield 'another address' => ['203.0.113.50', '203.0.113.51', false];
        yield 'upper-case IPv6' => ['2001:DB8::77', '2001:db8::77', true];
        yield 'IPv6 with its zeros written out' => ['2001:0db8:0:0::77', '2001:db8::77', true];
        yield 'the visitor written out' => ['2001:db8::77', '2001:0DB8:0000:0000:0000:0000:0000:0077', true];
        yield 'the second address after a space' => ['203.0.113.50, 198.51.100.88', '198.51.100.88', true];
        yield 'padding around an address' => [' 198.51.100.88 ', '198.51.100.88', true];
        yield 'a value that is not an address' => ['203.0.113.500', '203.0.113.5', false];
        yield 'a range is not an address' => ['203.0.113.0/24', '203.0.113.7', false];
        yield 'no visitor address' => ['203.0.113.50', '', false];
        // One address in either form (IpAddressText, invariants/click.md CLICK-22).
        yield 'an IPv4 visitor and an IPv4-mapped rule' => ['::ffff:203.0.113.50', '203.0.113.50', true];
        yield 'an IPv4-mapped visitor and an IPv4 rule' => ['203.0.113.50', '::ffff:203.0.113.50', true];
        yield 'an IPv4-mapped rule of another address' => ['::ffff:203.0.113.51', '203.0.113.50', false];
    }

    /** @dataProvider ruleMatches */
    public function testContains(string $rule, string $visitor, bool $expected): void
    {
        self::assertSame($expected, IpCriterion::contains(explode(',', $rule), $visitor));
    }

    /** @return iterable<string, array{string, string, list<string>}> typed, stored, refused */
    public static function writes(): iterable
    {
        yield 'canonical already' => ['203.0.113.50', '203.0.113.50', []];
        yield 'as a person types them' => [
            '2001:DB8:0:0::77, 198.51.100.88,2001:db8::77',
            '2001:db8::77,198.51.100.88',
            [],
        ];
        yield 'empty items are dropped' => ['203.0.113.50,,', '203.0.113.50', []];
        yield 'a typo is named' => ['203.0.113.50, 203.0.113.500', '203.0.113.50', ['203.0.113.500']];
        yield 'a range is named' => ['203.0.113.0/24', '', ['203.0.113.0/24']];
        yield 'nothing' => [' , ', '', []];
    }

    /**
     * @dataProvider writes
     * @param list<string> $invalid
     */
    public function testNormalize(string $typed, string $stored, array $invalid): void
    {
        self::assertSame(['value' => $stored, 'invalid' => $invalid], IpCriterion::normalize($typed));
    }

    /** Both redirect scripts match through CriterionMatcher, whose one ip arm asks IpCriterion. */
    public function testEveryIpArmOfTheRedirectsComparesThroughIpCriterion(): void
    {
        foreach (['tracking202/redirect/rtr.php', 'tracking202/redirect/offrtr.php'] as $file) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            self::assertSame(0, preg_match_all("/case 'ip':/", $source), "$file keeps its own ip arm");
        }
        $file = '202-config/Rotator/CriterionMatcher.php';
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        $arms = preg_match_all("/case 'ip':(.*?)case /s", $source, $m);
        self::assertSame(1, $arms, "$file has one ip arm");
        self::assertSame(1, substr_count($m[1][0], 'IpCriterion::contains($values, $visitor->ip)'), "$file: is and is_not");
        self::assertStringNotContainsString('in_array(', $m[1][0], "$file compares the text again");
    }

    /** @return iterable<string, array{string, ?string}> typed, refusal */
    public static function refusals(): iterable
    {
        yield 'addresses' => ['2001:DB8::77, 198.51.100.88', null];
        yield 'a typo' => [
            '203.0.113.50, 203.0.113.500',
            '"203.0.113.500" is not an IP address, so the rule would never match.'
                . ' List single addresses, comma-separated (ranges are not supported).',
        ];
        yield 'two ranges' => [
            '203.0.113.0/24,198.51.100.0/24',
            '"203.0.113.0/24", "198.51.100.0/24" is not an IP address, so the rule would never match.'
                . ' List single addresses, comma-separated (ranges are not supported).',
        ];
        yield 'nothing' => [' , ', 'An IP address rule needs at least one address.'];
    }

    /** @dataProvider refusals */
    public function testRefusal(string $typed, ?string $refusal): void
    {
        self::assertSame($refusal, IpCriterion::refusal($typed));
    }

    /**
     * The Redirectors page's save (a script, so pinned by its source;
     * RedirectorRulesSaveIntegrationTest and the live pass post to it) reads
     * a posted criterion value once, into the body it hands
     * RotatorsController::setDefaultAndRules(), whose criterion() refuses
     * what IpCriterion::refusal() names and stores the canonical list; the
     * page writes no criterion itself, and its refusal answers
     * "ERROR: <reason>", which p202-setup.js shows.
     */
    public function testThePageSaveChecksAndStoresAnIpCriterionThroughTheController(): void
    {
        $root = dirname(__DIR__, 2);
        $source = (string) file_get_contents($root . '/tracking202/ajax/rotator.php');
        self::assertSame(1, substr_count($source, "\$criteria['value']"), 'a new read of the posted value');
        self::assertSame(1, substr_count($source, "'value' => \$text(\$criteria['value'] ?? ''),"), 'the value, as posted, in the body');
        self::assertSame(1, substr_count($source, '->setDefaultAndRules('), 'the body, to the controller');
        self::assertStringNotContainsString('202_rotator_rules_criteria', $source, 'no criterion written by the page');
        $refuse = "\t\$refuse = static function (?string \$reason = null): never {\n"
            . "\t\theader('Content-Type: text/plain; charset=utf-8'); // a reason repeats what was typed\n"
            . "\t\tdie(\$reason === null ? \"ERROR\" : 'ERROR: ' . \$reason);\n"
            . "\t};\n";
        self::assertSame(1, substr_count($source, $refuse), 'the refusal answers ERROR: <reason>');
        $controller = (string) file_get_contents($root . '/api/v3/Controllers/RotatorsController.php');
        self::assertStringContainsString('$refused = IpCriterion::refusal($value);', $controller, 'the check');
        self::assertStringContainsString("\$value = IpCriterion::normalize(\$value)['value'];", $controller, 'the write');
        $script = (string) file_get_contents($root . '/202-js/p202-setup.js');
        self::assertStringContainsString("result.indexOf('ERROR: ') === 0 ? result.slice(7) : ''", $script);
    }
}
