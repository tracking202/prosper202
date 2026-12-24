<?php

declare(strict_types=1);

use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthReadiness;
use Prosper202\Conversion\PostbackAuth\PostbackAuthSettings;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackCredential;
use Prosper202\Conversion\PostbackAuth\SavedPostback;
use Prosper202\Conversion\PostbackAuth\SavedPostbackProblem;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\Http\PostedId;

/**
 * Setup › Postback / Pixel's saved postbacks (Prosper202\Conversion\PostbackAuth\
 * SavedPostback): the list, and the forms that make, change, rotate and delete
 * one and apply the account's setting to them. get_postback.php checks the
 * form token and the permission before p202_saved_postbacks_save() runs.
 */

const P202_SAVED_POSTBACKS_PAGE = 'tracking202/setup/get_postback.php';

/** The setting's name, as Account › API Integrations writes it. */
function p202_postback_mode_label(PostbackAuthMode $mode): string
{
    return match ($mode) {
        PostbackAuthMode::OFF => 'Not required',
        PostbackAuthMode::TOKEN => 'Token or signature',
        PostbackAuthMode::SIGNED => 'Signed postbacks only',
    };
}

/** @return array{mode: string, own: bool, name: string} what a postback's settings form shows and a save is held to */
function p202_saved_postback_shown(?SavedPostback $p): array
{
    return ['mode' => $p === null ? '' : $p->mode->value, 'own' => $p !== null && $p->modeIsOwn, 'name' => $p === null ? '' : $p->name];
}

/**
 * What the apply form shows: the account's mode and every postback's.
 *
 * @param list<SavedPostback> $postbacks
 * @return array<string, mixed>
 */
function p202_saved_postbacks_shown(PostbackAuthMode $mode, array $postbacks): array
{
    return ['mode' => $mode->value, 'postbacks' => array_map(
        static fn (SavedPostback $p): array => [$p->id, $p->mode->value, $p->modeIsOwn],
        $postbacks
    )];
}

/**
 * A posted form, saved, and the redirect that says what became of it.
 *
 * @param array<array-key, mixed> $post
 */
