<?php

declare(strict_types=1);

namespace Prosper202\Skills;

/**
 * Agent Skills for media buyers (a folder per skill, holding SKILL.md),
 * written for the reader's account settings: an ad account audit, a weekly
 * performance review, a search terms cleanup, a creative fatigue check and
 * the pause, hold or raise decision.
 *
 * What each skill is and the Prosper202 tool calls it makes are in
 * skills.json; its instructions are in skill-text/<id>.md. `since` is the first version whose
 * tools answer as the instructions say. The calls are
 * data so the CLI's tests can hold every tool, argument and value to the MCP
 * catalogue (go-cli TestSkillCallsAreCatalogueCalls).
 */
final class SkillBundle
{
    public const FILE = 'SKILL.md';

    private const PLACEHOLDERS = ['{{account_defaults}}', '{{guardrails}}', '{{export_rules}}', '{{prosper202_calls}}', '{{prosper202_note}}'];

    public const GUARDRAILS = <<<'MD'
        ## Guardrails

        - Read only. Don't change a budget, bid, status, target, audience, keyword, negative keyword or tracking setting, and don't call a tool that writes, unless the user says yes to that exact change in this conversation. An earlier general "go ahead" is not a yes to a particular change.
        - Show each proposed change as a numbered item with its before and after values, then wait. When the user approves some, say back exactly what you will change before you change it.
        - Never make up a number. Every figure you report comes from data the user gave you or from a tool result in this conversation; when something is missing, say what it is and how to get it.
        - Say which date range, which conversion and whose count you used: the ad platform's, or the sales Prosper202 (or a CRM) tracked. The two often differ, so never mix them in one ratio.
        - Don't judge a segment on too little data. Use the tests below, and say "not enough data yet" rather than guess.
        - Compare brand and non-brand campaigns separately. Brand traffic is usually far cheaper, and how much there is depends on how many people search for the brand.
        MD;

    public const EXPORT_RULES = <<<'MD'
        - Take exports as they come: comma or tab separated, quoted cells, currency symbols, thousands separators, "--" for zero, a title or date line above the header, and a totals row at the bottom (leave it out).
        - Find columns by their header. Spend: Cost, Spend, Amount spent, Total spent. Conversions: Conversions, Conv., Purchases, Results, Leads. Value: Conv. value, Conversion value, Purchases conversion value, Revenue. Clicks: Clicks, Link clicks. Impressions: Impr., Impressions.
        - Before analysing anything, say in one line what you read: the rows, the date range, the columns used, and any rows left out and why.
        MD;

    public const PROSPER202_NOTE = 'These calls need the Prosper202 connector (`p202 mcp`, or the connector your AI app added). '
        . 'Your AI app may show each tool with the server\'s name in front (in Claude Code, `mcp__<server name>__report_summary`). '
        . 'Prosper202 counts from the click, so it has no impressions or click-through rate: take those from the ad platform\'s export. '
        . 'Its income is in one currency, the row\'s `currency`. Where `other_currencies` lists an amount that is not 0, sales were also made in that currency, listed apart and not converted: '
        . 'profit, return, EPC and value per conversion are then unknown (null), not a loss or nothing earned, so don\'t work them out from `total_income`; judge by cost per conversion and name the other amounts. '
        . 'A figure it answers is known: an entry of 0 is a sale refunded in full. '
        . 'A refused call means the connection\'s access, or your role in Prosper202, does not cover it.';

    /**
     * @param array<string, array{id: string, since: string, title: string, summary: string, description: string, asks: list<string>, calls: list<array<string, mixed>>}> $skills
     * @param array<string, string> $texts id => skill-text
     */
    private function __construct(private readonly array $skills, private readonly array $texts)
    {
    }

    /** @throws \RuntimeException when a file is missing or not what it should be */
    public static function load(?string $dir = null): self
    {
        $dir ??= __DIR__;
        $raw = @file_get_contents($dir . '/skills.json');
        if ($raw === false) {
            throw new \RuntimeException('The skills bundle could not read skills.json.');
        }
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('skills.json is not JSON: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($data) || !isset($data['skills']) || !is_array($data['skills']) || $data['skills'] === []) {
            throw new \RuntimeException('skills.json holds no skills.');
        }
        $skills = [];
        $texts = [];
        foreach ($data['skills'] as $i => $skill) {
            $problem = self::shapeProblem($skill);
            if ($problem !== null) {
                throw new \RuntimeException("skills.json skill $i: $problem");
            }
            $id = $skill['id'];
            if (isset($skills[$id])) {
                throw new \RuntimeException("skills.json names $id twice.");
            }
            $text = @file_get_contents($dir . '/skill-text/' . $id . '.md');
            if ($text === false) {
                throw new \RuntimeException("The skills bundle could not read skill-text/$id.md.");
            }
            foreach (self::PLACEHOLDERS as $placeholder) {
                if (substr_count($text, $placeholder) !== 1) {
                    throw new \RuntimeException("skill-text/$id.md must hold $placeholder once.");
                }
            }
            $skills[$id] = $skill;
            $texts[$id] = $text;
        }

        return new self($skills, $texts);
    }

