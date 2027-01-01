<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\LookupOptions;
use Api\V3\Support\PayloadKeys;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthReadiness;
use Prosper202\Conversion\PostbackAuth\PostbackCredential;
use Prosper202\Conversion\PostbackAuth\PostbackReference;
use Prosper202\Conversion\PostbackAuth\SavedPostback;
use Prosper202\Conversion\PostbackAuth\SavedPostbackProblem;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;

/**
 * Saved postbacks as REST (/conversions/postbacks), what Setup › Postback /
 * Pixel saves: each has a name, an id its URL carries (p202_postback), a
 * mode, a URL token and a signing secret of its own. The account's setting
 * (PostbackAuthController) is the default for a new one and what a URL
 * naming none follows.
 *
 * Held to what /conversions/postback-auth asks, reads included. The list
 * leaves the credentials out; one postback's answer carries them.
 */
final class SavedPostbacksController
{
    /** The mode a body names to take the account's instead of one of its own. */
    public const ACCOUNT = 'account';

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /** @return array{data: list<array<string, mixed>>, max_per_account: int} */
    public function list(?int $now = null): array
    {
        $postbacks = LookupOptions::skipInitialization()
            ? $this->store()->storedList($this->userId)
            : $this->store()->all($this->userId, $now);

        return [
            'data' => array_map(self::summary(...), $postbacks),
            'max_per_account' => SavedPostbackStore::MAX_PER_ACCOUNT,
        ];
    }

