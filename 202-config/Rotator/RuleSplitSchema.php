<?php

declare(strict_types=1);

namespace Prosper202\Rotator;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\RotatorTables;

/** Repair the redirector rules' tables on installs stamped 1.9.82 before a rule kept when its split was set. */
final class RuleSplitSchema
{
    private const INDEXES = [
        '202_rotators' => 'user_id',
        '202_rotator_rules' => 'rotator_id',
        '202_rotator_rules_criteria' => 'rule_id',
        '202_rotator_rules_redirects' => 'rule_id',
    ];

    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        $conn = new Connection($db);
        try {
            $conn->prepareWrite('SELECT split_set_at FROM 202_rotator_rules LIMIT 0')->close();
            foreach (self::INDEXES as $table => $index) {
                if ($conn->fetchOne($conn->prepareWrite("SHOW INDEX FROM $table WHERE Key_name = '$index'")) === null) {
                    return true;
                }
            }
        } catch (\Throwable $error) {
            if (Connection::isMysqlError($error, 1054, '') || Connection::isMysqlError($error, 1146, '')) {
                return true;
            }
            throw $error;
        }

        return false;
    }

    /** Add the missing column and indexes while the caller holds the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        if (!self::needsRepair($db)) {
            return true;
        }
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        foreach ([RotatorTables::rotators(), RotatorTables::rotatorRules(), RotatorTables::rotatorRulesCriteria(), RotatorTables::rotatorRulesRedirects()] as $definition) {
            if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
                \_upgrade_note('Could not repair the redirector rules table ' . $definition->tableName);

                return false;
            }
        }

        return !self::needsRepair($db);
    }
}
