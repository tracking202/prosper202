<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Controllers\PpcNetworkVariablesController;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Setup\LinkAssistant;
use Prosper202\Setup\SetupTemplates;

/**
 * `template` of POST /campaigns/setup: a traffic source and a network of
 * SetupTemplates, and what they fill in of the setup's parts.
 *
 * What the request sends wins: a part it names is used as it is, and a field
 * it sends is left alone. A part the template fills in whole takes the
 * account's own record of that name when there is one, unchanged, so a second
 * setup makes no second "Google Ads"; two of that name are refused, since
 * nothing says which is meant.
 */
final class CampaignSetupTemplate
{
    /** The most variables a setup's new traffic source takes. */
    public const MAX_VARIABLES = 50;

    /** The offer URLs of a campaign that a click can be sent to. */
    private const URLS = ['aff_campaign_url', 'aff_campaign_url_2', 'aff_campaign_url_3', 'aff_campaign_url_4', 'aff_campaign_url_5'];

    /** The most ids a refusal lists. */
    private const LISTED = 5;

    /** @var list<string> the parts filled in whole */
    private array $whole = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<array{name: string, parameter: string, placeholder: string}> */
    private array $missing = [];

    private bool $sendsVariables = false;

    private function __construct(public readonly ?string $source, public readonly ?string $network)
    {
    }

    /** @param array<array-key, mixed> $payload the setup's body */
    public static function read(array $payload): self
    {
        $known = [
            'source' => array_keys(SetupTemplates::sources()),
            'network' => array_keys(SetupTemplates::networks()),
        ];
        $sent = $payload['template'] ?? null;
        PayloadKeys::refuse(PayloadKeys::objectErrors($payload, 'template', array_keys($known), 'a template',
            static function (array $template) use ($known, $sent): array {
                $errors = [];
                foreach ($known as $side => $keys) {
                    if (isset($template[$side]) && !in_array($template[$side], $keys, true)) {
                        $errors[$side] = 'There is no such template. The ' . $side . 's are ' . implode(', ', $keys)
                            . ' (GET /setup/templates says what each fills in)';
                    }
                }
                if (array_diff_key((array) $sent, $known) === [] && !isset($template['source']) && !isset($template['network'])) {
                    $errors[''] = 'Name a source, a network or both (GET /setup/templates lists them)';
                }

                return $errors;
            }));
        $template = $sent ?? [];

        return new self($template['source'] ?? null, $template['network'] ?? null);
    }

    /**
     * The parts with what the template fills in. $errors gains the offer URLs
     * it cannot put the click id in.
     *
     * @param array<string, mixed> $parts
     * @param array<string, string> $errors
     * @return array<string, mixed>
     */
    public function fill(array $parts, array &$errors): array
    {
        $this->sendsVariables = isset($parts['ppc_network']['variables']);
        if ($this->source !== null) {
            $source = SetupTemplates::sources()[$this->source];
            $body = ['ppc_network_name' => $source['name'], 'variables' => $source['variables']];
            $account = $parts['ppc_account'];
            if (is_array($parts['ppc_network'])) {
                $parts['ppc_network'] += $body;
            } elseif ($parts['ppc_network'] === null && !is_int($account) && !isset($account['ppc_network_id'])) {
                $parts['ppc_network'] = $body;
                $this->whole[] = 'ppc_network';
            }
            if ($account === null) {
                $parts['ppc_account'] = ['ppc_account_name' => $source['name'] . ' account'];
                $this->whole[] = 'ppc_account';
            }
        }
        if ($this->network !== null && is_array($parts['campaign'])) {
            if ($parts['aff_network'] === null) {
                $parts['aff_network'] = ['aff_network_name' => SetupTemplates::networks()[$this->network]['name']];
                $this->whole[] = 'aff_network';
            }
            $parts['campaign'] = $this->withClickId($parts['campaign'], $errors);
        }

        return $parts;
    }