function p202_saved_postbacks_save(\mysqli $db, int $userId, int $actorId, array $post): never
{
    $conn = new Connection($db);
    $store = new SavedPostbackStore($conn);
    $now = time();
    $id = PostedId::read($post['postback_id'] ?? null);
    $back = static function (string $kind, string $text, ?int $open = null, string $at = 'saved-postbacks'): never {
        p202_account_flash($kind, $text);
        p202_account_redirect(P202_SAVED_POSTBACKS_PAGE . ($open === null ? '' : '?postback=' . $open) . '#' . $at);
    };
    $gone = static fn (): never => $back('bad', 'That saved postback is not here any more; nothing was changed.');
    $action = $post['postback_action'] ?? null;
    if (in_array($action, ['update', 'rotate', 'delete'], true) && $id === null) {
        $gone();
    }
    $mode = $post['mode'] ?? null;
    $chosen = is_string($mode) ? PostbackAuthMode::tryFrom($mode) : null;
    if (in_array($action, ['create', 'update'], true) && ($chosen === null && $mode !== 'account')) {
        $back('bad', 'Choose what this postback must carry; nothing was saved.', $action === 'update' ? $id : null);
    }
    $name = is_string($post['name'] ?? null) ? $post['name'] : '';
    try {
        switch ($action) {
            case 'create':
                $made = $store->create($userId, $name, $chosen, $actorId, 'page', $now);
                $back('ok', $made->name . ' was saved. These URLs are its own: give them to one sender.', $made->id, 'your-urls');
                // no break: $back() never returns
            case 'update':
                p202_account_require_shown($db, $userId, 'saved_postback', static fn (): array => p202_saved_postback_shown($store->find($userId, (int) $id, $now)),
                    P202_SAVED_POSTBACKS_PAGE . '?postback=' . $id . '#saved-postback');
                $was = $store->find($userId, (int) $id, $now) ?? $gone();
                // Only a choice that differs from what the page showed changes the mode.
                $own = $chosen !== null && !($was->modeIsOwn && $was->mode === $chosen) ? $chosen : null;
                $follow = $chosen === null && $was->modeIsOwn;
                $saved = $store->update($userId, (int) $id, $name, $own, $now, $follow) ?? $gone();
                $back('ok', $saved->name . ' was saved: ' . lcfirst(p202_postback_mode_label($saved->mode))
                    . ($saved->modeIsOwn ? ', set for this postback alone.' : ', from your account\'s setting.'), $saved->id, 'saved-postback');
                // no break
            case 'rotate':
                $hours = ['0' => 0, '24' => 24, '168' => 168, '720' => 720];
                $grace = $post['grace_hours'] ?? null;
                $credential = is_string($post['credential'] ?? null) ? PostbackCredential::tryFrom($post['credential']) : null;
                if ($credential === null || !is_string($grace) || !isset($hours[$grace])) {
                    $back('bad', 'Choose how long the old one keeps working: not at all, a day, a week or 30 days.', $id, 'saved-postback');
                }
                $saved = $store->rotate($userId, (int) $id, $credential, $hours[$grace] * 3600, $actorId, 'page', $now) ?? $gone();
                $settings = $store->shown($saved, $now)['settings'];
                // One that could not be read was not kept, whatever the grace.
                $kept = $credential === PostbackCredential::TOKEN ? $settings->previousTokenValidUntil($now) : $settings->previousSecretValidUntil($now);
                $what = $credential === PostbackCredential::TOKEN ? 'token' : 'signing secret';
                $back('ok', $saved->name . ' has a new ' . $what . '; the old one ' . ($kept === null ? 'stopped working. '
                    : 'keeps working until ' . date('M j, Y g:i a', $kept) . '. ')
                    . ($credential === PostbackCredential::TOKEN ? 'Give its sender the URLs again.' : 'Give the new one to the server that signs.')
                    . ' No other postback changed.', $saved->id, 'saved-postback');
                // no break
            case 'delete':
                if (!$store->delete($userId, (int) $id, $actorId, 'page', $now)) {
                    $gone();
                }
                $back('ok', 'The saved postback was deleted. Requests whose URL still names it are refused.');
                // no break
            case 'apply':
                $override = [];
                foreach (is_array($post['override'] ?? null) ? $post['override'] : [] as $posted) {
                    $override[] = PostedId::read($posted) ?? $back('bad', 'That is not one of your saved postbacks; nothing was changed.');
                }
                p202_account_require_shown($db, $userId, 'saved_postbacks_apply', static fn (): array => p202_saved_postbacks_shown(
                    (new PostbackAuthStore($conn))->mode($userId, $now),
                    $store->all($userId, $now)
                ), P202_SAVED_POSTBACKS_PAGE . '#saved-postbacks');
                $done = $store->applyAccountMode($userId, $override, false, $now);
                $names = static fn (array $list): string => implode(', ', array_map(static fn (SavedPostback $p): string => $p->name, $list));
                $back('ok', p202_postback_mode_label($done['mode']) . ': '
                    . ($done['changed'] === [] ? 'no postback needed changing.' : 'now applies to ' . $names($done['changed']) . '.')
                    . ($done['leftAlone'] === [] ? '' : ' Left alone, set individually: ' . $names($done['leftAlone']) . '.'));
                // no break
            default:
                $back('bad', 'That form was not understood; nothing was changed. Reload the page and try again.');
        }
    } catch (SavedPostbackProblem $problem) {
        $back('bad', 'Nothing was saved. ' . $problem->getMessage(), $id);
    } catch (\Throwable $error) {
        error_log(p202UncaughtLogLine('Setup › Postback / Pixel: a saved postback could not be saved', $error));
        $back('bad', 'That could not be confirmed as saved just now. Check what this page shows before trying again.', $id);
    }
}

