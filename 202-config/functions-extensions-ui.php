<?php

declare(strict_types=1);

use Prosper202\Database\Connection;
use Prosper202\Extension\UiSlots;
use Prosper202\Report\CampaignDataMask;

/**
 * Where an extension's pages appear. Each is an iframe of
 * 202-account/extension-frame.php, which holds the extension's own page in a
 * second, sandboxed one. Shown to people who may see campaign data: what the
 * extension shows comes from the account's records.
 */

/**
 * The signed-in account's pages for one slot; [] when it has none, or when
 * they cannot be read, which is logged: a page of this install never fails
 * for an extension.
 *
 * @return list<array{extension: string, installation_id: int, publisher: string, signed: bool, origin: string,
 *     slot: string, title: string, path: string, version: int, height: int}>
 */
function p202_extension_slots(string $slot): array
{
    global $db, $userObj;
    static $read = [];

    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if (
        $userId < 1 || isset($_SESSION['publisher']) || !$db instanceof \mysqli
        || !is_object($userObj) || CampaignDataMask::hidden()
    ) {
        return [];
    }
    if (!isset($read[$userId])) {
        try {
            $read[$userId] = UiSlots::ofAccount(new Connection($db), $userId, time());
        } catch (\Throwable $e) {
            $read[$userId] = [];
            // Before 1.9.83's upgrade there is no table, and nothing to show.
            if (!Connection::isMysqlError($e, 1146, "doesn't exist")) {
                error_log('p202: the extensions of user ' . $userId . ' could not be read for ' . $slot . ': ' . $e->getMessage());
            }
        }
    }

    return array_values(array_filter($read[$userId], static fn (array $one): bool => $one['slot'] === $slot));
}

/**
 * The frame for one slot.
 *
 * @param array{extension: string, slot: string, title: string, height: int} $slot
 * @param array<string, int> $context
 */
function p202_extension_frame(array $slot, array $context = []): string
{
    $src = get_absolute_url() . '202-account/extension-frame.php?'
        . http_build_query(['extension' => $slot['extension'], 'slot' => $slot['slot']] + $context);
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

    return '<iframe class="p202-extension-frame" src="' . $e($src) . '" title="' . $e($slot['title']) . '" height="'
        . (int) $slot['height'] . '" loading="lazy"></iframe>';
}

/**
 * Every extension's panel for a slot that sits inside a page, '' when there is none.
 *
 * @param array<string, int> $context
 */
function p202_extension_panels(string $slot, array $context = []): string
{
    $html = '';
    foreach (p202_extension_slots($slot) as $one) {
        $html .= '<section class="p202-panel mb-4"><div class="p202-panel__head"><h2 class="p202-panel__title">'
            . htmlspecialchars($one['title'], ENT_QUOTES, 'UTF-8') . '</h2>' . p202_extension_byline($one) . '</div>'
            . '<div class="p202-panel__body">' . p202_extension_frame($one, $context) . '</div></section>';
    }

    return $html;
}

/** @param array{publisher: string, signed: bool} $slot */
function p202_extension_byline(array $slot): string
{
    return '<span class="p202-panel__sub">extension by ' . htmlspecialchars($slot['publisher'], ENT_QUOTES, 'UTF-8')
        . ($slot['signed'] ? '' : ', unsigned') . '</span>';
}

/**
 * A page of its own for one extension (its menu entry, its report tab), or
 * what to do when the account has no such page.
 */
function p202_extension_page(string $slot, string $extension): void
{
    $found = null;
    foreach (p202_extension_slots($slot) as $one) {
        if ($one['extension'] === $extension) {
            $found = $one;
        }
    }
    if ($found === null) {
        http_response_code(404);
        template_top('Extension');
        echo '<div class="p202-empty"><i class="bi bi-puzzle p202-empty__icon"></i>'
            . '<strong class="p202-empty__title">This extension has no page here</strong>'
            . '<div>It may have been turned off or removed. An administrator can see it in My Account › Extensions.</div></div>';
        template_bottom();

        return;
    }
    template_top($found['title']);
    echo '<div class="p202-page-header"><div class="p202-page-header__icon"><i class="bi bi-puzzle"></i></div>'
        . '<div class="p202-page-header__text"><h1 class="p202-page-header__title">' . htmlspecialchars($found['title'], ENT_QUOTES, 'UTF-8')
        . '</h1><p class="p202-page-header__desc">' . p202_extension_byline($found) . '</p></div></div>'
        . p202_extension_frame($found);
    template_bottom();
}
