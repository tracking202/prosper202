<?php

declare(strict_types=1);

namespace Prosper202\Cpanel;

use P202PanelInstall;
use RuntimeException;

/**
 * Prosper202 from the hosting company's own account at Prosper202: the server's p202-agent is asked, and installs it.
 *
 * cPanel runs this file with its own PHP, so it uses nothing newer than PHP 7.4.
 */
final class PanelAgent
{
    private const STATES = [
        'requested' => 'Waiting to be installed',
        'provisioning' => 'Being installed',
        'verifying' => 'Being checked',
        'active' => 'Running',
        'grace' => 'Running',
        'transferring' => 'Moving to another server',
        'suspended' => 'Stopped by the host',
    ];

    /** @var P202PanelInstall for its way of asking cPanel */
    private $panel;

    public function __construct(P202PanelInstall $panel)
    {
        $this->panel = $panel;
    }

    /** @return array{available: bool, installs: list<array<string, mixed>>, truncated: bool} */
    public function installs(): array
    {
        return self::listOf($this->ask([]));
    }

    public function install(string $domain, string $folder): void
    {
        $domain = strtolower($domain);
        $root = array_change_key_case($this->panel->domains())[$domain] ?? null;
        if ($root === null) {
            throw new RuntimeException('That domain is not one of this account\'s.');
        }
        if (preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/', $folder) !== 1) {
            throw new RuntimeException('Name a folder, with only small letters, digits and dashes.');
        }
        // The agent refuses it too, minutes later and for good: an install keeps the folder it was asked with.
        if (file_exists("{$root}/{$folder}") || is_link("{$root}/{$folder}")) {
            throw new RuntimeException('There is a folder of that name already. Name another.');
        }
        $this->ask(['action' => 'install', 'domain' => $domain, 'folder' => $folder]);
    }

    /** @param string $action "retry" for the step that stopped, "link" for a new link to the first account */
    public function again(string $action, string $deployment): void
    {
        if (preg_match('/\Adep_[0-9a-f]{32}\z/', $deployment) !== 1) {
            throw new RuntimeException('That is not an install of this account.');
        }
        $this->ask(['action' => $action, 'deployment' => $deployment]);
    }

    /**
     * @param array<string, string> $arguments
     * @return array<string, mixed>
     */
    private function ask(array $arguments): array
    {
        $data = $this->panel->call('Prosper202', 'ask', $arguments, 'Asking for Prosper202');

        return self::read(isset($data['answer']) && is_string($data['answer']) ? $data['answer'] : '');
    }

    /**
     * What `p202-agent panel` printed.
     *
     * @return array<string, mixed>
     */
    public static function read(string $answer): array
    {
        $read = json_decode($answer, true);
        if (!is_array($read)) {
            throw new RuntimeException('Prosper202 gave no answer that can be read. Try again in a few minutes.');
        }
        if (isset($read['error'])) {
            $said = $read['error']['message'] ?? null;
            throw new RuntimeException(is_string($said) ? $said : 'Prosper202 refused that.');
        }

        return $read;
    }

    /**
     * @param array<string, mixed> $answer
     * @return array{available: bool, installs: list<array<string, mixed>>, truncated: bool}
     */
    public static function listOf(array $answer): array
    {
        if (!is_bool($answer['available'] ?? null) || !is_array($answer['installs'] ?? null)) {
            throw new RuntimeException('Prosper202 gave no answer that can be read. Try again in a few minutes.');
        }

        return [
            'available' => $answer['available'],
            'installs' => array_values(array_filter($answer['installs'], 'is_array')),
            'truncated' => !empty($answer['truncated']),
        ];
    }

    /** @param array<string, mixed> $install */
    public static function words(array $install): string
    {
        if (!empty($install['can_retry'])) {
            return 'Stopped with a problem';
        }

        return self::STATES[$install['state'] ?? ''] ?? 'Unknown';
    }

    /** @param array<string, mixed> $install Is it on its way, so that the page is worth reading again soon? */
    public static function moves(array $install): bool
    {
        $under = in_array($install['state'] ?? '', ['requested', 'provisioning', 'verifying'], true);

        return empty($install['can_retry']) && ($under || ($install['owner_link']['state'] ?? '') === 'coming');
    }

    /** An address to link to, or "" for anything that is not one. */
    public static function link($address): string
    {
        return is_string($address) && strpos($address, 'https://') === 0 ? $address : '';
    }
}