/** The switch the postback took from its account, said in a few words, or ''. */
function p202_saved_postback_switch(PostbackAuthSettings $s, int $now): string
{
    if ($s->switchHeld($now)) {
        return 'the token was due ' . date('M j, Y', (int) $s->switchAhead()) . ' and is on hold until a week of its requests all carry it';
    }

    return $s->switchAhead() === null ? '' : 'the token is required from ' . date('M j, Y', $s->switchAhead());
}

/** @param list<SavedPostback> $postbacks */
function p202_saved_postbacks_list(array $postbacks, ?int $open, string $base, bool $mayManage, int $now): string
{
    if ($postbacks === []) {
        return '<p class="text-body-secondary mb-0">None yet. The URLs above carry your account\'s token, which every sender then shares.</p>';
    }
    $page = $base . P202_SAVED_POSTBACKS_PAGE;
    $out = '<ul class="p202-list" id="saved-postback-list">';
    foreach ($postbacks as $p) {
        $switch = p202_saved_postback_switch($p->requirement(), $now);
        $out .= '<li class="p202-list__item' . ($p->id === $open ? ' is-active' : '') . '" data-saved-postback="' . $p->id . '">'
            . '<span class="p202-list__name">' . p202_setup_e($p->name) . '</span>'
            . '<span class="p202-pill ' . ($p->mode === PostbackAuthMode::OFF ? 'p202-pill--warn' : 'p202-pill--good') . '">'
            . p202_setup_e(p202_postback_mode_label($p->mode)) . '</span>'
            . '<span class="p202-list__actions">'
            . '<a class="p202-list__action" href="' . p202_setup_e($page . '?postback=' . $p->id . '#your-urls') . '">its URLs</a>'
            . ($mayManage ? '<a class="p202-list__action" href="' . p202_setup_e($page . '?postback=' . $p->id . '#saved-postback') . '">edit</a>' : '')
            . '<a class="p202-list__action" href="' . p202_setup_e($base . 'tracking202/setup/inbound_log.php?postback_id=' . $p->id) . '">requests</a>'
            . '</span><span class="p202-list__meta">' . p202_setup_e(($p->modeIsOwn ? 'set individually' : 'from your account\'s setting')
                . ($switch === '' ? '' : '; ' . $switch)) . '</span></li>';
    }

    return $out . '</ul>';
}

/** The options of a postback's setting: the account's, or one of its own. */
function p202_saved_postback_mode_select(string $id, PostbackAuthMode $account, ?SavedPostback $p): string
{
    $followed = $p !== null && !$p->modeIsOwn;
    $options = ['account' => 'Your account\'s setting (' . p202_postback_mode_label($followed ? $p->mode : $account)
        . ($followed && $p->mode !== $account ? ', until you apply the change to ' . p202_postback_mode_label($account) : '') . ')'];
    foreach (PostbackAuthMode::cases() as $mode) {
        $options[$mode->value] = p202_postback_mode_label($mode);
    }

    return '<select class="form-select" id="' . p202_setup_e($id) . '" name="mode">'
        . p202_setup_options($options, $p === null || $followed ? 'account' : $p->mode->value) . '</select>';
}

function p202_saved_postback_new_form(string $page, string $token, PostbackAuthMode $account): string
{
    return '<form method="post" action="' . p202_setup_e($page) . '" id="new-postback">' . p202_setup_token_field($token)
        . '<input type="hidden" name="postback_action" value="create">'
        . '<label class="form-label" for="new_postback_name">New postback for</label>'
        . '<div class="d-flex gap-2"><input class="form-control" type="text" id="new_postback_name" name="name" required maxlength="'
        . SavedPostbackStore::MAX_NAME . '" placeholder="The network\'s name">'
        . '<button class="btn btn-primary" type="submit">Save</button></div>'
        . '<details class="p202-disclosure mt-2" data-p202-remember="setup-saved-postback-advanced"><summary>Advanced'
        . ' <span class="p202-disclosure__hint">what it must carry</span></summary><div class="p202-disclosure__body">'
        . '<label class="form-label" for="new_postback_mode">Its requests must carry</label>'
        . p202_saved_postback_mode_select('new_postback_mode', $account, null) . '</div></details></form>';
}

