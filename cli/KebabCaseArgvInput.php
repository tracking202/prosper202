<?php

declare(strict_types=1);

namespace P202Cli;

use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;

/**
 * argv with every long option name read in kebab-case, so the snake_case
 * spelling the options had before still works. Only the name is rewritten,
 * never a value, and nothing after a bare "--". A separate value token is
 * left alone: ArgvInput never takes a token that starts with "-" as a value.
 *
 * An alias in ALIASES names its option on a command that has the option and
 * no option of the alias's own name (app:link's --campaign-id is its own).
 * Both names on one command line are refused, never resolved by order.
 */
final class KebabCaseArgvInput extends ArgvInput
{
    /** @var array<string, string> alias => option, the UI's names for the API's */
    public const array ALIASES = ['category-id' => 'aff-network-id', 'campaign-id' => 'aff-campaign-id'];

    /** @var list<string> the kebab-cased tokens, without the application name */
    private array $given;

    /** @param list<string>|null $argv the application name first, as in $_SERVER['argv'] */
    public function __construct(?array $argv = null, ?InputDefinition $definition = null)
    {
        $argv = self::kebabCaseOptionNames(array_values($argv ?? $_SERVER['argv'] ?? []));
        $this->given = array_slice($argv, 1);
        parent::__construct($argv, $definition);
    }

    public function bind(InputDefinition $definition): void
    {
        $this->setTokens(self::aliasedOptionNames($this->given, $definition));
        parent::bind($definition);
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     * @throws InvalidOptionException
     */
    public static function aliasedOptionNames(array $tokens, InputDefinition $definition): array
    {
        $given = [];
        foreach ($tokens as $i => $token) {
            if ($token === '--') {
                break;
            }
            if (!str_starts_with($token, '--')) {
                continue;
            }
            $equals = strpos($token, '=');
            $name = $equals === false ? substr($token, 2) : substr($token, 2, $equals - 2);
            $given[$name] = true;
            $option = self::ALIASES[$name] ?? null;
            if ($option !== null && $definition->hasOption($option) && !$definition->hasOption($name)) {
                $tokens[$i] = OptionName::flag($option) . ($equals === false ? '' : substr($token, $equals));
            }
        }
        foreach (self::ALIASES as $alias => $option) {
            $aliased = $definition->hasOption($option) && !$definition->hasOption($alias);
            if ($aliased && isset($given[$alias], $given[$option])) {
                throw new InvalidOptionException(OptionName::flag($alias) . ' and ' . OptionName::flag($option)
                    . ' name the same option: give it once.');
            }
        }

        return $tokens;
    }

    /**
     * @param list<string> $argv the application name first
     * @return list<string>
     */
    public static function kebabCaseOptionNames(array $argv): array
    {
        foreach ($argv as $i => $token) {
            if ($i === 0) {
                continue;
            }
            if ($token === '--') {
                break;
            }
            if (!str_starts_with($token, '--')) {
                continue;
            }
            $equals = strpos($token, '=');
            $name = $equals === false ? substr($token, 2) : substr($token, 2, $equals - 2);
            $argv[$i] = OptionName::flag($name) . ($equals === false ? '' : substr($token, $equals));
        }

        return $argv;
    }
}
