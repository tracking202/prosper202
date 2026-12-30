<?php

declare(strict_types=1);

namespace HotPath;

/**
 * The replay's proof: the slips a rewrite of the hot path makes, each planted
 * in a copy of the base and each to be reported by the name of what it
 * changed. A plant whose text is gone fails the proof instead of passing it.
 */
final class Plants
{
    private const WRITER = '202-config/Click/MysqlClickRepository.php';

    /**
     * What it breaks => [file, the text, what replaces it, the "script field"
     * the replay must name, the scripts to send].
     */
    public const ALL = [
        'a destination with one parameter more' => ['tracking202/redirect/dl.php', "header('Location: ' . \$redirectLocation);",
            "header('Location: ' . \$redirectLocation . '&x=1');", 'dl.php location', ['dl.php']],
        'a refusal with another status' => ['tracking202/redirect/rtr.php', 'http_response_code(404);', 'http_response_code(403);',
            'rtr.php status', ['rtr.php']],
        'a cookie that lives a day less' => ['202-config/connect2.php', '$expire = time() + (60 *  60 * 24 * 30);',
            '$expire = time() + (60 *  60 * 24 * 29);', 'dl.php cookie:tracking202subid', ['dl.php']],
        'a landing page script that says something else' => ['tracking202/static/record_simple.php', 'var subid =', 'var  subid =',
            'record_simple.php body', ['record_simple.php']],
        'a header left out' => ['202-config/functions-shared.php', "'Cache-Control: no-store, ", "'Cache-Control: ",
            'dl.php cache-control', ['dl.php']],
        'a click one second late' => ['tracking202/redirect/dl.php', "\$mysql['click_time'] = time();", "\$mysql['click_time'] = time() + 1;",
            'dl.php 202_clicks.click_time', ['dl.php']],
        'c1 and c2 changed over' => [self::WRITER, '[$click->clickId, $click->c1Id, $click->c2Id, $click->c3Id, $click->c4Id]',
            '[$click->clickId, $click->c2Id, $click->c1Id, $click->c3Id, $click->c4Id]', 'record_adv.php 202_clicks_tracking.c1_id', ['record_adv.php']],
        'a table no longer written' => [self::WRITER, '$this->recordRequestFlags($click);', '', 'dl.php 202_click_request_flags row', ['dl.php']],
        'the visitor\'s address stored whole' => ['tracking202/redirect/dl.php', "p202ApplyOwnerPrivacy(\$tracker_row['user_id'] ?? null);", '',
            'dl.php 202_ips.ip_address', ['dl.php']],
        'a value cut short' => ['202-config/Repository/Mysql/MysqlTrackingRepository.php', "'INSERT INTO 202_keywords SET keyword = ?'",
            "'INSERT INTO 202_keywords SET keyword = LEFT(?, 12)'", 'dl.php 202_keywords.keyword', ['dl.php']],
        'a repeated postback counted again' => ['tracking202/static/gpb.php', "'once_per_click'  => p202ExtractTransactionId(\$request) === '',",
            "'once_per_click'  => false,", 'gpb.php 202_conversion_logs row', ['dl.php', 'gpb.php']],
        'a rotator that takes another of its rule\'s links' => ['tracking202/redirect/rtr.php', 'getSplitTestValue(', '(int) !getSplitTestValue(',
            'rtr.php location', ['rtr.php']],
        'a click the reports would miss' => ['tracking202/redirect/dl.php', "\$data = (\$de->setDirtyHour(\$mysql['click_id'], \$recordedAt));", '',
            'dl.php 202_dataengine row', ['dl.php']],
        'a table of the candidate\'s own' => ['tracking202/redirect/dl.php', 'p202NoStore();
header(\'Location: ',
            'p202NoStore(); $db->query("INSERT INTO 202_delayed_sqls SET delayed_sql = \'x\', delayed_time = 1");
header(\'Location: ', 'dl.php 202_delayed_sqls row', ['dl.php']],
    ];

    /** Requests per plant: enough that each one's case comes up. */
    private const REQUESTS = 120;

    public static function prove(Tree $base, Tree $candidate, int $seed, ?string $only = null): int
    {
        $failed = 0;
        $clean = new Replay(new Side($base), new Side($candidate), new Traffic($seed));
        $clean->run(300);
        $clean->compareWhatIsStored();
        if ($clean->differences !== []) {
            say('NOT PROVEN  the base differs from itself: ' . implode(', ', array_keys($clean->differences)));
            $failed++;
        } else {
            say('proven      the base does not differ from itself (300 requests)');
        }
        foreach (self::ALL as $what => [$file, $old, $new, $expected, $scripts]) {
            if ($only !== null && !str_contains($what, $only)) {
                continue;
            }
            $source = (string) file_get_contents("$candidate->dir/$file");
            if (!str_contains($source, $old)) {
                say("NOT PROVEN  $what: $file no longer says what this plant changes; give it a new one in plants.php");
                $failed++;
                continue;
            }
            $base->stop();
            $candidate->stop();
            file_put_contents("$candidate->dir/$file", str_replace($old, $new, $source));
            $replay = new Replay(new Side($base), new Side($candidate), new Traffic($seed));
            $replay->run(self::REQUESTS, static fn (int $i): string => $scripts[$i % count($scripts)]);
            file_put_contents("$candidate->dir/$file", $source);
            if (isset($replay->differences[$expected])) {
                say("proven      $what: $expected, in {$replay->differences[$expected]['count']} of " . self::REQUESTS . ' requests');
            } else {
                say("NOT PROVEN  $what: expected $expected, found " . (implode(', ', array_keys($replay->differences)) ?: 'no difference'));
                $failed++;
            }
        }
        say($failed === 0 ? "\nThe replay sees every planted difference and none where there is none." : "\n$failed not proven.");

        return $failed === 0 ? 0 : 1;
    }
}