    /**
     * A new campaign's offer URLs with [[subid]] in the network's parameter,
     * where the parameter is missing or empty. A value the request sent there
     * stays, and is warned of when the click id does not reach the network.
     *
     * @param array<array-key, mixed> $campaign
     * @param array<string, string> $errors
     * @return array<array-key, mixed>
     */
    private function withClickId(array $campaign, array &$errors): array
    {
        $network = SetupTemplates::networks()[(string) $this->network];
        $param = $network['click_id_parameter'];
        foreach (self::URLS as $field) {
            $url = $campaign[$field] ?? null;
            // Anything but text is the campaign's own field check to refuse.
            if (!is_string($url) || trim($url) === '' || self::carries($url)) {
                $this->warnOf($field, $url);
                continue;
            }
            if ($param === null) {
                $errors["campaign.$field"] = 'Put ' . LinkAssistant::TOKEN . ' in the link parameter ' . $network['name']
                    . ' sends back as ' . $network['subid'] . ': ask your network which one that is, since '
                    . $network['name'] . '\'s page does not say';
                continue;
            }
            $placed = LinkAssistant::placeParameter($url, $param);
            if ($placed !== null && $placed['action'] !== 'replace') {
                $campaign[$field] = $placed['url'];
                continue;
            }
            $this->warnOf($field, $url);
        }

        return $campaign;
    }

    /**
     * What an existing campaign's offer URLs leave out; they are not changed.
     *
     * @param array<string, mixed> $record
     */
    public function campaignNamed(array $record): void
    {
        foreach ($this->network === null ? [] : self::URLS as $field) {
            $this->warnOf($field, $record[$field] ?? null);
        }
    }

    private static function carries(string $url): bool
    {
        return stripos($url, LinkAssistant::TOKEN) !== false;
    }

    private function warnOf(string $field, mixed $url): void
    {
        if (!is_string($url) || trim($url) === '') {
            return;
        }
        $network = SetupTemplates::networks()[(string) $this->network];
        $param = $network['click_id_parameter'];
        $sent = $param === null ? null : LinkAssistant::placeParameter($url, $param);
        if ($param === null ? self::carries($url) : $sent !== null && self::carries((string) $sent['previous'])) {
            return;
        }
        $this->warnings[] = "$field does not send the click id where {$network['name']} returns it as {$network['subid']}, so its"
            . ' conversions will not find their clicks: put ' . LinkAssistant::TOKEN . ' in '
            . ($param === null ? 'the link parameter your network names for it' : $param);
    }

    /** Whether the request lists variables of its own for its traffic source. */
    public function sendsVariables(): bool
    {
        return $this->sendsVariables;
    }

    /** Whether $part is looked up by its name before it is made. */
    public function looksUp(string $part): bool
    {
        return $part === 'ppc_network' || in_array($part, $this->whole, true);
    }

    /**
     * Holds the account's other setups back until this one ends, so two sent
     * together make one traffic source. Run before the transaction's first
     * plain read.
     */
    public function lock(Connection $conn, int $userId): void
    {
        $this->rows($conn, 'SELECT user_id FROM 202_users WHERE user_id = ? FOR UPDATE', 'i', [$userId]);
    }

