<?php

declare(strict_types=1);

namespace Prosper202\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\Cast\String_ as StringCast;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids casting a request value to a string, the text sibling of
 * ForbidNumericCastOfRequestParamRule.
 *
 * CLAUDE.md #4: (string) of a posted value reads a list (`name[]=x`) as
 * "Array", and with `?? ''` a missing field as an empty one. LTV Settings
 * stored an integration's provider as "array" this way. A value is read
 * exactly, a list refused in the page's own words (LTV pages:
 * p202_ltv_posted_text()); the pages that predate this are listed in
 * phpstan-baseline.neon by count, and the counts only shrink.
 *
 * Reported: (string) and strval() of an element of a request superglobal
 * ($_GET, $_POST, $_REQUEST, $_COOKIE) anywhere, and, in files under the
 * tree's `api/` directory, of $params or $queryParams, at any depth and with
 * or without a `?? default` after it, as the numeric rule reads them; not
 * where the value is known not to be a list (inside is_string() or
 * is_scalar()). Not seen: a value copied into another variable first, or
 * interpolated into a string ("{$_GET['a']}"), which converts it the same
 * way.
 *
 * @implements Rule<Node>
 */
final class ForbidStringCastOfRequestParamRule implements Rule
{
    /** Variables that hold a request's input wherever they are read. */
    private const SUPERGLOBALS = ['_GET', '_POST', '_REQUEST', '_COOKIE'];

    /** The router's names for the query string, read only in api/. */
    private const API_ARRAYS = ['params', 'queryParams'];

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $cast = self::castOf($node);
        if ($cast === null) {
            return [];
        }
        $inApi = self::inApiTree($scope->getFile());
        [$subject, $how] = $cast;
        $name = self::requestParameter($subject, $inApi ? [...self::API_ARRAYS, ...self::SUPERGLOBALS] : self::SUPERGLOBALS);
        // A value already checked to be one (is_string(), is_scalar()) cannot be a list.
        if ($name === null || $scope->getType($subject)->isArray()->no()) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Request value %s is read with %s, which makes a list "Array" and, with a default, a missing '
                . 'field an empty one. Check is_string() and refuse anything else in the page\'s own words '
                . '(LTV pages: p202_ltv_posted_text()). (CLAUDE.md #4)',
                $name,
                $how
            ))
                ->identifier('prosper202.stringCastOfRequestParam')
                ->line($subject->getStartLine())
                ->build(),
        ];
    }

    /** @return array{Expr, string}|null the cast expression and how it is cast */
    private static function castOf(Node $node): ?array
    {
        if ($node instanceof StringCast) {
            return [$node->expr, '(string)'];
        }
        if ($node instanceof FuncCall && $node->name instanceof Name && $node->getArgs() !== []) {
            if ($node->name->toLowerString() === 'strval') {
                return [$node->getArgs()[0]->value, 'strval()'];
            }
        }

        return null;
    }

    /**
     * "$_POST['name']" when the expression is an element of one of $arrays
     * (through `?? default`), else null.
     *
     * @param list<string> $arrays
     */
    private static function requestParameter(Expr $expr, array $arrays): ?string
    {
        while ($expr instanceof Coalesce) {
            $expr = $expr->left;
        }
        if (!$expr instanceof ArrayDimFetch) {
            return null;
        }
        $keys = [];
        $root = $expr;
        while ($root instanceof ArrayDimFetch) {
            $dim = $root->dim;
            $keys[] = $dim instanceof String_ ? "['" . $dim->value . "']" : ($dim instanceof LNumber ? '[' . $dim->value . ']' : '[…]');
            $root = $root->var;
        }
        if (!$root instanceof Variable || !is_string($root->name) || !in_array($root->name, $arrays, true)) {
            return null;
        }

        return '$' . $root->name . implode('', array_reverse($keys));
    }

    /** @var array<string, bool> directory => whether it is inside an api/ tree */
    private static array $apiDirs = [];

    /**
     * Inside the `api/` directory of a Prosper202 tree: an ancestor named
     * api with a 202-config/ beside it (as the sibling rules read it).
     */
    private static function inApiTree(string $file): bool
    {
        $start = dirname(str_replace('\\', '/', $file));
        if (isset(self::$apiDirs[$start])) {
            return self::$apiDirs[$start];
        }
        $found = false;
        for ($dir = $start; $dir !== dirname($dir); $dir = dirname($dir)) {
            if (basename($dir) === 'api' && is_dir(dirname($dir) . '/202-config')) {
                $found = true;
                break;
            }
        }

        return self::$apiDirs[$start] = $found;
    }
}
