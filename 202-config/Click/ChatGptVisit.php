<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Setup\ChatGptAdsSource;

/**
 * Whether a click from ChatGPT came from an ad the account pays for or from
 * an ordinary answer, read from what the click already holds, so past clicks
 * are told apart too. The first line that fits decides:
 *
 *  1. it carries OpenAI's ad click id (oppref), which OpenAI adds to every
 *     ad's URL itself: an ad;
 *  2. its utm_source names ChatGPT beside a paid utm_medium, as the tracking
 *     template sets them: an ad;
 *  3. its utm_source is chatgpt.com, which ChatGPT puts on the links in its
 *     answers: unpaid, whichever link was opened;
 *  4. its traffic source is the account's ChatGPT Ads one: an ad;
 *  5. ChatGPT is the referring site, or its utm_source names ChatGPT: unpaid.
 *
 * Any other click is not from ChatGPT as far as it says, and is in neither
 * kind. A click recorded before 1.9.80 kept no oppref: 2 and 4 still find an
 * ad's, and one with neither reads as unpaid.
 */
final class ChatGptVisit
{
    public const PAID = 'paid';
    public const UNPAID = 'unpaid';

    /** The kinds, by the id a report row carries. */
    public const KINDS = [1 => self::PAID, 2 => self::UNPAID];

    /** What ChatGPT adds to the links in its ordinary answers. */
    private const ANSWER_SOURCE = 'chatgpt.com';
    /** utm_source values that name ChatGPT, compared without regard to case. */
    public const SOURCES = ['chatgpt', self::ANSWER_SOURCE, 'openai', 'openai.com'];
    /** utm_medium values of a paid click: a MySQL and a JavaScript pattern, matched without regard to case. */
    public const PAID_MEDIUM = '^(paid.*|cpc|cpm|cpa|ppc|ad|ads)$';
    /** The referring sites (202_site_domains.site_domain_host). */
    private const HOSTS = ['chatgpt.com', 'www.chatgpt.com', 'chat.openai.com'];

    private function __construct()
    {
    }

    /**
     * A click's kind as its id (KINDS), NULL for a click not from ChatGPT.
     *
     * @param string $click   the statement's click id column
     * @param string $referer its click_referer_site_url_id
     * @param string $network its ppc_network_id
     * @param string $user    the click's account: a traffic source of another account's names nothing
     */
    public static function sql(string $click, string $referer, string $network, string $user): string
    {
        $source = "CASE WHEN gpt_s.utm_source NOT IN ('" . implode("', '", self::SOURCES) . "') THEN 0"
            . ' WHEN EXISTS (SELECT 1 FROM 202_utm_medium gpt_m WHERE gpt_m.utm_medium_id = gpt_g.utm_medium_id'
            . " AND gpt_m.utm_medium REGEXP '" . self::PAID_MEDIUM . "') THEN 3"
            . " WHEN gpt_s.utm_source = '" . self::ANSWER_SOURCE . "' THEN 2 ELSE 1 END";
        // One read of the click's own row for signs 1 to 3 and 5: 3 an ad, 2 an answer, 1 ChatGPT named, 0 nothing.
        $row = "(SELECT MAX(CASE WHEN gpt_g.oppref <> '' THEN 3 WHEN gpt_g.utm_source_id = 0 THEN 0"
            . " ELSE (SELECT $source FROM 202_utm_source gpt_s WHERE gpt_s.utm_source_id = gpt_g.utm_source_id) END)"
            . " FROM 202_google AS gpt_g FORCE INDEX (PRIMARY) WHERE gpt_g.click_id = $click)";
        $onSource = "EXISTS (SELECT 1 FROM 202_ppc_networks gpt_n WHERE gpt_n.ppc_network_id = $network"
            . " AND gpt_n.user_id = $user AND gpt_n.ppc_network_platform = '" . ChatGptAdsSource::PLATFORM . "')";
        $referred = "$referer IN (SELECT gpt_u.site_url_id FROM 202_site_urls gpt_u"
            . ' JOIN 202_site_domains gpt_d ON gpt_d.site_domain_id = gpt_u.site_domain_id'
            . " WHERE gpt_d.site_domain_host IN ('" . implode("', '", self::HOSTS) . "'))";

        // For each value of $row, in turn: no other sign, referred, on the source, both.
        return "ELT(1 + 4 * COALESCE($row, 0) + 2 * ($onSource) + COALESCE($referred, 0),"
            . ' NULL, 2, 1, 1, 2, 2, 1, 1, 2, 2, 2, 2, 1, 1, 1, 1)';
    }

    /** The report dimension's join over 202_dataengine `de`: `ref` holds the kind's id and name. */
    public static function dimensionJoin(): string
    {
        return "INNER JOIN (SELECT 1 AS kind_id, 'ChatGPT Ads' AS kind_name UNION ALL SELECT 2, 'ChatGPT, unpaid') ref"
            . ' ON ref.kind_id = ' . self::sql('de.click_id', 'de.click_referer_site_url_id', 'de.ppc_network_id', 'de.user_id');
    }

    /** @return int the id a report row of $kind carries */
    public static function id(string $kind): int
    {
        $id = array_search($kind, self::KINDS, true);
        if ($id === false) {
            throw new \InvalidArgumentException("\"$kind\" is not a kind of ChatGPT visit");
        }

        return $id;
    }
}
