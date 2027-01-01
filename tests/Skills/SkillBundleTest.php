<?php

declare(strict_types=1);

namespace Tests\Skills;

use PHPUnit\Framework\TestCase;
use Prosper202\Skills\SkillArchive;
use Prosper202\Skills\SkillBundle;
use Prosper202\Skills\SkillFormat;
use Prosper202\Skills\SkillSettings;
use Tests\Support\ScratchDir;

/**
 * Every skill, written for every kind of setting, is a SKILL.md the skill
 * format accepts, with every placeholder filled.
 */
final class SkillBundleTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>}> */
    public static function settingsProvider(): iterable
    {
        foreach (array_keys(SkillSettings::BUSINESSES) as $business) {
            yield $business . ' with no target' => [['business' => $business]];
            yield $business . ' with a target, late sales, sunday weeks' => [[
                'business' => $business, 'target' => '42.5', 'late_days' => '7', 'week_start' => 'sun',
                'currency' => 'eur', 'conversion' => "booked call",
            ]];
            yield $business . ' with same-day sales' => [['business' => $business, 'late_days' => '0']];
            yield $business . ' with one late day' => [['business' => $business, 'late_days' => '1']];
        }
    }

    /**
     * @dataProvider settingsProvider
     * @param array<string, string> $input
     */
    public function testEverySkillIsAValidSkillFile(array $input): void
    {
        $bundle = SkillBundle::load();
        $settings = SkillSettings::read($input, 'USD');
        self::assertSame(['ad-account-audit', 'weekly-performance-review', 'search-terms-cleanup', 'creative-fatigue-check', 'pause-hold-or-raise', 'chatgpt-ads'], $bundle->ids());
        foreach ($bundle->files($bundle->ids(), $settings) as $path => $markdown) {
            [$folder, $file] = explode('/', $path);
            self::assertSame(SkillBundle::FILE, $file);
            self::assertSame([], SkillFormat::problems($markdown, $folder), $path);
            self::assertStringNotContainsString('{{', $markdown, $path);
            self::assertStringContainsString('## Account defaults', $markdown, $path);
            self::assertStringContainsString('Currency: ' . $settings->currency . '.', $markdown, $path);
            self::assertStringContainsString('## Guardrails', $markdown, $path);
            self::assertStringContainsString('report_', $markdown, $path);
            self::assertStringContainsString('needs Prosper202 ' . $bundle->summary($folder)['since'] . ' or later', $markdown, $path);
        }
    }


    /** A row whose sales are in two currencies has no profit to work out; an assistant told nothing takes its income for all of it. */
    public function testEverySkillThatJudgesMoneySaysWhatOtherCurrenciesMean(): void
    {
        $texts = [];
        foreach (['google-ads-with-prosper202', 'autopilot-review-with-prosper202'] as $slug) {
            $texts[$slug] = (string) file_get_contents(dirname(__DIR__, 2) . "/.claude/skills/$slug/SKILL.md");
        }
        $bundle = SkillBundle::load();
        $texts += $bundle->files($bundle->ids(), SkillSettings::read([], 'USD'));
        self::assertCount(8, $texts);
        foreach ($texts as $slug => $text) {
            self::assertMatchesRegularExpression('/`other_currencies`.{0,500}null.{0,80}not\s+a\s+loss/s', $text, $slug);
        }
    }

    public function testWeeklyReviewDocumentsObservedAndProjectedFallbacks(): void
    {
        $markdown = SkillBundle::load()->render(
            'weekly-performance-review',
            SkillSettings::read(['late_days' => '7'], 'USD')
        );

        foreach ([
            'report_late_sales',
            'report_pacing',
            'get_more_tools',
            'estimate_known',
            'curve.basis',
            'sales_seen',
            'sales_to_come',
            'sales_expected',
            'sales_low',
            'sales_high',
            'straight-line',
            '10th',
            'attribution_breakdown',
        ] as $required) {
            self::assertStringContainsString($required, $markdown);
        }

        self::assertStringNotContainsString('Pacing: {spend so far}', $markdown);
        self::assertSame([], SkillFormat::problems($markdown, 'weekly-performance-review'));
    }

    public function testWeeklyReviewPreservesSameDaySalesAssumption(): void
    {
        $markdown = SkillBundle::load()->render(
            'weekly-performance-review',
            SkillSettings::read(['late_days' => '0'], 'USD')
        );

        self::assertStringContainsString('With `late_days: 0`', $markdown);
        self::assertStringContainsString('Conversions are recorded on the day of the click', $markdown);
    }

    /** A week still collecting sales is compared at its expected final count, and the window covers every week compared. */
    public function testWeeklyReviewComparesWeeksAtTheSameCompleteness(): void
    {
        $markdown = SkillBundle::load()->render(
            'weekly-performance-review',
            SkillSettings::read(['late_days' => '7'], 'USD')
        );

        self::assertStringContainsString('## Comparing weeks', $markdown);
        self::assertStringContainsString('`days: 49`', $markdown);
        self::assertStringNotContainsString('`days: 14`', $markdown);
        self::assertStringContainsString('never a young week', $markdown);
        self::assertStringContainsString('2.563', $markdown);
        self::assertStringContainsString('1.2533 × the mean absolute deviation', $markdown);
        self::assertStringContainsString('do not vary enough to call one odd', $markdown);

        $args = null;
        foreach (json_decode((string) file_get_contents(__DIR__ . '/../../202-config/Skills/skills.json'), true, 512, JSON_THROW_ON_ERROR)['skills'] ?? [] as $skill) {
            if (($skill['id'] ?? null) !== 'weekly-performance-review') {
                continue;
            }
            foreach ($skill['calls'] ?? [] as $tool) {
                if (($tool['tool'] ?? null) === 'report_late_sales') {
                    $args = $tool['args'] ?? null;
                }
            }
        }
        self::assertIsArray($args, 'skills.json lists report_late_sales for the weekly review');
        self::assertSame(49, $args['days'] ?? null);
    }

    /** The playbook compares one ad account and targets the selected group for a pause. */
    public function testChatGptAdsUsesComparableClicksAndPausesOnlyTheSelectedGroup(): void
    {
        $text = SkillBundle::load()->files(['chatgpt-ads'], SkillSettings::read([], 'USD'))['chatgpt-ads/SKILL.md'];
        self::assertStringContainsString('`account_ref` matches the connection’s `account.id`', $text);
        self::assertStringContainsString('`ppc_account_id`', $text);
        self::assertStringContainsString('`truncated`', $text);
        self::assertStringContainsString('zero billed clicks', $text);
        self::assertStringNotContainsString('means the tracking template is missing', $text);
        self::assertStringContainsString('`ad_campaign_pause` with `level: ad-groups`', $text);
        self::assertStringContainsString('`dry_run: true`', $text);
    }

    public function testTheSettingsReachTheText(): void
    {
        $bundle = SkillBundle::load();
        $store = $bundle->render('ad-account-audit', SkillSettings::read(['business' => 'store', 'target' => '3'], 'GBP'));
        self::assertStringContainsString('Target return on ad spend: 3x.', $store);
        self::assertStringContainsString('Currency: GBP.', $store);
        self::assertStringContainsString('Pass the average order value as `payout`', $store);

        $leads = $bundle->render('ad-account-audit', SkillSettings::read(['target' => '40.00'], 'USD'));
        self::assertStringContainsString('Target cost per lead: 40 USD.', $leads);
        self::assertStringNotContainsString('average order value as `payout`', $leads);
    }

    /** A description YAML would read as more than plain text breaks the frontmatter. */
    public function testDescriptionsArePlainYamlScalars(): void
    {
        $bundle = SkillBundle::load();
        foreach ($bundle->list() as $skill) {
            $d = $skill['description'];
            self::assertStringNotContainsString(': ', $d, $skill['id']);
            self::assertStringNotContainsString(' #', $d, $skill['id']);
            self::assertDoesNotMatchRegularExpression('/^[\'"&*!|>%@`{\[-]/', $d, $skill['id']);
            self::assertCount(2, $skill['asks'], $skill['id']);
        }
    }

    public function testAnUnknownSkillIsRefusedByName(): void
    {
        $this->expectException(\OutOfBoundsException::class);
        $this->expectExceptionMessage('no-such-skill');
        SkillBundle::load()->render('no-such-skill', SkillSettings::read([], 'USD'));
    }

    public function testABrokenBundleFailsToLoad(): void
    {
        $dir = sys_get_temp_dir() . '/p202-skills-' . bin2hex(random_bytes(4));
        mkdir($dir . '/skill-text', 0700, true);
        try {
            file_put_contents($dir . '/skills.json', json_encode(['skills' => [[
                'id' => 'x', 'since' => '1.9.81', 'title' => 'X', 'summary' => 's', 'description' => 'd', 'asks' => [],
                'calls' => [['tool' => 'report_summary', 'args' => [], 'why' => 'w']],
            ]]]));
            file_put_contents($dir . '/skill-text/x.md', "{{account_defaults}}\n{{guardrails}}\n{{export_rules}}\n{{prosper202_calls}}\n");
            $refused = null;
            try {
                SkillBundle::load($dir);
            } catch (\RuntimeException $e) {
                $refused = $e;
            }
            self::assertNotNull($refused, 'A text missing a placeholder loaded.');
            self::assertStringContainsString('{{prosper202_note}}', $refused->getMessage());
        } finally {
            ScratchDir::remove($dir);
        }
    }

    /** The version an assistant is told to look for is one the bundle can compare. */
    public function testASkillWithoutAVersionFailsToLoad(): void
    {
        foreach ([[], ['since' => '1.9'], ['since' => '1.9.81 or so']] as $since) {
            $dir = sys_get_temp_dir() . '/p202-skills-' . bin2hex(random_bytes(4));
            mkdir($dir, 0700, true);
            try {
                file_put_contents($dir . '/skills.json', json_encode(['skills' => [$since + [
                    'id' => 'x', 'title' => 'X', 'summary' => 's', 'description' => 'd', 'asks' => [],
                    'calls' => [['tool' => 'report_summary', 'args' => [], 'why' => 'w']],
                ]]]));
                $refused = null;
                try {
                    SkillBundle::load($dir);
                } catch (\RuntimeException $e) {
                    $refused = $e;
                }
                self::assertNotNull($refused, json_encode($since) . ' loaded.');
                self::assertStringContainsString('since is', $refused->getMessage());
            } finally {
                ScratchDir::remove($dir);
            }
        }
    }

    public function testTheZipHoldsEachFolderAndIsTheSameEveryTime(): void
    {
        $bundle = SkillBundle::load();
        $settings = SkillSettings::read(['business' => 'saas'], 'USD');
        $files = $bundle->files($bundle->ids(), $settings);
        $zip = SkillArchive::zip($files);
        self::assertSame($zip, SkillArchive::zip($files));

        $read = self::readStoredZip($zip);
        self::assertSame($files, $read);

        if (class_exists(\ZipArchive::class)) {
            $path = tempnam(sys_get_temp_dir(), 'p202zip');
            file_put_contents($path, $zip);
            $archive = new \ZipArchive();
            self::assertTrue($archive->open($path, \ZipArchive::CHECKCONS) === true);
            self::assertSame(count($files), $archive->numFiles);
            foreach ($files as $name => $content) {
                self::assertSame($content, $archive->getFromName($name));
            }
            $archive->close();
            unlink($path);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badPathProvider(): iterable
    {
        yield 'parent' => ['../x/SKILL.md'];
        yield 'absolute' => ['/x/SKILL.md'];
        yield 'backslash' => ['x\\SKILL.md'];
        yield 'empty' => [''];
    }

    /** @dataProvider badPathProvider */
    public function testTheZipRefusesAPathOutsideIt(string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SkillArchive::zip([$path => 'x']);
    }

    /**
     * Reads a ZIP from its central directory, as an unzip tool does, checking
     * each entry's CRC and that the local header agrees.
     *
     * @return array<string, string>
     */
    private static function readStoredZip(string $zip): array
    {
        $end = strrpos($zip, "PK\x05\x06");
        self::assertNotFalse($end);
        $eocd = unpack('vdisk/vcdisk/ventries/vtotal/Vsize/Voffset/vcomment', substr($zip, $end + 4, 18));
        self::assertSame($end, $eocd['offset'] + $eocd['size']);
        $files = [];
        $p = $eocd['offset'];
        for ($i = 0; $i < $eocd['total']; $i++) {
            self::assertSame("PK\x01\x02", substr($zip, $p, 4));
            $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vname/vextra/vcomment/vdisk/vint/Vext/Voffset', substr($zip, $p + 4, 42));
            $name = substr($zip, $p + 46, $h['name']);
            self::assertSame(0, $h['method']);
            $local = $h['offset'];
            self::assertSame("PK\x03\x04", substr($zip, $local, 4));
            $l = unpack('vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vname/vextra', substr($zip, $local + 4, 26));
            self::assertSame($name, substr($zip, $local + 30, $l['name']));
            $content = substr($zip, $local + 30 + $l['name'] + $l['extra'], $h['size']);
            self::assertSame($h['crc'], crc32($content));
            $files[$name] = $content;
            $p += 46 + $h['name'] + $h['extra'] + $h['comment'];
        }

        return $files;
    }
}
