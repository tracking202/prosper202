<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * Every write of a redirector's rules goes through the one check of a rule,
 * RotatorsController::planRule(), or is listed with why it needs none
 * (CLAUDE.md #5).
 *
 * Setup › Redirectors and PUT /rotators/{id}/rules refused a rule with no
 * criterion; POST and PUT of one rule checked only the entries they were
 * sent, and answered 200 for one. The redirects read a rule with no
 * criterion as every visitor, so one API call sent all of a redirector's
 * traffic to that rule's destination. RotatorRuleSetIntegrationTest holds
 * the three API writes to the same refusals in the same words; this holds a
 * fourth write to the same check.
 *
 * Two questions, from the tokens:
 *
 *  - Which files write a rule's rows: a string that PHP assembles (literals
 *    and interpolated strings, joined across `.`) beginning with INSERT,
 *    REPLACE, UPDATE or DELETE and naming 202_rotator_rules,
 *    202_rotator_rules_criteria or 202_rotator_rules_redirects. Each is
 *    listed with what makes its writes safe (WRITERS); a listed file with no
 *    write left fails too.
 *  - In RotatorsController, which public methods reach such a write (its own
 *    statements, or a method of the class it calls, through any number of
 *    calls). Each is listed (ENTRY_POINTS): one that writes a rule has the
 *    write inside its transaction() closure, below a statement directly in
 *    that closure (not in an if, a loop or a try) that assigns a plan to a
 *    variable: what planRule() returned, or what a method hands back that
 *    returns it on every path (one that plans each rule of a set collects
 *    only planRule()'s answers). Each write takes its values from that
 *    variable, unchanged since, or from the ids in NOT_PLANNED: a write's
 *    own statement through bind(), a writer method through its arguments.
 *    One that only removes a rule whole says so.
 *
 * What this does not see: a table name assembled at runtime (none of the
 * tree's writes with an unread table reaches these tables:
 * RollupWritersAreMarkedTest lists them), a write in another class that the
 * controller calls, how a writer method uses the plan it is handed, a plan's
 * values beside the planned rules other than a parameter (planRuleSet()'s
 * removals), a method of a trait taking a plan by reference, and whether the
 * listed files' own checks are right. NOT_PLANNED is trusted by name.
 * Setup › Redirectors' save writes through setDefaultAndRules().
 */
final class RotatorRuleWritesAreCheckedTest extends TestCase
{
    private const CONTROLLER = 'api/v3/Controllers/RotatorsController.php';

    private const TABLE = '/(?<![\w])202_rotator_rules(?:_criteria|_redirects)?(?![\w])/';

    private const WRITE_HEAD = '/^\s*(INSERT|REPLACE|UPDATE|DELETE)\b/i';

    /** @var array<string, string> file => why its writes of a rule's rows are safe */
    private const WRITERS = [
        self::CONTROLLER => 'the API: each public method that reaches a write is held to ENTRY_POINTS',
        'tracking202/setup/rotator.php' => 'removes a redirector with every rule, criterion and destination it has',
        '202-config/functions-upgrade.php' => 'the upgrade ladder, moving stored destinations into their own table',
        '202-config/Rotator/CriterionRepair.php' => 'the 1.9.81 upgrade rewriting a stored criterion value as Criterion::normalize(), which the redirects read the same',
        '202-config/Links/RuleFailover.php' => 'turns a rule off or on again and sets no other column, for its account\'s redirectors',
        '202-config/Rotator/RuleSplitTime.php' => 'sets split_set_at and no other column, on rules whose destination has a new address',
    ];

    /** The check of a rule. */
    private const CHECK = 'planRule';

    /** @var array<string, string> variable => why a write may take it beside the plan */
    private const NOT_PLANNED = [
        '$rotatorId' => 'the redirector the rule is written for, which the closure has locked',
        '$id' => "create()'s new redirector",
        '$ruleId' => 'the rule written: the one just inserted, or the one the closure has locked',
        '$position' => "the place createRule() handed planRule() for the rule",
    ];

    /** @var array<string, string> public method => 'checked', or why it needs no check */
    private const ENTRY_POINTS = [
        'create' => 'checked',
        'createRule' => 'checked',
        'updateRule' => 'checked',
        'setRules' => 'checked',
        'setDefaultAndRules' => 'checked',
        'delete' => 'removes the redirector with its rules, criteria and destinations',
        'deleteRule' => 'removes one rule with its criteria and destinations',
        'sendRuleTo' => 'sets the weights of a stored rule\'s own destinations, 100 for one and 0 for the rest, and no other column',
    ];

    /**
     * What records that a rule's split was set now, and its one statement.
     * Every public method that writes a rule and does not remove it reaches
     * it; that each does so when the split changed and only then is
     * RuleSplitTimeIntegrationTest's.
     */
    private const MARK = 'markSplitSet';
    private const MARK_SQL = 'UPDATE 202_rotator_rules SET split_set_at = ? WHERE id = ? AND rotator_id = ?';
    private const REMOVES = ['delete', 'deleteRule'];

    public function testEveryFileThatWritesARuleIsListed(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (self::writes($source) !== []) {
                $found[] = $file;
            }
        }
        $listed = array_keys(self::WRITERS);
        sort($listed);
        self::assertSame(
            $listed,
            $found,
            "Files that write a redirector rule's rows. A new one goes through RotatorsController (planRule()), "
                . 'or is listed in WRITERS with what makes its writes safe; a listed file with none left is removed.'
        );
    }

    public function testEveryControllerMethodThatWritesARuleChecksItFirst(): void
    {
        $source = SourceScan::phpFiles()[self::CONTROLLER] ?? null;
        self::assertIsString($source, self::CONTROLLER . ' was not read');
        self::assertSame([], self::controllerProblems($source));
    }

    /** A controller to plant into: %CREATE% is createRule()'s closure body, %EXTRA% more methods. */
    private const PLANTED = <<<'PHP'
        <?php
        class C
        {
            public function createRule(int $id, array $payload): array
            {
                return $this->transaction(function () use ($payload): array {
                    %CREATE%
                    $this->markSplitSet(1, 1);
                    return [];
                });
            }
            public function updateRule(): void
            {
                $this->transaction(function (): void {
                    $rule = $this->planRule(1, [], null, 1);
                    $this->insert($rule);
                });
            }
            public function setRules(): void
            {
                $this->transaction(function (): void {
                    $plan = $this->plan();
                    $this->insert($plan);
                });
            }
            public function create(): void
            {
                $this->transaction(function (): void {
                    $plan = $this->plan();
                    $this->insert($plan);
                });
            }
            public function setDefaultAndRules(): void
            {
                $this->transaction(function (): void {
                    $plan = $this->plan();
                    $this->insert($plan);
                });
            }
            public function delete(): void
            {
                $this->db->query('DELETE FROM 202_rotator_rules WHERE rotator_id = 1');
            }
            public function deleteRule(): void
            {
                $this->db->query('DELETE FROM 202_rotator_rules WHERE id = 1');
            }
            public function sendRuleTo(): void
            {
                $this->db->query('UPDATE 202_rotator_rules_redirects SET weight = 0 WHERE rule_id = 1');
                $this->markSplitSet(1, 1);
            }
            private function plan(): array
            {
                return $this->planRule(1, [], null, 1);
            }
            private function insert(array $rule): void
            {
                $this->db->query('INSERT INTO ' . '202_rotator_rules SET x = 1');
                $this->markSplitSet(1, 1);
            }
            private function markSplitSet(int $rotatorId, int $ruleId): void
            {
                $stmt = $this->prepare('UPDATE 202_rotator_rules SET split_set_at = ? WHERE id = ? AND rotator_id = ?');
            }
            private function planRule(): array
            {
                return [];
            }
            %EXTRA%
        }
        PHP;

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function plantedControllers(): iterable
    {
        $check = '$rule = $this->planRule(1, $payload, null, 1);';
        $prepare = '$stmt = $this->prepare("INSERT INTO 202_rotator_rules SET rule_name = ?, status = ?");';
        $write = "$prepare\n" . '$this->bind($stmt, "si", $rule["rule_name"], $rule["status"]);';
        $body = static fn (string $create, string $extra = ''): string
            => str_replace(['%CREATE%', '%EXTRA%'], [$create, $extra], self::PLANTED);
        $before = 'createRule writes before';

        yield 'the check above the write' => [$body("$check\n$write"), ''];
        yield 'no check' => [$body($write), $before];
        $whole = $body("$check\n$write");
        $mark = '$this->markSplitSet(1, 1);';
        yield 'a write that does not record when the split was set' => [
            (string) preg_replace('/(rule_id = 1\'\);\s*)' . preg_quote($mark, '/') . '/', '$1', $whole),
            'sendRuleTo writes a rule and never reaches markSplitSet()',
        ];
        yield 'one that writes through the class' => [
            (string) preg_replace('/(SET x = 1\'\);\s*)' . preg_quote($mark, '/') . '/', '$1', $whole),
            'setDefaultAndRules writes a rule and never reaches markSplitSet()',
        ];
        yield 'the record writes another column' => [
            str_replace('SET split_set_at = ?', 'SET split_set_at = ?, status = 1', $whole),
            'markSplitSet() writes more or less than',
        ];
        yield 'the comparison of the split reads the plan' => [
            $body("$check\n\$new = RuleSplitTime::changed(\$rule, []);\n$write"),
            '',
        ];
        yield 'another method of that class handed the plan' => [
            $body("$check\nRuleSplitTime::other(\$rule);\n$write"),
            'createRule changes $rule after planRule() returned it',
        ];
        yield 'the check below the write' => [$body("$write\n$check"), $before];
        yield 'the check in an if' => [$body("if (\$payload !== []) {\n$check\n}\n$write"), $before];
        yield 'conditional jump past planning' => [
            $body('$rule = $payload; if ($payload !== []) { goto saveRule; } ' . $check . ' saveRule: ' . $write),
            'has goto',
        ];
        yield 'conditional check with alternative syntax' => [
            $body('if (!empty($payload)): $entered = true; ' . $check . ' endif; ' . $write),
            $before,
        ];
        yield 'after alternative syntax' => [
            $body('if (!empty($payload)): $entered = true; endif; ' . $check . ' ' . $write),
            '',
        ];
        yield 'nullsafe writer receives the original' => [
            $body($check . ' ' . $write . ' $this?->insert($payload);'),
            'createRule writes a rule from $payload, not from the plan planRule() returned',
        ];
        yield 'nullsafe writer receives the plan' => [
            $body($check . ' ' . $write . ' $this?->insert($rule);'),
            '',
        ];
        yield 'the check in a try' => [$body("try {\n$check\n} catch (\\Throwable) {}\n$write"), $before];
        $opening = 'return $this->transaction(function () use ($payload): array {';
        yield 'the write outside the transaction' => [
            str_replace($opening, $write . "\n" . $opening, $body($check)),
            'createRule writes outside its transaction() closure',
        ];
        yield 'a new public writer' => [
            $body("$check\n$write", 'public function importRules(): void { $this->insert(); }'),
            'importRules writes a rule and is not listed',
        ];
        $deleteRule = "\$this->db->query('DELETE FROM 202_rotator_rules WHERE id = 1');";
        yield 'a listed method that no longer writes' => [
            str_replace($deleteRule, '', $body("$check\n$write")),
            'deleteRule is listed and writes no rule',
        ];

        // The write uses what planRule() returned.
        yield 'a writer handed the plan' => [$body("$check\n\$this->insert(\$rule);"), ''];
        foreach (['insert', 'INSERT', 'InSeRt'] as $writer) {
            $call = '$this->' . $writer;
            yield "planned argument to $writer" => [
                $body($check . ' ' . $write . ' ' . $call . '($rule);'),
                '',
            ];
            yield "unplanned argument to $writer" => [
                $body($check . ' ' . $write . ' ' . $call . '($payload);'),
                'createRule writes a rule from $payload, not from the plan planRule() returned',
            ];
        }
        yield 'the write binds the payload' => [
            $body("$check\n$prepare\n" . '$this->bind($stmt, "si", $payload["rule_name"], $rule["status"]);'),
            'createRule writes a rule from $payload["rule_name"], not from the plan planRule() returned',
        ];
        yield 'a writer handed the payload' => [
            $body("$check\n\$this->insert(\$payload);"),
            'createRule writes a rule from $payload, not from the plan planRule() returned',
        ];
        $bindName = '$this->bind($stmt, "s", $rule["rule_name"]);';
        $prefix = '$stmt = $this->prepare("UPDATE 202_rotator_rules SET rule_name = ?';
        yield 'literal SQL fragments' => [
            $body($check . ' ' . $prefix . '" . " WHERE rule_id = 1"); ' . $bindName),
            '',
        ];
        foreach (['" . (int) ($payload["status"] ?? 0)', '{$payload[\'status\']}"'] as $suffix) {
            yield 'partly bound status ' . $suffix => [
                $body($check . ' ' . $prefix . ', status = ' . $suffix . '); ' . $bindName),
                'createRule writes a rule this test cannot follow the values of',
            ];
        }
        yield 'the write binds no plan' => [
            $body("$check\n$prepare\n" . '$this->bind($stmt, "ii", $id, $id);'),
            'createRule writes a rule without the plan planRule() returned',
        ];
        yield 'the plan changed before the write' => [
            $body("$check\n\$rule = \$payload;\n$write"),
            'createRule changes $rule after planRule() returned it',
        ];
        foreach (['[$rule]', '["rule" => $rule]', '$key => [[$rule]]', 'list(list($rule))'] as $target) {
            yield 'foreach assignment ' . $target => [
                $body($check . ' foreach ($payload as ' . $target . ') { $this->insert($rule); }'),
                'createRule changes $rule after planRule() returned it',
            ];
        }
        yield 'foreach assigns only another variable' => [
            $body($check . ' foreach ($payload as ["rule" => $other]) { $this->insert($rule); }'),
            '',
        ];
        yield 'foreach reads the plan in an iterable' => [
            $body($check . ' foreach ([["rule" => $rule]] as $other) { $this->insert($rule); }'),
            '',
        ];
        foreach (['[[$rule]]', 'list(list($rule))', '[["value" => [$rule]]]'] as $target) {
            yield 'nested assignment ' . $target => [
                $body($check . ' ' . $target . ' = $payload; $this->insert($rule);'),
                'createRule changes $rule after planRule() returned it',
            ];
            yield 'nested assignment preserves the plan ' . $target => [
                $body($check . ' ' . str_replace('$rule', '$other', $target) . ' = $payload; $this->insert($rule);'),
                '',
            ];
        }
        yield 'the plan dropped' => [
            $body("\$this->planRule(1, \$payload, null, 1);\n$prepare\n"
                . '$this->bind($stmt, "si", $payload["a"], $payload["b"]);'),
            'createRule drops the plan planRule() returned',
        ];
        yield 'rebind through a second statement variable' => [
            $body($check . ' ' . $write . ' $retry = $stmt; if ($fallback) {'
                . ' $this->bind($retry, "si", $payload["rule_name"], $payload["status"]); } $this->execute($stmt);'),
            'createRule writes a rule this test cannot follow the values of',
        ];
        yield 'read the new id before closing the statement' => [
            $body($check . ' ' . $write . ' $this->execute($stmt); $id = $stmt->insert_id; $stmt->close();'),
            '',
        ];
        foreach (['$stmt', '$lookup'] as $lookup) {
            yield 'conditional statement reuse ' . $lookup => [
                $body($check . ' ' . $prepare . ' if ($fallback) {'
                    . ' $this->bind($stmt, "si", $rule["rule_name"], $rule["status"]);'
                    . ' $this->execute($stmt); $stmt->close(); ' . $lookup . ' = $this->prepare("SELECT 1");'
                    . ' } else { $this->bind($stmt, "si", $payload["rule_name"], $rule["status"]);'
                    . ' $this->execute($stmt); $stmt->close(); }'),
                $lookup === '$stmt' ? 'createRule writes a rule this test cannot follow the values of'
                    : 'createRule writes a rule from $payload',
            ];
        }
        yield 'a second bind of the payload' => [
            $body("$check\n$write\n" . '$this->bind($stmt, "s", $payload["rule_name"]);'),
            'createRule writes a rule from $payload["rule_name"], not from the plan planRule() returned',
        ];
        foreach (['$name = $rule["rule_name"];', '$name = $rule;', '$length = strlen($rule["rule_name"]);',
            '$length = \strlen($rule["rule_name"]);'] as $read) {
            yield 'read plan ' . $read => [$body($check . ' ' . $read . ' ' . $write), ''];
        }
        foreach (['$rule["rule_name"] = $payload["name"];', 'sort($rule["names"]);',
            '$other->strlen($rule["rule_name"]);', '$name = &$rule["rule_name"];'] as $change) {
            yield 'possible write ' . $change => [
                $body($check . ' ' . $change . ' ' . $write),
                'createRule changes $rule after planRule() returned it',
            ];
        }
        yield 'a function handed the plan' => [
            $body("$check\nsort(\$rule);\n$write"),
            'createRule changes $rule after planRule() returned it',
        ];
        yield 'a reference to the plan' => [
            $body("$check\n\$copy = &\$rule;\n\$copy = \$payload;\n$write"),
            'createRule changes $rule after planRule() returned it',
        ];
        yield 'extract() between the check and the write' => [
            $body("$check\nextract(\$payload);\n$write"),
            'has extract(): a variable can change there without being named',
        ];
        yield 'global extract after planning' => [
            $body($check . ' \extract($payload); ' . $write),
            'has extract(): a variable can change there without being named',
        ];
        yield 'similarly named method' => [
            $body($check . ' $helper->extract($payload); ' . $write),
            '',
        ];
        yield 'the plan decides what is assigned' => [
            $body("\$rule = \$this->planRule(1, \$payload, null, 1) ? \$payload : [];\n$write"),
            'createRule assigns $rule more than what planRule() returned',
        ];
        yield 'an index of the plan assigned' => [
            $body("\$rule = \$this->planRule(1, \$payload, null, 1)['rule'];\n$write"),
            'createRule assigns $rule more than what planRule() returned',
        ];
        $restore = 'private function restoreName(array &$target, array $input): void'
            . ' { $target["rule_name"] = $input["rule_name"]; }';
        yield 'a method that takes the plan by reference' => [
            $body("$check\n\$this->restoreName(\$rule, \$payload);\n$write", $restore),
            'restoreName takes $target by reference',
        ];
        yield 'a variadic by-reference parameter' => [
            $body("$check\n$write", 'private function touch(array &...$targets): void {}'),
            'touch takes $targets by reference',
        ];
        yield 'a method handed a copy of the payload' => [
            $body("$check\n\$this->note(\$rule, \$payload);\n$write",
                'private function note(array $target, array $input): void { $target["rule_name"] = $input["rule_name"]; }'),
            '',
        ];
        yield 'a write whose values are not bound' => [
            $body("$check\n\$this->db->query(\"INSERT INTO 202_rotator_rules"
                . " SET rule_name = '{\$rule['rule_name']}'\");"),
            'createRule writes a rule this test cannot follow the values of',
        ];

        // A method credited with the check returns planRule()'s answer on every path.
        $through = static fn (string $method, string $extra): string
            => $body("\$plan = \$this->$method(\$payload);\n\$this->insert(\$plan);", $extra);
        yield 'a method that plans each rule' => [
            $through('planAll', 'private function planAll(array $rules): array { $planned = [];'
                . ' foreach ($rules as $r) { try { $planned[] = $this->planRule(1, $r, null, 1); }'
                . ' catch (\Throwable) {} }'
                . " return ['rules' => \$planned]; }"),
            '',
        ];
        $conditional = 'createRule checks with %s(), which does not hand back what planRule() returned on every path';
        yield 'a method that plans under an if' => [
            $through('planIf', 'private function planIf(array $p): array { if ($p !== []) {'
                . ' return $this->planRule(1, $p, null, 1); } return $p; }'),
            sprintf($conditional, 'planIf'),
        ];
        yield 'a method that returns the payload first' => [
            $through('planLate', 'private function planLate(array $p): array { if ($p === []) { return $p; }'
                . ' return $this->planRule(1, $p, null, 1); }'),
            sprintf($conditional, 'planLate'),
        ];
        yield 'a method that drops what planRule() returned' => [
            $through('planDrop', 'private function planDrop(array $p): array {'
                . ' $this->planRule(1, $p, null, 1); return $p; }'),
            sprintf($conditional, 'planDrop'),
        ];
        yield 'a method that adds an unplanned rule' => [
            $through('planMore', 'private function planMore(array $rules): array { $planned = [];'
                . ' foreach ($rules as $r) { $planned[] = $this->planRule(1, $r, null, 1); }'
                . " \$planned[] = \$rules[0]; return ['rules' => \$planned]; }"),
            sprintf($conditional, 'planMore'),
        ];
        yield 'a method that returns what it was given beside the plan' => [
            $through('planKeep', 'private function planKeep(array $rules): array { $planned = [];'
                . ' foreach ($rules as $r) { $planned[] = $this->planRule(1, $r, null, 1); }'
                . " return ['rules' => \$rules, 'checked' => \$planned]; }"),
            sprintf($conditional, 'planKeep'),
        ];
        foreach (['array_values($rules)', '[...$rules]', '$planned'] as $value) {
            yield 'rules member ' . $value => [
                $through('planRows', 'private function planRows(array $rules): array { $planned = [];'
                    . ' foreach ($rules as $r) { $planned[] = $this->planRule(1, $r, null, 1); }'
                    . ' return ["rules" => ' . $value . ', "checked" => $planned]; }'),
                $value === '$planned' ? '' : sprintf($conditional, 'planRows'),
            ];
        }
        yield 'a method whose collection a function adds to' => [
            $through('planPush', 'private function planPush(array $rules): array { $planned = [];'
                . ' foreach ($rules as $r) { $planned[] = $this->planRule(1, $r, null, 1); }'
                . " array_push(\$planned, \$rules[0]); return ['rules' => \$planned]; }"),
            sprintf($conditional, 'planPush'),
        ];
        yield 'a method whose collection starts in an if' => [
            $through('planSome', 'private function planSome(array $rules): array {'
                . ' if ($rules !== []) { $planned = []; }'
                . ' foreach ($rules as $r) { $planned[] = $this->planRule(1, $r, null, 1); }'
                . " return ['rules' => \$planned]; }"),
            sprintf($conditional, 'planSome'),
        ];
    }

    public function testTheSplitsComparisonTakesTheRulesByValue(): void
    {
        foreach ((new \ReflectionMethod(\Prosper202\Rotator\RuleSplitTime::class, 'changed'))->getParameters() as $parameter) {
            self::assertFalse($parameter->isPassedByReference(), $parameter->getName());
        }
    }

    /** @dataProvider plantedControllers */
    public function testTheControllerScanCatchesEachPlant(string $source, string $problem): void
    {
        $problems = self::controllerProblems($source);
        if ($problem === '') {
            self::assertSame([], $problems);
            return;
        }
        $named = array_filter($problems, static fn (string $p): bool => str_contains($p, $problem));
        self::assertNotSame([], $named, implode("\n", $problems));
    }

    /** @return iterable<string, array{0: string}> */
    public static function plantedFileWrites(): iterable
    {
        yield 'a literal' => ["<?php \$db->query('INSERT INTO 202_rotator_rules_criteria (rule_id) VALUES (1)');"];
        yield 'an interpolated string' => [
            "<?php \$db->query(\"UPDATE 202_rotator_rules SET status = 1 WHERE id = \$id\");",
        ];
        yield 'a string joined across a dot' => [
            "<?php \$db->query('DELETE FROM ' . '202_rotator_rules_criteria WHERE rule_id = ' . \$id);",
        ];
        yield 'a backquoted table' => ["<?php \$sql = 'REPLACE INTO `202_rotator_rules_redirects` SET id = 1';"];
    }

    /** @dataProvider plantedFileWrites */
    public function testTheFileScanReadsEachSpelling(string $source): void
    {
        self::assertNotSame([], self::writes($source));
    }

    public function testTheFileScanLeavesReadsAndOtherTablesAlone(): void
    {
        self::assertSame([], self::writes("<?php \$db->query('SELECT * FROM 202_rotator_rules WHERE id = 1');"));
        self::assertSame([], self::writes("<?php \$db->query('UPDATE 202_rotators SET name = 1');"));
        self::assertSame([], self::writes("<?php // INSERT INTO 202_rotator_rules\n"));
    }

    /**
     * The write statements a source holds, by the token index each string
     * starts at.
     *
     * @return array<int, string>
     */
    private static function writes(string $source): array
    {
        $tokens = self::tokens($source);
        $out = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $string = self::stringAt($tokens, $i);
            if ($string === null) {
                continue;
            }
            [$text, $next] = $string;
            $start = $i;
            while (($tokens[$next] ?? null) === '.') {
                $more = self::stringAt($tokens, $next + 1);
                if ($more === null) {
                    // A variable or call: the rest is not read, and a table
                    // it would name is not seen.
                    break;
                }
                $text .= $more[0];
                $next = $more[1];
            }
            if (preg_match(self::WRITE_HEAD, $text) === 1 && preg_match(self::TABLE, $text) === 1) {
                $out[$start] = $text;
            }
            $i = $next - 1;
        }

        return $out;
    }

    /**
     * The text of the string at $i and the index after it: a literal, or an
     * interpolated string whose interpolations read as a space.
     *
     * @param list<mixed> $tokens
     * @return array{0: string, 1: int}|null
     */
    private static function stringAt(array $tokens, int $i): ?array
    {
        $t = $tokens[$i] ?? null;
        if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
            return [substr($t[1], 1, -1), $i + 1];
        }
        if ($t === '"' || (is_array($t) && $t[0] === T_START_HEREDOC)) {
            $end = $t === '"' ? '"' : T_END_HEREDOC;
            $text = '';
            for ($j = $i + 1; isset($tokens[$j]); $j++) {
                $u = $tokens[$j];
                if ($u === $end || (is_array($u) && $u[0] === $end)) {
                    break;
                }
                $text .= is_array($u) && $u[0] === T_ENCAPSED_AND_WHITESPACE ? $u[1] : ' ';
            }

            return [$text, $j + 1];
        }

        return null;
    }

    /**
     * What is wrong with the controller's writes of a rule, one line each.
     *
     * @return list<string>
     */
    private static function controllerProblems(string $source): array
    {
        $tokens = self::tokens($source);
        $methods = self::methods($tokens);
        // PHP method calls ignore case. Resolve the spelling once for
        // both the call graph and the later plan and bind checks.
        $names = [];
        foreach (array_merge(array_keys($methods), ['prepare', 'bind', 'execute', 'transaction']) as $name) {
            $names[strtolower($name)] = $name;
        }
        foreach ($tokens as $i => $token) {
            $operator = $tokens[$i - 1] ?? null;
            if (is_array($token) && $token[0] === T_STRING && ($tokens[$i + 1] ?? null) === '('
                && is_array($operator) && in_array($operator[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                $tokens[$i][1] = $names[strtolower($token[1])] ?? $token[1];
            }
        }
        $writes = self::writes($source);

        // Each method's own writes and the class's methods it calls.
        $ownWrites = [];
        $calls = [];
        foreach ($methods as $name => $m) {
            $inside = static fn (int $at): bool => $at > $m['open'] && $at < $m['close'];
            $ownWrites[$name] = array_values(array_filter(array_keys($writes), $inside));
            $calls[$name] = array_keys(self::callsIn($tokens, $m['open'], $m['close'], $methods));
        }
        // The time of the split is not a value of the rule: held to its one statement here, and left out of the plan checks.
        $problems = [];
        if (array_map(static fn (int $at): string => $writes[$at], $ownWrites[self::MARK] ?? []) !== [self::MARK_SQL]) {
            $problems[] = self::MARK . '() writes more or less than "' . self::MARK_SQL . '"';
        }
        $ownWrites[self::MARK] = [];
        $reaches = static function (string $from, callable $is) use ($calls): bool {
            $seen = [];
            $queue = [$from];
            while ($queue !== []) {
                $name = array_shift($queue);
                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                if ($is($name)) {
                    return true;
                }
                array_push($queue, ...($calls[$name] ?? []));
            }

            return false;
        };
        $hasOwnWrite = static fn (string $n): bool => ($ownWrites[$n] ?? []) !== [];
        $writer = static fn (string $name): bool => $reaches($name, $hasOwnWrite);
        $checker = static fn (string $name): bool => $reaches($name, static fn (string $n): bool => $n === self::CHECK);

        // The methods that hand back what planRule() returned on every path.
        $producers = [self::CHECK => true];
        do {
            $grew = false;
            foreach ($methods as $name => $m) {
                if (!isset($producers[$name]) && self::returnsPlan($tokens, $m, $producers)) {
                    $producers[$name] = true;
                    $grew = true;
                }
            }
        } while ($grew);

        // A closure's writes, each with the values it takes (null: not read).
        $acts = static function (string $name, array $closure) use ($tokens, $ownWrites, $methods, $writer): array {
            $out = [];
            foreach ($ownWrites[$name] as $at) {
                if ($at > $closure[0] && $at < $closure[1]) {
                    $out[$at] = self::boundValues($tokens, $at, $closure[1]);
                }
            }
            foreach (self::callsIn($tokens, $closure[0], $closure[1], $methods) as $callee => $positions) {
                if ($writer($callee)) {
                    foreach ($positions as $at) {
                        $out[$at] = self::args($tokens, $at + 3);
                    }
                }
            }
            ksort($out);

            return $out;
        };

        foreach ($methods as $name => $m) {
            if (!$m['public']) {
                continue;
            }
            $listed = self::ENTRY_POINTS[$name] ?? null;
            if (!$writer($name)) {
                if ($listed !== null) {
                    $problems[] = "$name is listed and writes no rule: remove it from ENTRY_POINTS";
                }
                continue;
            }
            if ($listed === null) {
                $problems[] = "$name writes a rule and is not listed: "
                    . 'give it planRule() as createRule() has it, and list it';
                continue;
            }
            if (!in_array($name, self::REMOVES, true) && !$reaches($name, static fn (string $n): bool => $n === self::MARK)) {
                $problems[] = "$name writes a rule and never reaches " . self::MARK . '()';
            }
            if ($listed !== 'checked') {
                continue;
            }
            $closure = self::transactionClosure($tokens, $m['open'], $m['close']);
            if ($closure === null) {
                $problems[] = "$name writes a rule outside a transaction() closure";
                continue;
            }
            // Every write it makes, its own or a call's, is in the closure.
            $firstWrite = null;
            foreach ($ownWrites[$name] as $at) {
                if ($at < $closure[0] || $at > $closure[1]) {
                    $problems[] = "$name writes outside its transaction() closure";
                }
                $firstWrite = min($firstWrite ?? $at, $at);
            }
            foreach (self::callsIn($tokens, $m['open'], $m['close'], $methods) as $callee => $positions) {
                if (!$writer($callee)) {
                    continue;
                }
                foreach ($positions as $at) {
                    if ($at < $closure[0] || $at > $closure[1]) {
                        if (!$checker($callee)) {
                            $problems[] = "$name writes outside its transaction() closure (through $callee())";
                        }
                        continue;
                    }
                    $firstWrite = min($firstWrite ?? $at, $at);
                }
            }
            // The check: a statement of the closure assigning a plan to a variable.
            $check = null;
            $plans = [];
            $refused = false;
            foreach (self::callsIn($tokens, $closure[0], $closure[1], $methods) as $callee => $positions) {
                if (!$checker($callee) || $writer($callee)) {
                    continue;
                }
                foreach ($positions as $at) {
                    if (self::depthAt($tokens, $closure[0], $at) !== 1 || !self::startsStatement($tokens, $at)) {
                        continue;
                    }
                    $assigned = ($tokens[$at - 1] ?? null) === '=' ? $tokens[$at - 2][1] : null;
                    // The whole statement is the call: `$rule = $this->planRule(…) ? $payload : [];` assigns the payload.
                    $end = self::expressionEnd($tokens, $at);
                    $whole = ($tokens[$end] ?? null) === ';' && self::isPlan($tokens, $at, $end, $m, $producers, false);
                    if (!isset($producers[$callee])) {
                        $problems[] = "$name checks with $callee(), which does not hand back what planRule()"
                            . ' returned on every path';
                        $refused = true;
                    } elseif ($assigned === null) {
                        $problems[] = "$name drops the plan $callee() returned";
                        $refused = true;
                    } elseif (!$whole) {
                        $problems[] = "$name assigns $assigned more than what $callee() returned:"
                            . ' assign the call alone';
                        $refused = true;
                    } else {
                        $check = min($check ?? $at, $at);
                        $plans[$assigned] = min($plans[$assigned] ?? $at, $at);
                    }
                }
            }
            if ($check === null || $firstWrite === null || $check > $firstWrite) {
                if (!$refused) {
                    $problems[] = "$name writes before a statement of its transaction() closure calls planRule()";
                }
                continue;
            }
            array_push($problems, ...self::planProblems($tokens, $name, $m, $closure, $plans, $acts($name, $closure)));
        }
        // occurrence() reads an argument of the class's own method as read, which holds only while none
        // takes one by reference.
        foreach ($methods as $name => $m) {
            foreach (self::byReference($tokens, $m['open']) as $param) {
                $problems[] = "$name takes $param by reference: a plan handed to it can change without being"
                    . ' named, and this test cannot follow it';
            }
        }
        foreach (self::opaque($tokens) as $o) {
            if ($o['what'] === 'goto') {
                $problems[] = "line {$o['line']} has goto and could skip the plan before a rule write";
            } elseif ($o['name'] === null) {
                $problems[] = "line {$o['line']} has {$o['what']}: a variable can change there without being"
                    . ' named, and this test cannot follow a plan through it';
            }
        }
        foreach (array_keys(self::ENTRY_POINTS) as $name) {
            if (!isset($methods[$name])) {
                $problems[] = "$name is listed and writes no rule: remove it from ENTRY_POINTS";
            }
        }

        return $problems;
    }

    /**
     * What is wrong with how a checked closure's writes use its plans: each
     * write takes its values from a plan assigned above it and not changed
     * since, or from the ids that place it (NOT_PLANNED).
     *
     * @param list<mixed> $tokens
     * @param array{open: int, close: int, public: bool} $m
     * @param array{0: int, 1: int} $closure
     * @param array<string, int> $plans variable => the receiver of the call assigned to it
     * @param array<int, list<array{0: int, 1: int}>|null> $acts write => its values
     * @return list<string>
     */
    private static function planProblems(
        array $tokens,
        string $name,
        array $m,
        array $closure,
        array $plans,
        array $acts
    ): array {
        $problems = [];
        foreach ($plans as $var => $at) {
            if (self::referenced($tokens, $m, $var)) {
                $problems[] = "$name changes $var after planRule() returned it";
                continue;
            }
            for ($i = $m['open']; $i < $closure[1]; $i++) {
                if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE || $tokens[$i][1] !== $var) {
                    continue;
                }
                if ($i > $at && self::occurrence($tokens, $i) !== 'read') {
                    $problems[] = "$name changes $var after planRule() returned it";
                    break;
                }
            }
        }
        foreach ($acts as $at => $values) {
            if ($values === null) {
                $problems[] = "$name writes a rule this test cannot follow the values of:"
                    . ' bind them in a prepare()d statement';
                continue;
            }
            $planned = false;
            $other = null;
            foreach ($values as [$from, $to]) {
                $root = self::valueRoot($tokens, $from, $to);
                if ($root !== null && isset($plans[$root]) && $plans[$root] < $at) {
                    $planned = true;
                } elseif ($root === null || !isset(self::NOT_PLANNED[$root])) {
                    $other ??= self::text($tokens, $from, $to);
                }
            }
            if ($other !== null) {
                $problems[] = "$name writes a rule from $other, not from the plan planRule() returned";
            } elseif (!$planned) {
                $problems[] = "$name writes a rule without the plan planRule() returned";
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Whether every return of a method hands back a plan: a call of a method
     * that does, or a variable that only ever holds plans (accumulates()),
     * alone or as one value of an array.
     *
     * @param list<mixed> $tokens
     * @param array{open: int, close: int, public: bool} $m
     * @param array<string, true> $producers
     */
    private static function returnsPlan(array $tokens, array $m, array $producers): bool
    {
        $returns = 0;
        for ($i = $m['open'] + 1; $i < $m['close']; $i++) {
            $t = $tokens[$i];
            if (is_array($t) && $t[0] === T_FUNCTION) {
                // A closure's returns are its own.
                for ($i++; $i < $m['close'] && $tokens[$i] !== '{'; $i++) {
                }
                $i = self::matching($tokens, $i);
                continue;
            }
            if (!is_array($t) || $t[0] !== T_RETURN) {
                continue;
            }
            $returns++;
            $end = self::expressionEnd($tokens, $i + 1);
            if (!self::isPlan($tokens, $i + 1, $end, $m, $producers, true)) {
                return false;
            }
        }

        return $returns > 0;
    }

    /**
     * Whether the expression from $from to $to (exclusive) is a plan: a call
     * of a producer, or (with $orHolder) a variable that holds only plans or
     * a rule set whose rules entry holds the planned collection.
     *
     * @param list<mixed> $tokens
     * @param array{open: int, close: int, public: bool} $m
     * @param array<string, true> $producers
     */
    private static function isPlan(array $tokens, int $from, int $to, array $m, array $producers, bool $orHolder): bool
    {
        $receiver = $tokens[$from] ?? null;
        $operator = $tokens[$from + 1] ?? null;
        $callee = $tokens[$from + 2] ?? null;
        $called = is_array($operator) && in_array($operator[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
            && is_array($receiver) && in_array(strtolower($receiver[1]), ['$this', 'self', 'static'], true)
            && is_array($callee) && $callee[0] === T_STRING && isset($producers[$callee[1]])
            && ($tokens[$from + 3] ?? null) === '(' && self::closing($tokens, $from + 3) === $to - 1;
        if ($called || !$orHolder) {
            return $called;
        }
        $holds = static fn (int $a, int $b): bool => $b === $a + 1
            && is_array($tokens[$a]) && $tokens[$a][0] === T_VARIABLE
            && self::accumulates($tokens, $m, $tokens[$a][1], $producers);
        if ($holds($from, $to)) {
            return true;
        }
        if (($tokens[$from] ?? null) !== '[' || self::closing($tokens, $from) !== $to - 1) {
            return false;
        }
        $params = self::params($tokens, $m['open']);
        $holder = false;
        foreach (self::elements($tokens, $from + 1, $to - 1) as [$a, $b]) {
            // The writer consumes the rules member. Another member
            // carrying the validated collection does not validate rules.
            if (!is_array($tokens[$a]) || $tokens[$a][0] !== T_CONSTANT_ENCAPSED_STRING
                || !is_array($tokens[$a + 1] ?? null) || $tokens[$a + 1][0] !== T_DOUBLE_ARROW) {
                return false;
            }
            $key = substr($tokens[$a][1], 1, -1);
            $value = $a + 2;
            if (isset($params[self::valueRoot($tokens, $value, $b) ?? ''])) {
                // What the method was given, unchecked, beside the plan.
                return false;
            }
            if ($key === 'rules') {
                if ($holder || !$holds($value, $b)) {
                    return false;
                }
                $holder = true;
            }
        }

        return $holder;
    }

    /**
     * The parameters of the method whose body opens at $open.
     *
     * @param list<mixed> $tokens
     * @return array<string, true>
     */
    private static function params(array $tokens, int $open): array
    {
        $out = [];
        for ($i = $open - 1; $i >= 0 && !(is_array($tokens[$i]) && $tokens[$i][0] === T_FUNCTION); $i--) {
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_VARIABLE) {
                $out[$tokens[$i][1]] = true;
            }
        }

        return $out;
    }

    /**
     * The by-reference parameters of the method whose body opens at $open.
     *
     * @param list<mixed> $tokens
     * @return list<string>
     */
    private static function byReference(array $tokens, int $open): array
    {
        $out = [];
        for ($i = $open - 1; $i >= 0 && !(is_array($tokens[$i]) && $tokens[$i][0] === T_FUNCTION); $i--) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE) {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            if (is_array($before) && $before[0] === T_ELLIPSIS) {
                $before = $tokens[$i - 2] ?? null;
            }
            if (self::isAmpersand($before)) {
                $out[] = $tokens[$i][1];
            }
        }

        return $out;
    }

    /**
     * Where a variable can change without being named in place (CLAUDE.md
     * #22): `&$x` (a reference, by-reference parameter, foreach or use),
     * with the name it holds, and `$$x`, `${…}`, extract(), parse_str(),
     * eval, include and global, which name nothing.
     *
     * @param list<mixed> $tokens
     * @return list<array{at: int, line: int, what: string, name: ?string}>
     */
    private static function opaque(array $tokens): array
    {
        $out = [];
        $operands = [T_VARIABLE, T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING];
        $named = [T_GOTO => 'goto', T_EVAL => 'eval', T_INCLUDE => 'include', T_INCLUDE_ONCE => 'include_once',
            T_REQUIRE => 'require', T_REQUIRE_ONCE => 'require_once', T_GLOBAL => 'global'];
        foreach ($tokens as $i => $t) {
            $next = $tokens[$i + 1] ?? null;
            $prev = $tokens[$i - 1] ?? null;
            $line = is_array($next) ? $next[2] : (is_array($t) ? $t[2] : 0);
            if (self::isAmpersand($t) && is_array($next) && $next[0] === T_VARIABLE) {
                // `$a & $b` is an operator, not a reference.
                $binary = in_array($prev, [')', ']'], true) || (is_array($prev) && in_array($prev[0], $operands, true));
                if (!$binary) {
                    $out[] = ['at' => $i, 'line' => $line, 'what' => '&' . $next[1], 'name' => $next[1]];
                }
            } elseif ($t === '$' && ($next === '{' || (is_array($next) && $next[0] === T_VARIABLE))) {
                $out[] = ['at' => $i, 'line' => $line, 'what' => 'a variable variable', 'name' => null];
            } elseif (is_array($t) && $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $out[] = ['at' => $i, 'line' => $t[2], 'what' => '${', 'name' => null];
            } elseif (is_array($t) && isset($named[$t[0]])) {
                $out[] = ['at' => $i, 'line' => $t[2], 'what' => $named[$t[0]], 'name' => null];
            } elseif (
                is_array($t) && in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                && in_array(strtolower(ltrim($t[1], '\\')), ['extract', 'parse_str'], true)
                && $next === '('
                && !(is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true))
            ) {
                $out[] = ['at' => $i, 'line' => $t[2], 'what' => strtolower(ltrim($t[1], '\\')) . '()', 'name' => null];
            }
        }

        return $out;
    }

    /**
     * Whether a method, its signature included, takes a reference to $var.
     *
     * @param list<mixed> $tokens
     * @param array{open: int, close: int, public: bool} $m
     */
    private static function referenced(array $tokens, array $m, string $var): bool
    {
        $start = $m['open'];
        while ($start > 0 && !(is_array($tokens[$start]) && $tokens[$start][0] === T_FUNCTION)) {
            $start--;
        }
        foreach (self::opaque($tokens) as $o) {
            if ($o['name'] === $var && $o['at'] >= $start && $o['at'] < $m['close']) {
                return true;
            }
        }

        return false;
    }

    /** `&`: PHP 8.1 tokenizes it apart when a variable follows. */
    private static function isAmpersand(mixed $t): bool
    {
        return $t === '&' || (is_array($t) && $t[1] === '&');
    }

    /**
     * Whether a method's variable holds only plans: first set to [] or a plan
     * by a statement directly in the method, after that only appended a plan
     * (`$v[] = $this->planRule(…);`), and otherwise only read.
     *
     * @param list<mixed> $tokens
     * @param array{open: int, close: int, public: bool} $m
     * @param array<string, true> $producers
     */
    private static function accumulates(array $tokens, array $m, string $var, array $producers): bool
    {
        if (self::referenced($tokens, $m, $var)) {
            return false;
        }
        $set = false;
        $planned = false;
        for ($i = $m['open'] + 1; $i < $m['close']; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE || $tokens[$i][1] !== $var) {
                continue;
            }
            $shape = self::occurrence($tokens, $i);
            if ($shape === 'read' && $set) {
                continue;
            }
            $value = $shape === 'append' ? $i + 4 : $i + 2;
            $end = self::expressionEnd($tokens, $value);
            $plan = in_array($shape, ['assign', 'append'], true) && ($tokens[$end] ?? null) === ';'
                && self::isPlan($tokens, $value, $end, $m, $producers, false);
            $direct = self::depthAt($tokens, $m['open'], $i) === 1
                && in_array($tokens[$i - 1] ?? null, [';', '{', '}'], true);
            $none = $tokens[$value] === '[' && $tokens[$value + 1] === ']' && $end === $value + 2;
            if ($shape === 'assign' && !$set && $direct && ($plan || $none)) {
                $set = true;
                $planned = $planned || $plan;
            } elseif ($shape === 'append' && $set && $plan) {
                $planned = true;
            } else {
                return false;
            }
        }

        return $planned;
    }

    /**
     * What the variable at $i is: 'assign' (`$v = …`), 'append'
     * (`$v[] = …`), 'read' (a whole argument of a call, a value of an array
     * that is not assigned to, or what a return hands back, with any index
     * chain), or 'other', which a scan that vouches for the variable refuses.
     *
     * @param list<mixed> $tokens
     */
    private static function occurrence(array $tokens, int $i): string
    {
        $before = $tokens[$i - 1] ?? null;
        $j = $i + 1;
        $indexes = 0;
        $empty = false;
        while (($tokens[$j] ?? null) === '[') {
            $close = self::closing($tokens, $j);
            $empty = $close === $j + 1;
            $indexes++;
            $j = $close + 1;
        }
        $after = $tokens[$j] ?? null;
        $statement = in_array($before, [';', '{', '}'], true);
        if ($after === '=' && !self::isAmpersand($tokens[$j + 1] ?? null) && $statement) {
            if ($indexes === 0) {
                return 'assign';
            }
            if ($indexes === 1 && $empty) {
                return 'append';
            }

            return 'other';
        }
        // A direct value copy cannot modify the plan. A reference has
        // an ampersand immediately before the variable and stays unknown.
        if ($after === ';' && ($before === '=' || (is_array($before) && $before[0] === T_RETURN))) {
            return 'read';
        }
        $interpolated = [T_ENCAPSED_AND_WHITESPACE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
        if ($before === '"' || (is_array($before) && in_array($before[0], $interpolated, true))) {
            return 'read';
        }
        $element = in_array($before, ['(', ',', '['], true) || (is_array($before) && $before[0] === T_DOUBLE_ARROW);
        if (!$element || !in_array($after, [',', ')', ']'], true)) {
            return 'other';
        }
        // The bracket or parenthesis the value is in, and what it is.
        $depth = 0;
        for ($k = $i - 1; $k >= 0; $k--) {
            $t = $tokens[$k];
            if (in_array($t, [')', ']', '}'], true)) {
                $depth++;
            } elseif (self::opens($t)) {
                if ($depth-- === 0) {
                    break;
                }
            }
        }
        $open = $tokens[$k] ?? null;
        $prior = $tokens[$k - 1] ?? null;
        if ($open === '(') {
            // An argument of the class's own method, which takes nothing by reference (opaque());
            // a function's may (sort(), array_push()), and foreach, catch, list or use are not calls.
            $operator = $tokens[$k - 2] ?? null;
            $receiver = $tokens[$k - 3] ?? null;
            // RuleSplitTime::changed() takes its two rules by value (testTheSplitsComparisonTakesTheRulesByValue()).
            if (is_array($prior) && $prior[1] === 'changed' && is_array($operator) && $operator[0] === T_DOUBLE_COLON
                && is_array($receiver) && $receiver[1] === 'RuleSplitTime') {
                return 'read';
            }
            // A plain strlen() reads its argument. Do not extend this
            // exception to other user methods or functions with a different name.
            if (is_array($prior) && in_array($prior[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                && in_array(strtolower($prior[1]), ['strlen', '\strlen'], true)
                && !(is_array($operator) && in_array($operator[0], [
                    T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW,
                ], true))) {
                return 'read';
            }
            $own = is_array($prior) && $prior[0] === T_STRING
                && is_array($operator) && in_array($operator[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
                && is_array($receiver) && in_array(strtolower($receiver[1]), ['$this', 'self', 'static'], true);

            return $own ? 'read' : 'other';
        }
        if ($open === '[') {
            $index = $prior === ']' || $prior === ')' || (is_array($prior) && $prior[0] === T_VARIABLE);
            $assigned = ($tokens[self::closing($tokens, $k) + 1] ?? null) === '=';

            return !$index && !$assigned && !self::inDestructuringTarget($tokens, $k) ? 'read' : 'other';
        }

        return 'other';
    }

    /**
     * Nested targets assign their elements in both foreach and ordinary assignments.
     *
     * @param list<mixed> $tokens
     */
    private static function inDestructuringTarget(array $tokens, int $at): bool
    {
        $depth = 0;
        for ($i = $at - 1; $i >= 0; --$i) {
            $token = $tokens[$i];
            if (in_array($token, [')', ']', '}'], true)) {
                ++$depth;
            } elseif (self::opens($token)) {
                if ($depth > 0) {
                    --$depth;
                } elseif ($token === '{') {
                    break;
                } elseif (($tokens[self::closing($tokens, $i) + 1] ?? null) === '=') {
                    // An outer bracket or list() can own the assignment.
                    return true;
                }
            } elseif ($depth === 0) {
                if ($token === ';') {
                    break;
                }
                if (is_array($token) && $token[0] === T_AS) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The values an own write binds: the write's string is prepare()d into a
     * variable, `$stmt = $this->prepare('INSERT …')`, and the next
     * `$this->bind($stmt, $types, …)` binds them. Null for another shape.
     *
     * @param list<mixed> $tokens
     * @return list<array{0: int, 1: int}>|null
     */
    private static function boundValues(array $tokens, int $at, int $end): ?array
    {
        $is = static fn (int $k, int $id, ?string $text = null): bool => is_array($tokens[$k] ?? null)
            && $tokens[$k][0] === $id && ($text === null || $tokens[$k][1] === $text);
        $prepared = ($tokens[$at - 1] ?? null) === '(' && $is($at - 2, T_STRING, 'prepare')
            && $is($at - 3, T_OBJECT_OPERATOR)
            && $is($at - 4, T_VARIABLE, '$this') && ($tokens[$at - 5] ?? null) === '=' && $is($at - 6, T_VARIABLE)
            && in_array($tokens[$at - 7] ?? null, [';', '{', '}'], true);
        if (!$prepared) {
            return null;
        }
        // The binds describe all values only if the prepared SQL itself
        // consists of literals. An expression can supply a separate value.
        $next = $at;
        while ($is($next, T_CONSTANT_ENCAPSED_STRING)) {
            ++$next;
            if (($tokens[$next] ?? null) !== '.') {
                break;
            }
            ++$next;
        }
        if (($tokens[$next] ?? null) !== ')') {
            return null;
        }
        $stmt = $tokens[$at - 6][1];
        $values = [];
        for ($i = $at; $i < $end; $i++) {
            if (!$is($i, T_VARIABLE, $stmt)) {
                continue;
            }
            // Reassignment in one branch does not end the lifetime of
            // the original statement on another. Require a distinct name.
            // An alias could rebind the same statement. Follow only the
            // known statement operations and refuse an untracked handoff.
            if ($is($i + 1, T_OBJECT_OPERATOR) && ($is($i + 2, T_STRING, 'insert_id')
                || $is($i + 2, T_STRING, 'affected_rows') || $is($i + 2, T_STRING, 'close'))) {
                continue;
            }
            $argument = $is($i - 4, T_VARIABLE, '$this') && $is($i - 3, T_OBJECT_OPERATOR)
                && ($tokens[$i - 1] ?? null) === '(' && in_array($tokens[$i + 1] ?? null, [',', ')'], true);
            if (!$argument || (!$is($i - 2, T_STRING, 'bind') && !$is($i - 2, T_STRING, 'execute'))) {
                return null;
            }
            if ($is($i - 2, T_STRING, 'bind')) {
                $args = self::args($tokens, $i - 1);
                if (count($args) < 3) {
                    return null;
                }
                // Every bind of this statement within the closure.
                array_push($values, ...array_slice($args, 2));
            }
        }

        return $values === [] ? null : $values;
    }

    /**
     * The arguments of the call whose parenthesis opens at $open, each as
     * [first token, end].
     *
     * @param list<mixed> $tokens
     * @return list<array{0: int, 1: int}>
     */
    private static function args(array $tokens, int $open): array
    {
        return self::elements($tokens, $open + 1, self::closing($tokens, $open));
    }

    /**
     * The comma-separated parts from $from to $to (exclusive), at the top
     * level, each as [first token, end].
     *
     * @param list<mixed> $tokens
     * @return list<array{0: int, 1: int}>
     */
    private static function elements(array $tokens, int $from, int $to): array
    {
        $out = [];
        $start = $from;
        for ($i = $from; $i < $to; $i++) {
            if (in_array($tokens[$i], ['(', '[', '{'], true)) {
                $i = self::closing($tokens, $i);
            } elseif ($tokens[$i] === ',') {
                $out[] = [$start, $i];
                $start = $i + 1;
            }
        }
        if ($start < $to) {
            $out[] = [$start, $to];
        }

        return $out;
    }

    /**
     * The variable a value is, with any index chain (`$rule['criteria']`),
     * or null for any other expression.
     *
     * @param list<mixed> $tokens
     */
    private static function valueRoot(array $tokens, int $from, int $to): ?string
    {
        if (!is_array($tokens[$from] ?? null) || $tokens[$from][0] !== T_VARIABLE) {
            return null;
        }
        $i = $from + 1;
        while ($i < $to && $tokens[$i] === '[') {
            $i = self::closing($tokens, $i) + 1;
        }

        return $i === $to ? $tokens[$from][1] : null;
    }

    /**
     * Where the expression starting at $from ends: the first `;`, `,` or
     * closing bracket outside its own brackets.
     *
     * @param list<mixed> $tokens
     */
    private static function expressionEnd(array $tokens, int $from): int
    {
        $n = count($tokens);
        for ($i = $from; $i < $n; $i++) {
            if (in_array($tokens[$i], ['(', '[', '{'], true)) {
                $i = self::closing($tokens, $i);
            } elseif (in_array($tokens[$i], [';', ',', ')', ']', '}'], true)) {
                return $i;
            }
        }

        return $n;
    }

    /**
     * The bracket that closes the `(`, `[` or `{` at $open.
     *
     * @param list<mixed> $tokens
     */
    private static function closing(array $tokens, int $open): int
    {
        $depth = 0;
        $n = count($tokens);
        for ($i = $open; $i < $n; $i++) {
            $t = $tokens[$i];
            if (self::opens($t)) {
                $depth++;
            } elseif (in_array($t, [')', ']', '}'], true) && --$depth === 0) {
                return $i;
            }
        }

        return $n - 1;
    }

    /** Whether a token opens a bracket: `(`, `[`, `{`, or a string's `{$`. */
    private static function opens(mixed $t): bool
    {
        return in_array($t, ['(', '[', '{'], true)
            || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
    }

    /** @param list<mixed> $tokens */
    private static function text(array $tokens, int $from, int $to): string
    {
        $text = '';
        for ($i = $from; $i < $to; $i++) {
            $text .= is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
        }

        return $text;
    }

    /**
     * The class's methods: name => [body open brace, its close, public].
     *
     * @param list<mixed> $tokens
     * @return array<string, array{open: int, close: int, public: bool}>
     */
    private static function methods(array $tokens): array
    {
        $out = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $named = is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_STRING;
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION || !$named) {
                continue;
            }
            $public = true;
            $modifiers = [T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_FINAL, T_ABSTRACT];
            for ($j = $i - 1; $j >= 0 && is_array($tokens[$j]) && in_array($tokens[$j][0], $modifiers, true); $j--) {
                if (in_array($tokens[$j][0], [T_PRIVATE, T_PROTECTED], true)) {
                    $public = false;
                }
            }
            $open = $i + 2;
            while (isset($tokens[$open]) && $tokens[$open] !== '{' && $tokens[$open] !== ';') {
                $open++;
            }
            if (($tokens[$open] ?? null) !== '{') {
                continue;
            }
            $close = self::matching($tokens, $open);
            $out[$tokens[$i + 1][1]] = ['open' => $open, 'close' => $close, 'public' => $public];
        }

        return $out;
    }

    /**
     * The class's methods called between $from and $to, `$this->m(`,
     * `self::m(` or `static::m(`, each with where its receiver is.
     *
     * @param list<mixed> $tokens
     * @param array<string, mixed> $methods
     * @return array<string, list<int>>
     */
    private static function callsIn(array $tokens, int $from, int $to, array $methods): array
    {
        $out = [];
        for ($i = $from; $i < $to; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_STRING || ($tokens[$i + 1] ?? null) !== '(' || !isset($methods[$t[1]])) {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            $receiver = $tokens[$i - 2] ?? null;
            $member = is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
                && is_array($receiver) && $receiver[0] === T_VARIABLE && $receiver[1] === '$this';
            $static = is_array($before) && $before[0] === T_DOUBLE_COLON && is_array($receiver)
                && ($receiver[0] === T_STATIC || ($receiver[0] === T_STRING && strtolower($receiver[1]) === 'self'));
            if ($member || $static) {
                $out[$t[1]][] = $i - 2;
            }
        }

        return $out;
    }

    /**
     * The body of the closure handed to `$this->transaction(` in a method:
     * [its open brace, its close].
     *
     * @param list<mixed> $tokens
     * @return array{0: int, 1: int}|null
     */
    private static function transactionClosure(array $tokens, int $from, int $to): ?array
    {
        for ($i = $from; $i < $to; $i++) {
            $t = $tokens[$i];
            $member = is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_OBJECT_OPERATOR;
            $called = is_array($t) && $t[0] === T_STRING && $t[1] === 'transaction'
                && ($tokens[$i + 1] ?? null) === '(';
            if (!$member || !$called) {
                continue;
            }
            for ($j = $i + 2; $j < $to; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_FUNCTION) {
                    $open = $j;
                    while ($tokens[$open] !== '{') {
                        $open++;
                    }

                    return [$open, self::matching($tokens, $open)];
                }
            }
        }

        return null;
    }

    /**
     * How many blocks deep $at is, counting alternative PHP syntax. One is a
     * statement of the block itself.
     *
     * @param list<mixed> $tokens
     */
    private static function depthAt(array $tokens, int $open, int $at): int
    {
        $depth = 0;
        for ($i = $open; $i < $at; $i++) {
            $t = $tokens[$i];
            // The colon after the complete condition starts a block.
            // Else and elseif stay in the original if block until endif.
            if (is_array($t) && in_array($t[0], [T_IF, T_FOR, T_FOREACH, T_WHILE, T_SWITCH, T_DECLARE], true)
                && ($tokens[$i + 1] ?? null) === '(' && ($tokens[self::closing($tokens, $i + 1) + 1] ?? null) === ':') {
                $depth++;
            } elseif (is_array($t) && in_array($t[0], [T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE], true)) {
                $depth--;
            }
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($t === '}') {
                $depth--;
            }
        }

        return $depth;
    }

    /**
     * Whether the call at $at (its receiver) begins its statement, alone or
     * as the value assigned to a variable: `$this->m(…);` or `$x = $this->m(…);`.
     *
     * @param list<mixed> $tokens
     */
    private static function startsStatement(array $tokens, int $at): bool
    {
        $i = $at - 1;
        if (($tokens[$i] ?? null) === '=' && is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_VARIABLE) {
            $i -= 2;
        }

        return in_array($tokens[$i] ?? null, [';', '{', '}'], true);
    }

    /** @param list<mixed> $tokens */
    private static function matching(array $tokens, int $open): int
    {
        $depth = 0;
        $n = count($tokens);
        for ($i = $open; $i < $n; $i++) {
            $t = $tokens[$i];
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($t === '}' && --$depth === 0) {
                return $i;
            }
        }

        return $n - 1;
    }

    /** @return list<mixed> the tokens, less whitespace and comments */
    private static function tokens(string $source): array
    {
        return array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
    }
}