    private static function shapeProblem(mixed $skill): ?string
    {
        if (!is_array($skill)) {
            return 'not an object';
        }
        foreach (['id', 'since', 'title', 'summary', 'description'] as $key) {
            if (!isset($skill[$key]) || !is_string($skill[$key]) || $skill[$key] === '') {
                return "$key is missing";
            }
        }
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $skill['id']) !== 1) {
            return 'id is not a skill name';
        }
        if (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $skill['since']) !== 1) {
            return 'since is not a version';
        }
        if (!isset($skill['asks']) || !is_array($skill['asks']) || !array_is_list($skill['asks'])) {
            return 'asks is not a list';
        }
        if (!isset($skill['calls']) || !is_array($skill['calls']) || !array_is_list($skill['calls']) || $skill['calls'] === []) {
            return 'calls is not a list of calls';
        }
        foreach ($skill['calls'] as $n => $call) {
            if (
                !is_array($call) || !isset($call['tool'], $call['why']) || !is_string($call['tool']) || !is_string($call['why'])
                || !isset($call['args']) || !is_array($call['args'])
            ) {
                return "call $n needs tool, args and why";
            }
            foreach (['then', 'set'] as $part) {
                if (isset($call[$part]) && !is_array($call[$part])) {
                    return "call $n's $part is not an object";
                }
            }
            if (array_diff(array_keys($call), ['tool', 'args', 'then', 'set', 'why', 'store']) !== []) {
                return "call $n has a key this bundle does not read";
            }
        }
        if (array_diff(array_keys($skill), ['id', 'since', 'title', 'summary', 'description', 'asks', 'calls']) !== []) {
            return 'it has a key this bundle does not read';
        }
        return null;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->skills);
    }

    public function has(string $id): bool
    {
        return isset($this->skills[$id]);
    }

    /**
     * One skill as a list shows it: its folder, title, what it does, the
     * Prosper202 tools it calls, the first version they need and two things
     * to ask it.
     *
     * @return array{id: string, since: string, folder: string, file: string, title: string, summary: string, description: string, tools: list<string>, asks: list<string>}
     */
    public function summary(string $id): array
    {
        $skill = $this->skill($id);
        $tools = [];
        foreach ($skill['calls'] as $call) {
            $tools[$call['tool']] = true;
        }
        return [
            'id' => $id,
            'since' => $skill['since'],
            'folder' => $id,
            'file' => $id . '/' . self::FILE,
            'title' => $skill['title'],
            'summary' => $skill['summary'],
            'description' => $skill['description'],
            'tools' => array_keys($tools),
            'asks' => $skill['asks'],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return array_map(fn (string $id): array => $this->summary($id), $this->ids());
    }

    /** The skill's SKILL.md, written for $settings. */
    public function render(string $id, SkillSettings $settings): string
    {
        $skill = $this->skill($id);
        $body = strtr($this->texts[$id], [
            '{{account_defaults}}' => $settings->accountDefaults(),
            '{{guardrails}}' => self::GUARDRAILS,
            '{{export_rules}}' => self::EXPORT_RULES,
            '{{prosper202_calls}}' => $this->calls($skill['calls'], $settings),
            '{{prosper202_note}}' => self::PROSPER202_NOTE . "\n\nThis skill needs Prosper202 " . $skill['since'] . ' or later. `system_info` says the version; '
                . 'on an older one, say so before you use its figures, because the reports may be missing or answer differently.',
        ]);

        return "---\nname: " . $id . "\ndescription: " . $skill['description'] . "\n---\n\n" . rtrim($body, "\n") . "\n";
    }

    /**
     * Each skill's folder and file, for a ZIP or a skills directory.
     *
     * @param list<string> $ids
     * @return array<string, string> path => content
     */
    public function files(array $ids, SkillSettings $settings): array
    {
        $files = [];
        foreach ($ids as $id) {
            $files[$id . '/' . self::FILE] = $this->render($id, $settings);
        }
        return $files;
    }

    /** @param list<array<string, mixed>> $calls */
    private function calls(array $calls, SkillSettings $settings): string
    {
        $lines = [];
        foreach ($calls as $call) {
            $args = [];
            foreach ($call['args'] as $name => $value) {
                $args[] = '`' . $name . ': ' . self::value($value) . '`';
            }
            $line = '- `' . $call['tool'] . '`' . ($args !== [] ? ' with ' . self::join($args) : '');
            $set = [];
            foreach ($call['set'] ?? [] as $name => $what) {
                $set[] = '`' . $name . '` set to ' . $what;
            }
            if ($set !== []) {
                $line .= ($args !== [] ? ', and ' : ' with ') . self::join($set);
            }
            $line .= '.';
            foreach ($call['then'] ?? [] as $name => $values) {
                $line .= ' Then again with `' . $name . '` set to ' . self::join(array_map(
                    static fn (mixed $v): string => '`' . self::value($v) . '`',
                    (array) $values
                )) . '.';
            }
            $line .= ' ' . $call['why'];
            if (isset($call['store']) && $settings->business === 'store') {
                $line .= ' ' . $call['store'];
            }
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    private static function value(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            is_string($value) => $value,
            default => throw new \RuntimeException('A skill call\'s argument is not a string, number or true/false.'),
        };
    }

    /** @param list<string> $items */
    private static function join(array $items): string
    {
        if (count($items) < 2) {
            return implode('', $items);
        }
        $last = array_pop($items);
        return implode(', ', $items) . ' and ' . $last;
    }

    /** @return array<string, mixed> */
    private function skill(string $id): array
    {
        if (!isset($this->skills[$id])) {
            throw new \OutOfBoundsException("No skill named $id.");
        }
        return $this->skills[$id];
    }
}
