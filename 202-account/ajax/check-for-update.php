<?php
declare(strict_types=1);
include_once(str_repeat("../", 2).'202-config/connect.php');

use Prosper202\Update\ReleaseFeed;

AUTH::require_user();

// The feed can take five seconds, and every other request of this browser
// waits for an open session: it is closed while the feed is asked.
session_write_close();
$session = session_id();
$due = static fn (): bool => !isset($_SESSION['next_update_check']) || time() > $_SESSION['next_update_check'];
$answer = null;
if ($due()) {
    $answer = ReleaseFeed::fresh($_SESSION['release_feed'] ?? null, time())
        ?? ReleaseFeed::answer(@getData('https://my.tracking202.com/api/v2/premium-p202/version', 5, 3), time());
}

withWritableSession(static function () use ($session, $due, $answer): void {
    if (session_id() !== $session) {
        // Signed out meanwhile: strict mode began a session here, whose cookie
        // would replace the one the browser holds now. Nothing is stored in it.
        session_abort();
        header_remove('Set-Cookie');
        return;
    }
    // Asked again: a snooze posted meanwhile stands.
    $_SESSION['show_update_check'] = $answer !== null && $due();
    if ($answer !== null) {
        $_SESSION['release_feed'] = $answer;
        $_SESSION['update_needed'] = check_premium_update($answer['release']);
    }
});
