<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * The one place a tool's exact figures become what is sent. The page's
 * preview, the API's preview and the sender all call contribution() (held
 * by PreviewIsThePayloadTest), so what a person is shown is what goes.
 *
 * Every field goes through its rule: an amount or count becomes a band, a
 * ratio is rounded to its grid, and a figure that fits no band or grid, a
 * figure the definition does not name, or one it names that is missing, is
 * refused with the field's path (ValueRefused). Nothing is defaulted.
 */
final class PayloadBuilder
{
    /** The contract's body limit. */
    public const MAX_BODY_BYTES = 65536;

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $figures the source's month figures
     * @return array<string, mixed> the bucketed values, by field name, in the definition's order
     * @throws ValueRefused
     */
    public static function values(Definition $definition, array $figures): array
    {
        $fields = $definition->fields();
        $from = [];
        foreach ($fields as $field) {
            $from[$field->from] = $field->name;
        }
        foreach (array_keys($figures) as $key) {
            if (!isset($from[(string) $key])) {
                throw new ValueRefused('figures.' . $key, 'is not a figure ' . $definition->tool() . ' sends');
            }
        }
        $values = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field->from, $figures)) {
                throw new ValueRefused($field->name, 'its figure ' . $field->from . ' is missing');
            }
            $values[$field->name] = $field->rule->bucket($figures[$field->from], $field->name);
        }
        $definition->refuseImpossible($values);

        return $values;
    }

    /**
     * The contribution of $figures for $month, as sent.
     *
     * @param array<string, mixed> $figures
     * @throws ValueRefused
     */
    public static function contribution(
        Definition $definition,
        array $figures,
        string $month,
        Group $group,
        string $contributorId,
        bool $replaces = false
    ): ContributionPayload {
        if (!Month::isMonth($month)) {
            throw new ValueRefused('contribution.month', 'must be a month written YYYY-MM');
        }
        if (!ContributorId::isId($contributorId)) {
            throw new ValueRefused('contributor_id', 'must be 32 lower-case hex characters');
        }
        $values = self::values($definition, $figures);
        $json = self::encode([
            'contributor_id' => $contributorId,
            'contribution' => [
                'tool' => $definition->tool(),
                'version' => $definition->version(),
                'month' => $month,
                'replaces' => $replaces,
                'group' => $group->toArray(),
                'values' => $values,
            ],
        ]);

        return new ContributionPayload($definition->tool(), $definition->version(), $month, $values, $json);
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