/**
 * One postback's own settings: its name and mode, its signing secret, the
 * two rotations, and its removal.
 *
 * @param array{settings: PostbackAuthSettings, unreadable: list<PostbackCredential>} $shown
 * @param array<string, mixed>|null $ready PostbackAuthReadiness::forPostback(), null when it could not be read
 */
function p202_saved_postback_panel(SavedPostback $p, array $shown, ?array $ready, PostbackAuthMode $account, string $page, string $token, int $now): string
{
    $e = p202_setup_e(...);
    $hidden = '<input type="hidden" name="postback_id" value="' . $p->id . '">';
    $settings = $shown['settings'];
    $out = '<section class="p202-panel" id="saved-postback"><div class="p202-panel__head"><h2 class="p202-panel__title">' . $e($p->name) . '</h2>'
        . '<p class="p202-panel__sub">Its own setting, token and signing secret.</p></div><div class="p202-panel__body">';
    $days = PostbackAuthReadiness::WINDOW_DAYS;
    $out .= '<p data-saved-postback-ready="' . match ($ready['safe_to_require_token'] ?? null) { true => 'yes', false => 'no', null => 'unknown' } . '">' . $e(match (true) {
        $ready === null => 'What its requests carried could not be read just now.',
        $ready['requests'] === 0 => 'No request has named it in the last ' . $days . ' days.',
        $ready['without_credentials'] > 0 => number_format($ready['without_credentials']) . ' of the ' . number_format($ready['requests']) . ' requests that named it in the last '
            . $days . ' days came without its token or a signature' . ($p->mode === PostbackAuthMode::OFF ? '; requiring the token would refuse them.' : ', and were refused.'),
        $ready['safe_to_require_token'] === true => 'Every request that named it in the last ' . $days . ' days (' . number_format($ready['requests']) . ') carried its token or a signature.',
        default => 'What every request that named it carried in the last ' . $days . ' days cannot be confirmed.',
    }) . '</p>';
    $out .= '<form method="post" action="' . $e($page) . '" class="mb-4" data-p202-confirm="'
        . $e('Save this postback? Requests that name it and do not carry what you chose are refused from now on.') . '">' . p202_setup_token_field($token) . $hidden
        . p202_account_shown_field('saved_postback', p202_saved_postback_shown($p)) . '<input type="hidden" name="postback_action" value="update">'
        . '<div class="mb-3"><label class="form-label" for="postback_name">Name</label><input class="form-control" type="text" id="postback_name" name="name" required maxlength="'
        . SavedPostbackStore::MAX_NAME . '" value="' . $e($p->name) . '"></div>'
        . '<div class="mb-3"><label class="form-label" for="postback_mode">Its requests must carry</label>' . p202_saved_postback_mode_select('postback_mode', $account, $p) . '</div>'
        . '<button class="btn btn-secondary" type="submit">Save</button></form>';
    foreach ([
        [PostbackCredential::TOKEN, 'Token', $settings->token, $settings->previousTokenValidUntil($now), 'Its URLs carry it.'],
        [PostbackCredential::SIGNING_SECRET, 'Signing secret', $settings->secret, $settings->previousSecretValidUntil($now), 'The key of p202_sig, for a server that signs; never put it in a URL.'],
    ] as [$credential, $title, $value, $previous, $what]) {
        $id = 'postback_grace_' . $credential->value;
        $out .= '<div class="mb-4"><p class="mb-1"><strong>' . $e($title) . '</strong> <span class="text-body-secondary">' . $e($what) . '</span></p>'
            . ($value === null
                ? '<p class="text-danger mb-1">It cannot be opened, so every request that presents it is refused. Rotate it to make a new one.</p>'
                : '<p class="mb-1"><code data-saved-postback-' . $e(str_replace('_', '-', $credential->value)) . '>' . $e($value) . '</code></p>')
            . ($previous === null ? '' : '<p class="mb-1 text-body-secondary">' . $e('The one it replaced works until ' . date('M j, Y g:i a', $previous) . '.') . '</p>')
            . '<form method="post" action="' . $e($page) . '" data-p202-confirm="' . $e('Replace the ' . lcfirst($title) . ' of ' . $p->name . '? No other postback changes.') . '">' . p202_setup_token_field($token) . $hidden
            . '<input type="hidden" name="postback_action" value="rotate"><input type="hidden" name="credential" value="' . $credential->value . '">'
            . '<label class="form-label" for="' . $id . '">The old one keeps working</label><div class="d-flex gap-2">'
            . '<select class="form-select" id="' . $id . '" name="grace_hours"><option value="168" selected>for 7 days</option><option value="24">for 1 day</option>'
            . '<option value="720">for 30 days</option><option value="0">not at all (it leaked)</option></select>'
            . '<button class="btn btn-secondary" type="submit">Rotate</button></div></form></div>';
    }

    return $out . '<form method="post" action="' . $e($page) . '" data-p202-confirm="' . $e('Delete ' . $p->name . '? Every request whose URL names it is refused from then on.') . '">'
        . p202_setup_token_field($token) . $hidden . '<input type="hidden" name="postback_action" value="delete"><button class="btn btn-outline-danger" type="submit">Delete this postback</button></form></div></section>';
}

