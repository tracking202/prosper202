<?php

declare(strict_types=1);

namespace Tests\HostSurvey;

use PHPUnit\Framework\TestCase;
use Prosper202\HostSurvey\HostProbe;
use Prosper202\HostSurvey\HostValues;
use Prosper202\HostSurvey\ValueRefused;
use Tests\Support\ScratchDir;

/**
 * What the hosting survey says: only values of its lists, unknown rather
 * than a guess, and on the page what would be sent with nothing chosen.
 */
final class HostProbeTest extends TestCase
{
    private const MYSQL = '8.0.46-0ubuntu0.24.04.6';

    private string $root = '';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-host-survey-ui.php';
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/p202-host-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->root);
    }

    public function testNothingToGoByIsUnknown(): void
    {
        self::assertSame(
            ['panel' => 'unknown', 'container' => 'unknown', 'php' => '8.3', 'database' => 'mysql-8.0'],
            $this->values()->toArray()
        );
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function panels(): iterable
    {
        yield 'cPanel' => [['/usr/local/cpanel'], 'cpanel'];
        yield 'Plesk, either place' => [['/opt/psa', '/usr/local/psa'], 'plesk'];
        yield 'DirectAdmin' => [['/usr/local/directadmin'], 'directadmin'];
        yield 'two panels' => [['/usr/local/cpanel', '/etc/webmin'], 'unknown'];
        yield 'another directory' => [['/usr/local/bin'], 'unknown'];
    }

    /**
     * @dataProvider panels
     * @param list<string> $directories
     */
    public function testAPanelIsKnownByItsOwnDirectory(array $directories, string $panel): void
    {
        foreach ($directories as $directory) {
            mkdir($this->root . $directory, 0700, true);
        }
        self::assertSame($panel, $this->values()->panel);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function containers(): iterable
    {
        yield 'Docker' => [['/.dockerenv' => ''], 'yes'];
        yield 'Podman' => [['/run/.containerenv' => ''], 'yes'];
        yield 'Kubernetes, by its groups' => [['/proc/1/cgroup' => "12:cpu:/kubepods/besteffort/pod1\n"], 'yes'];
        yield 'the machine\'s systemd' => [['/proc/1/cgroup' => "0::/init.scope\n"], 'no'];
        yield 'a group that says neither' => [['/proc/1/cgroup' => "0::/\n"], 'unknown'];
    }

    /**
     * @dataProvider containers
     * @param array<string, string> $files
     */
    public function testAContainerIsSaidOnlyWhenItShows(array $files, string $container): void
    {
        foreach ($files as $file => $holds) {
            if (!is_dir(dirname($this->root . $file))) {
                mkdir(dirname($this->root . $file), 0700, true);
            }
            file_put_contents($this->root . $file, $holds);
        }
        self::assertSame($container, $this->values()->container);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function versions(): iterable
    {
        yield ['8.3.6-0ubuntu0.24.04.5', self::MYSQL, '8.3', 'mysql-8.0'];
        yield ['8.30.1', '9.1.0', 'other', 'mysql-9'];
        yield ['9.0.0', '8.1.0', 'other', 'mysql-other'];
        yield ['8.4.1', '5.5.5-10.11.14-MariaDB-0ubuntu0.24.04.1', '8.4', 'mariadb-10.11'];
        yield ['8.5.0', '12.0.2-MariaDB', '8.5', 'mariadb-other'];
        yield ['8.3.0', '', '8.3', 'unknown'];
    }

    /** @dataProvider versions */
    public function testVersionsAreCutToTheList(string $php, string $server, string $phpSaid, string $serverSaid): void
    {
        $values = (new HostProbe($this->root))->values($server, $php);
        self::assertSame([$phpSaid, $serverSaid], [$values->php, $values->database]);
    }

    public function testTheMessageIsTheFourValuesAndItsVersion(): void
    {
        self::assertSame(
            '{"version":1,"panel":"unknown","container":"unknown","php":"8.3","database":"mysql-8.0"}',
            $this->values()->message()
        );
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        $shown = ['panel' => 'cpanel', 'container' => 'unknown', 'php' => '8.3', 'database' => 'mysql-8.0'];
        yield 'nothing' => [[], 'panel'];
        yield 'a panel not listed' => [['panel' => 'mine'] + $shown, 'panel'];
        yield 'a list' => [['panel' => ['cpanel']] + $shown, 'panel'];
        yield 'one missing' => [array_diff_key($shown, ['database' => 1]), 'database'];
        yield 'one more' => [$shown + ['domain' => 'tracker.example'], 'domain'];
        yield 'a version this server does not have' => [['php' => '8.4'] + $shown, 'php'];
        yield 'a database it does not have' => [['database' => 'unknown'] + $shown, 'database'];
    }

    /**
     * @dataProvider refused
     * @param array<string, mixed> $shown
     */
    public function testAYesIsToWhatThisServerShows(array $shown, string $field): void
    {
        self::assertSame('cpanel', HostValues::agreed($this->values(), [
            'panel' => 'cpanel', 'container' => 'unknown', 'php' => '8.3', 'database' => 'mysql-8.0',
        ])->panel, 'a panel the server cannot tell is the administrator\'s to say');
        try {
            HostValues::agreed($this->values(), $shown);
            self::fail('agreed to ' . json_encode($shown));
        } catch (ValueRefused $e) {
            self::assertSame($field, $e->field);
        }
    }

    public function testAPanelTheServerKnowsCannotBeSaidOtherwise(): void
    {
        mkdir($this->root . '/usr/local/cpanel', 0700, true);
        $this->expectException(ValueRefused::class);
        HostValues::agreed($this->values(), ['panel' => 'plesk'] + $this->values()->toArray());
    }

    public function testTheFormShowsTheValuesAndChoosesNothing(): void
    {
        mkdir($this->root . '/usr/local/cpanel', 0700, true);
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadHTML('<?xml encoding="utf-8"?>' . p202_host_survey_fields($this->values(), null)));
        $posted = [];
        foreach ($dom->getElementsByTagName('input') as $input) {
            self::assertFalse($input->hasAttribute('checked'), 'no answer is chosen for them');
            if ($input->getAttribute('type') === 'hidden') {
                $posted[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }
        self::assertSame(
            ['host_values_panel' => 'cpanel', 'host_values_php' => '8.3', 'host_values_database' => 'mysql-8.0'],
            $posted
        );
        $select = $dom->getElementsByTagName('select');
        self::assertSame(1, $select->length);
        self::assertSame('host_values_container', $select->item(0)?->attributes?->getNamedItem('name')?->nodeValue);
        $selected = [];
        foreach ($dom->getElementsByTagName('option') as $option) {
            if ($option->hasAttribute('selected')) {
                $selected[] = $option->getAttribute('value');
            }
        }
        self::assertSame(['unknown'], $selected);
        foreach (['cPanel', '8.3', 'MySQL 8.0'] as $reads) {
            self::assertStringContainsString($reads, (string) $dom->getElementById('host-survey-values')?->textContent);
        }
    }

    public function testAFormWithoutAnAnswerIsNone(): void
    {
        $agreed = null;
        $shown = [];
        foreach ($this->values()->toArray() as $field => $value) {
            $shown['host_values_' . $field] = $value;
        }
        self::assertNull(p202_host_survey_posted($shown, $this->values(), $agreed));
        self::assertNull($agreed);
        self::assertSame('no', p202_host_survey_posted(['host_survey' => 'no'] + $shown, $this->values(), $agreed));
        self::assertNull($agreed);
        self::assertSame('yes', p202_host_survey_posted(['host_survey' => 'yes'] + $shown, $this->values(), $agreed));
        self::assertEquals($this->values(), $agreed);
        foreach (['on', '1', ['yes'], ''] as $odd) {
            try {
                p202_host_survey_posted(['host_survey' => $odd] + $shown, $this->values(), $agreed);
                self::fail('read ' . json_encode($odd) . ' as an answer');
            } catch (ValueRefused $e) {
                self::assertSame('host_survey', $e->field);
            }
        }
    }

    private function values(): HostValues
    {
        return (new HostProbe($this->root))->values(self::MYSQL, '8.3.6');
    }
}
