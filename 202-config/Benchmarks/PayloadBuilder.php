<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * The one place a tool's exact figures become what is sent. The page's
 * preview, the API's preview and the sender all call contribution() (held
 * by PreviewIsThePayloadTest), so what a person is shown is what goes.
 *
 * Every field goes through its rule: a price becomes a band, a ratio is
 * rounded to its grid, and a figure that fits no band or grid, a figure the
 * definition does not name, or one it names that is missing, is refused
 * with the field's path (ValueRefused). Nothing is defaulted.
 */
final class PayloadBuilder
{
    /** The contract's body limit. */
    public const MAX_BODY_BYTES = 65536;
    /** The only encoding the contract accepts in this phase. */
    public const ENCODING = 'plain-v1';

    private function __construct()
    {
    }

    /**
     * The bucketed group fields and values of $figures. The figures must be
     * exactly the definition's: each field's source figure, each gate and
     * days_of_data; a key it does not name is refused as figures.<key>, one
     * it names that is missing as the field's name.
     *
     * @param array<string, mixed> $figures the source's window figures
     * @return array{group: array<string, mixed>, values: array<string, mixed>} each in the definition's order
     * @throws ValueRefused
     */
    public static function bucket(Definition $definition, array $figures): array
    {
        $known = [ContributionSource::DAYS_OF_DATA => true];
        foreach ([...$definition->groupFields(), ...$definition->fields()] as $field) {
            $known[$field->from] = true;
        }
        foreach ($definition->gates() as $gate) {
            $known[$gate] = true;
        }
        foreach (array_keys($figures) as $key) {
            if (!isset($known[(string) $key])) {
                throw new ValueRefused('figures.' . $key, 'is not a figure ' . $definition->tool() . ' reads');
            }
        }
        $out = ['group' => [], 'values' => []];
        foreach (['group' => $definition->groupFields(), 'values' => $definition->fields()] as $part => $fields) {
            foreach ($fields as $field) {
                if (!array_key_exists($field->from, $figures)) {
                    throw new ValueRefused($field->name, 'its figure ' . $field->from . ' is missing');
                }
                $out[$part][$field->name] = $field->rule->bucket($figures[$field->from], $field->name);
            }
        }
        $definition->refuseImpossible($out['values']);

        return $out;
    }

    /**
     * The definition's own group fields of $figures, bucketed as a
     * contribution would carry them, or null while a group figure is not
     * known (a young account's first customers, a kind not picked). For
     * reading the benchmark of a cell before there is enough to send.
     *
     * @param array<string, mixed> $figures
     * @return array<string, mixed>|null
     * @throws ValueRefused when a known figure fits no band or choice
     */
    public static function groupOf(Definition $definition, array $figures): ?array
    {
        $out = [];
        foreach ($definition->groupFields() as $field) {
            if (!array_key_exists($field->from, $figures) || $figures[$field->from] === null) {
                return null;
            }
            $out[$field->name] = $field->rule->bucket($figures[$field->from], $field->name);
        }

        return $out;
    }

    /** Whether the window's figures are enough to send: the common days of data, then the definition's gates. */
    public static function enough(Definition $definition, array $figures): bool
    {
        $days = $figures[ContributionSource::DAYS_OF_DATA] ?? null;

        return is_int($days) && $days >= ContributionSource::MINIMUM_DAYS && $definition->meetsMinimum($figures);
    }

    /**
     * The contribution of $figures for $period, as sent.
     *
     * @param array<string, mixed> $figures
     * @throws ValueRefused
     */
    public static function contribution(
        Definition $definition,
        array $figures,
        string $period,
        Group $group,
        string $contributorId,
        bool $replaces = false
    ): ContributionPayload {
        if (!Period::isPeriod($period)) {
            throw new ValueRefused('contribution.period', 'must be a period written YYYY-H1 or YYYY-H2');
        }
        if (!ContributorId::isId($contributorId)) {
            throw new ValueRefused('contributor_id', 'must be 32 lower-case hex characters');
        }
        $bucketed = self::bucket($definition, $figures);
        $fullGroup = [...$group->toArray(), ...$bucketed['group']];
        $json = self::encode([
            'contributor_id' => $contributorId,
            'contribution' => [
                'tool' => $definition->tool(),
                'version' => $definition->version(),
                'period' => $period,
                'encoding' => self::ENCODING,
                'replaces' => $replaces,
                'group' => $fullGroup,
                'values' => $bucketed['values'],
            ],
        ]);

        return new ContributionPayload($definition->tool(), $definition->version(), $period, $fullGroup, $bucketed['values'], $json);
    }

    /**
     * The numeric fields a release publishes for a definition, as dotted
     * paths (wear_by_age.0-13): the contract's F, and the keys of a read's
     * stats.
     *
     * @return list<string>
     */
    public static function statFields(Definition $definition): array
    {
        $paths = [];
        foreach ($definition->fields() as $field) {
            array_push($paths, ...self::numericPaths($field->rule, $field->name));
        }

        return $paths;
    }

    /** @return list<string> */
    private static function numericPaths(Rule\Rule $rule, string $path): array
    {
        if ($rule instanceof Rule\Nullable) {
            return self::numericPaths($rule->inner, $path);
        }
        if ($rule instanceof Rule\Keyed) {
            $paths = [];
            foreach ($rule->keys as $key => $inner) {
                array_push($paths, ...self::numericPaths($inner, $path . '.' . $key));
            }

            return $paths;
        }

        return $rule instanceof Rule\Grid ? [$path] : [];
    }

    /**
     * The /read body without identity, for a contributor's cell.
     *
     * @param array<string, mixed> $group business_type, region and the definition's group fields
     */
    public static function readRequest(Definition $definition, string $contributorId, array $group): string
    {
        if (!ContributorId::isId($contributorId)) {
            throw new ValueRefused('contributor_id', 'must be 32 lower-case hex characters');
        }

        return self::encode([
            'contributor_id' => $contributorId,
            'tool' => $definition->tool(),
            'version' => $definition->version(),
            'group' => $group,
        ], false);
    }

    /** The /delete body without identity: one tool, or null for every tool. */
    public static function deletion(string $contributorId, ?string $tool): string
    {
        if (!ContributorId::isId($contributorId)) {
            throw new ValueRefused('contributor_id', 'must be 32 lower-case hex characters');
        }

        return self::encode(['contributor_id' => $contributorId, 'tool' => $tool]);
    }

    /**
     * The request body: the identity block, then the payload's own bytes.
     * $payloadJson is spliced in unchanged, so the body carries exactly what
     * the sent log holds.
     *
     * @param array<string, mixed> $identity
     */
    public static function body(array $identity, string $payloadJson): string
    {
        if (!str_starts_with($payloadJson, '{') || json_decode($payloadJson) === null) {
            throw new \InvalidArgumentException('The payload is not a JSON object.');
        }
        $rest = ltrim(substr($payloadJson, 1));
        $body = '{"identity":' . self::encode($identity, false) . ($rest === '}' ? '}' : ",\n    " . $rest);
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new \LengthException('The body is ' . strlen($body) . ' bytes, over the 64KB limit.');
        }

        return $body;
    }

    /** @param array<string, mixed> $data */
    private static function encode(array $data, bool $pretty = true): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

        return json_encode($data, $pretty ? $flags | JSON_PRETTY_PRINT : $flags);
    }
}