/**
 * "Apply to all postbacks": which would change, and which were set
 * individually and stay as they are unless ticked.
 *
 * @param list<SavedPostback> $postbacks
 */
function p202_saved_postbacks_apply_form(PostbackAuthSettings $account, array $postbacks, string $page, string $token): string
{
    $e = p202_setup_e(...);
    $label = p202_postback_mode_label($account->mode);
    $change = $own = [];
    foreach ($postbacks as $p) {
        if ($p->mode === $account->mode && $p->requirement()->switchAhead() === $account->switchAhead()) {
            continue;
        }
        if ($p->modeIsOwn) {
            $own[] = $p;
        } else {
            $change[] = $p;
        }
    }
    $out = '<details class="p202-disclosure mt-3" id="apply-to-all"' . ($change === [] ? '' : ' open') . '><summary>Apply your account\'s setting to all'
        . ' <span class="p202-disclosure__hint">' . $e($label) . '</span></summary><div class="p202-disclosure__body">';
    if ($change === [] && $own === []) {
        return $out . '<p class="mb-0">' . $e('Every saved postback is already at ' . $label . '.') . '</p></div></details>';
    }
    $out .= '<form method="post" action="' . $e($page) . '">' . p202_setup_token_field($token)
        . p202_account_shown_field('saved_postbacks_apply', p202_saved_postbacks_shown($account->mode, $postbacks))
        . '<input type="hidden" name="postback_action" value="apply">'
        . '<p id="apply-changes">' . $e($change === [] ? 'None would change by itself.'
            : 'Would change to ' . $label . ': ' . implode(', ', array_map(static fn (SavedPostback $p): string => $p->name, $change)) . '.') . '</p>';
    if ($own !== []) {
        $out .= '<fieldset class="mb-3" id="apply-left-alone"><legend class="form-label">Set individually, so left alone unless you tick them</legend>';
        foreach ($own as $p) {
            $out .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="override[]" value="' . $p->id . '" id="override_' . $p->id . '">'
                . '<label class="form-check-label" for="override_' . $p->id . '">' . $e($p->name . ' (' . p202_postback_mode_label($p->mode) . ')') . '</label></div>';
        }
        $out .= '</fieldset>';
    }

    return $out . '<button class="btn btn-secondary" type="submit">Apply</button></form></div></details>';
}