    /** @return array{data: array<string, mixed>} */
    public function get(int $id, ?int $now = null): array
    {
        $now ??= time();

        return ['data' => $this->shape($this->postback($id, $now), $now)];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function create(array $payload, ?int $now = null): array
    {
        PayloadKeys::refuseUnknown($payload, ['name', 'mode'], 'a saved postback');
        [$name, $mode] = self::fields($payload, true);
        $now ??= time();
        $made = $this->refusingProblems(fn (): SavedPostback => $this->store()->create($this->userId, (string) $name, $mode, $this->userId, 'api', $now));

        return $this->afterWrite($made, $now);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function update(int $id, array $payload, ?int $now = null): array
    {
        PayloadKeys::refuseUnknown($payload, ['name', 'mode'], 'a saved postback');
        [$name, $mode, $follow] = self::fields($payload, false);
        $now ??= time();
        $written = $this->refusingProblems(fn (): ?SavedPostback => $this->store()->update($this->userId, $id, $name, $mode, $now, $follow));

        return $this->afterWrite($written ?? throw self::notFound($id), $now);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function rotate(int $id, array $payload, ?int $now = null): array
    {
        PayloadKeys::refuseUnknown($payload, PostbackAuthController::ROTATION_KEYS, 'a postback credential rotation');
        [$credential, $grace] = PostbackAuthController::rotation($payload);
        $now ??= time();
        $written = $this->store()->rotate($this->userId, $id, $credential, $grace, $this->userId, 'api', $now);

        return $this->afterWrite($written ?? throw self::notFound($id), $now);
    }

    /** @return array{data: array<string, mixed>} */
    public function readiness(int $id, ?int $now = null): array
    {
        $now ??= time();
        $postback = $this->postback($id, $now);

        return ['data' => ['postback_id' => $postback->id, 'name' => $postback->name, 'mode' => $postback->mode->value]
            + (new PostbackAuthReadiness(new Connection($this->db)))->forPostback($postback, $now)];
    }

    public function delete(int $id, ?int $now = null): void
    {
        if (!$this->store()->delete($this->userId, $id, $this->userId, 'api', $now ?? time())) {
            throw self::notFound($id);
        }
    }

    /** @return array{data: array<string, mixed>} */
    public function deletePreview(int $id, ?int $now = null): array
    {
        return ['data' => [
            'dry_run' => true,
            'action' => 'delete',
            'resource' => 'postbacks',
            'mode' => 'soft',
            'record' => self::summary($this->postback($id, $now ?? time())),
            'cascade' => [],
            'effect' => 'Every request whose URL names it is refused from then on, and its token and signing secret are erased.',
        ]];
    }

    /**
     * POST /conversions/postbacks/apply-mode: the account's mode on every
     * saved postback not set individually; those that are, are answered under
     * left_alone and changed only when override_ids names them.
     *
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function applyMode(array $payload, bool $dryRun, ?int $now = null): array
    {
        PayloadKeys::refuseUnknown($payload, ['override_ids'], 'applying the account\'s mode');
        $ids = array_key_exists('override_ids', $payload) ? $payload['override_ids'] : [];
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > SavedPostbackStore::MAX_PER_ACCOUNT
            || array_filter($ids, static fn (mixed $id): bool => !is_int($id) || $id < 1) !== []) {
            throw new ValidationException('Invalid override_ids', ['override_ids' => 'A list of postback ids (whole numbers, from'
                . ' GET /conversions/postbacks), at most ' . SavedPostbackStore::MAX_PER_ACCOUNT
                . ': the postbacks set individually that should follow the account again.']);
        }
        $plan = $this->refusingProblems(fn (): array => $this->store()->applyAccountMode($this->userId, $ids, $dryRun, $now ?? time()));

        return ['data' => [
            'dry_run' => $dryRun,
            'mode' => $plan['mode']->value,
            'changed' => array_map(self::before(...), $plan['changed']),
            'left_alone' => array_map(self::before(...), $plan['leftAlone']),
            'already' => array_map(self::before(...), $plan['already']),
        ]];
    }

    /**
     * An answer as an Idempotency-Key records it (PostbackAuthController::withoutCredentials()).
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    public static function withoutCredentials(array $answer): array
    {
        return PostbackAuthController::withoutCredentials($answer);
    }

    /**
     * A recorded answer with the postback as it is now, credentials included;
     * as recorded, without them, once it has been deleted.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    public function withCredentials(array $answer, ?int $now = null): array
    {
        $id = $answer['data']['postback_id'] ?? null;
        if (!is_int($id)) {
            throw new \UnexpectedValueException('The recorded answer names no postback');
        }
        $now ??= time();
        try {
            $postback = $this->store()->find($this->userId, $id, $now);
            if ($postback !== null) {
                $answer['data'] = $this->shape($postback, $now);
            }
        } catch (\Throwable $e) {
            throw self::written($id, $e);
        }

        return $answer;
    }

    /**
     * What a list, a preview and the apply answers say of one: no credential.
     *
     * @return array<string, mixed>
     */
    public static function summary(SavedPostback $p): array
    {
        return [
            'postback_id' => $p->id,
            'public_id' => $p->publicId,
            'parameter' => PostbackReference::PARAMETER,
            'name' => $p->name,
            'mode' => $p->mode->value,
            // false: the mode came from the account's setting, and apply-mode moves it.
            'mode_set_individually' => $p->modeIsOwn,
            'token_required_from' => $p->tokenRequiredFrom,
            'created_at' => $p->createdAt,
            'updated_at' => $p->updatedAt,
        ];
    }

    /** @return array{postback_id: int, name: string, mode: string, mode_set_individually: bool} */
    private static function before(SavedPostback $p): array
    {
        return ['postback_id' => $p->id, 'name' => $p->name, 'mode' => $p->mode->value, 'mode_set_individually' => $p->modeIsOwn];
    }

    /** @return array<string, mixed> */
    private function shape(SavedPostback $p, int $now): array
    {
        $shown = $this->store()->shown($p, $now);
        $auth = PostbackAuthController::shape($shown['settings'], $now);
        // The account's answer mints credentials anew; a postback's wait for a rotation, which this names.
        unset($auth['mode'], $auth['token_required_from'], $auth['recovered'], $auth['parameter']);

        return self::summary($p) + [
            'unreadable' => array_map(static fn (PostbackCredential $c): string => $c->value, $shown['unreadable']),
            'token_parameter' => \Prosper202\Conversion\PostbackAuth\PostbackToken::PARAMETER,
        ] + $auth;
    }

    /**
     * The name, the mode, and whether the postback is to follow the account's (mode "account").
     *
     * @param array<string, mixed> $payload
     * @return array{0: string|null, 1: PostbackAuthMode|null, 2: bool}
     */
    private static function fields(array $payload, bool $creating): array
    {
        $errors = [];
        $name = $payload['name'] ?? null;
        if (($creating || array_key_exists('name', $payload)) && !is_string($name)) {
            $errors['name'] = 'A name of 1 to ' . SavedPostbackStore::MAX_NAME . ' characters, such as the network that will call this postback.';
        }
        $mode = null;
        $follow = ($payload['mode'] ?? null) === self::ACCOUNT;
        if (array_key_exists('mode', $payload) && !$follow) {
            $mode = is_string($payload['mode']) ? PostbackAuthMode::tryFrom($payload['mode']) : null;
            if ($mode === null) {
                $errors['mode'] = 'One of ' . implode(', ', PostbackAuthMode::values()) . ' for its own, or ' . self::ACCOUNT
                    . ' to take the account\'s (GET /conversions/postback-auth)' . ($creating ? ', as leaving it out does.' : '.');
            }
        }
        if (!$creating && $payload === []) {
            $errors['name'] = 'Send name, mode or both: there is nothing to change.';
        }
        if ($errors !== []) {
            throw new ValidationException('Invalid saved postback', $errors);
        }

        return [is_string($name) ? $name : null, $mode, $follow];
    }

    /** @return array{data: array<string, mixed>} */
    private function afterWrite(SavedPostback $postback, int $now): array
    {
        try {
            return ['data' => $this->shape($postback, $now)];
        } catch (\Throwable $e) {
            throw self::written($postback->id, $e);
        }
    }

    private static function written(int $id, \Throwable $e): WriteCommittedException
    {
        return new WriteCommittedException('saved postback', $e, 'Saved postback ' . $id . ' was written, but could not be read back.'
            . ' Read it with GET /conversions/postbacks/' . $id . ' rather than sending this again.', ['postback_id' => $id]);
    }

    /**
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private function refusingProblems(callable $write): mixed
    {
        try {
            return $write();
        } catch (SavedPostbackProblem $problem) {
            throw new ValidationException('Invalid saved postback', [$problem->field => $problem->getMessage()]);
        }
    }

    private function postback(int $id, int $now): SavedPostback
    {
        $postback = LookupOptions::skipInitialization()
            ? $this->store()->findStored($this->userId, $id)
            : $this->store()->find($this->userId, $id, $now);

        return $postback ?? throw self::notFound($id);
    }

    private static function notFound(int $id): NotFoundException
    {
        return new NotFoundException('Saved postback ' . $id . ' is not yours, or it was deleted; GET /conversions/postbacks lists yours.');
    }

    private function store(): SavedPostbackStore
    {
        return new SavedPostbackStore(new Connection($this->db));
    }
}
