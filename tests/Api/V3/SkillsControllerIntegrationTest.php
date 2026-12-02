<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\SkillsController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * GET /reports/skills and /reports/skills/{id} write the skills in the
 * account's currency, read from its preferences on a real server, and
 * POST /reports/skills/check refuses a body it does not read.
 *
 * @group integration
 */
final class SkillsControllerIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 3981;
    private const NO_PREFS = 3982;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_account_currency = 'eur'");
        self::user(self::NO_PREFS);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::NO_PREFS] as $id) {
            self::q("DELETE FROM 202_users_pref WHERE user_id = $id");
            self::q("DELETE FROM 202_users WHERE user_id = $id");
        }
    }

    public function testTheListIsInTheAccountsCurrency(): void
    {
        $answer = (new SkillsController(self::requireScratch(), self::USER))->list([]);
        self::assertSame('EUR', $answer['data']['settings']['currency']);
        self::assertCount(4, $answer['data']['skills']);
        self::assertSame('ad-account-audit/SKILL.md', $answer['data']['skills'][0]['file']);
    }

    public function testAnAccountWithoutPreferencesGetsUsd(): void
    {
        $answer = (new SkillsController(self::requireScratch(), self::NO_PREFS))->show('search-terms-cleanup', ['target' => '25']);
        self::assertSame('USD', $answer['data']['settings']['currency']);
        self::assertSame(25.0, $answer['data']['settings']['target']);
        self::assertStringContainsString("---\nname: search-terms-cleanup\n", $answer['data']['skill_md']);
        self::assertStringContainsString('Target cost per lead: 25 USD.', $answer['data']['skill_md']);
    }

    public function testBadSettingsAreRefusedByField(): void
    {
        try {
            (new SkillsController(self::requireScratch(), self::USER))->list(['target' => '12abc', 'colour' => 'red']);
            self::fail('Bad settings were read');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('target', $e->getFieldErrors());
            self::assertArrayHasKey('colour', $e->getFieldErrors());
        }
    }

    public function testAnUnknownSkillNamesTheSkills(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('ad-account-audit');
        (new SkillsController(self::requireScratch(), self::USER))->show('nope', []);
    }

    public function testTheCheckAnswersProblemsAndRefusesUnknownKeys(): void
    {
        $c = new SkillsController(self::requireScratch(), self::USER);
        $ok = $c->show('weekly-performance-review', []);
        self::assertSame(['ok' => true, 'problems' => []], $c->check(['skill_md' => $ok['data']['skill_md'], 'folder' => 'weekly-performance-review'])['data']);
        $moved = $c->check(['skill_md' => $ok['data']['skill_md'], 'folder' => 'elsewhere'])['data'];
        self::assertFalse($moved['ok']);
        self::assertStringContainsString("folder's name", implode(' ', $moved['problems']));

        foreach ([['skill_md' => 'x', 'name' => 'y'], ['skill_md' => ''], ['skill_md' => ['x']], ['skill_md' => 'x', 'folder' => 5]] as $body) {
            try {
                $c->check($body);
                self::fail('Checked ' . json_encode($body));
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
    }
}