    /**
     * The account's record a part is, instead of a new one: the one of the
     * template's name, or null when there is none. A traffic source the
     * request named itself is refused when there is one of that name.
     *
     * @param array<array-key, mixed> $body the part
     */
    public function existing(string $part, array $body, Connection $conn, int $userId, int $sourceId): ?int
    {
        $limit = ' LIMIT ' . (self::LISTED + 1);
        [$rows, $what] = match ($part) {
            'ppc_network' => [is_string($body['ppc_network_name'] ?? null) ? $this->rows($conn, 'SELECT ppc_network_id AS id FROM 202_ppc_networks'
                . ' WHERE user_id = ? AND ppc_network_name = ? AND ppc_network_deleted = 0 ORDER BY ppc_network_id' . $limit, 'is', [$userId, $body['ppc_network_name']]) : [],
                'traffic source'],
            'aff_network' => [$this->rows($conn, 'SELECT aff_network_id AS id FROM 202_aff_networks'
                . ' WHERE user_id = ? AND aff_network_name = ? AND aff_network_deleted = 0 ORDER BY aff_network_id' . $limit, 'is', [$userId, $body['aff_network_name']]),
                'category'],
            'ppc_account' => [$this->rows($conn, 'SELECT ppc_account_id AS id FROM 202_ppc_accounts'
                . ' WHERE user_id = ? AND ppc_network_id = ? AND ppc_account_deleted = 0 ORDER BY ppc_account_id' . $limit, 'ii', [$userId, $sourceId]),
                'account on this traffic source'],
        };
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        if ($ids === []) {
            return null;
        }
        $whole = in_array($part, $this->whole, true);
        if ($whole && count($ids) === 1) {
            return $ids[0];
        }
        $listed = implode(', ', array_slice($ids, 0, self::LISTED)) . (count($ids) > self::LISTED ? ', …' : '');
        throw new ValidationException('Validation failed', [$part => $whole
            ? "You have more than one $what" . ($part === 'ppc_account' ? '' : ' of this name') . " ({$part}_id $listed): send the id of the one to use"
            : "You have a $what of this name already ({$part}_id $listed): send its id to use it, or another name for a new one"]);
    }

    /** Notes which of the template's tokens a traffic source that was there already does not have. */
    public function sourceUsed(int $sourceId, Connection $conn, int $userId): void
    {
        if ($this->source === null || $sourceId === 0) {
            return;
        }
        $have = array_column($this->rows($conn, 'SELECT v.placeholder FROM 202_ppc_network_variables v'
            . ' JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id'
            . ' WHERE v.ppc_network_id = ? AND n.user_id = ? AND v.deleted = 0', 'ii', [$sourceId, $userId]), 'placeholder');
        $source = SetupTemplates::sources()[$this->source];
        foreach ($source['variables'] as $variable) {
            if (!in_array($variable['placeholder'], $have, true)) {
                $this->missing[] = $variable;
            }
        }
        if ($this->missing !== []) {
            $this->warnings[] = "Traffic source $sourceId was there already and was not changed. It lacks these {$source['name']} variables: "
                . implode(', ', array_column($this->missing, 'name')) . ". Add the ones you want to it (POST /ppc-networks/$sourceId/variables)";
        }
    }

    /**
     * What the answer says of the template; null when the request named none.
     *
     * @return array{source: ?string, network: ?string, missing_variables: list<array<string, string>>, warnings: list<string>}|null
     */
    public function answer(): ?array
    {
        return $this->source === null && $this->network === null ? null : [
            'source' => $this->source,
            'network' => $this->network,
            'missing_variables' => $this->missing,
            'warnings' => $this->warnings,
        ];
    }

    /**
     * Why the variables of a setup's new traffic source are refused.
     *
     * @param array<array-key, mixed> $body
     * @return array<string, string>
     */
    public static function variableErrors(array $body): array
    {
        if (is_array($body['variables'] ?? null) && count($body['variables']) > self::MAX_VARIABLES) {
            return ['variables' => 'At most ' . self::MAX_VARIABLES . ' variables; this has ' . count($body['variables'])];
        }

        return PayloadKeys::listErrors($body, 'variables', PpcNetworkVariablesController::FIELDS, 'a variable',
            static fn (array $variable): array => PpcNetworkVariablesController::errors($variable));
    }

    /**
     * @param list<int|string> $values
     * @return list<array<string, mixed>>
     */
    private function rows(Connection $conn, string $sql, string $types, array $values): array
    {
        try {
            $stmt = $conn->prepareWrite($sql);
            $conn->bind($stmt, $types, $values);

            return $conn->fetchAll($stmt);
        } catch (QueryException $e) {
            throw new DatabaseException('Campaign setup lookup failed', $e);
        }
    }
}
