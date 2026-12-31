<?php

declare(strict_types=1);

namespace Prosper202\AdCopy;

/**
 * Checks ad copy against each platform's character limits and its style and
 * policy rules, line by line and ad by ad, and suggests a tidied line where
 * a safe change exists. Rules only: nothing here asks a model, and nothing is
 * stored.
 *
 * Limits: Google Ads and Microsoft Advertising responsive search ads take
 * headlines of 30, descriptions of 90 and paths of 15, a double-width
 * character counting as 2, and refuse longer text (hard). TikTok takes ad
 * text of at most 100, counted the same way (hard; "They support max 100
 * characters", https://ads.tiktok.com/help/article/tiktok-reservation-topview,
 * October 2026). Meta and LinkedIn take longer text but cut it off or fold it
 * behind "See more" after the length given here (shown). A responsive search
 * ad needs 3 to 15 headlines and 2 to 4 descriptions, and its pins must leave
 * every position fillable. Style and policy flags follow the platforms' published editorial
 * and claims policies; they are patterns, not a review.
 *
 * AdCopyCheckParityTest holds this to the answers of the JavaScript checker
 * it was ported from, so a change here is a change there.
 */
final class AdCopyCheck
{
    public const array PLATFORMS = [
        'google' => 'Google Ads',
        'microsoft' => 'Microsoft Ads',
        'meta' => 'Meta',
        'tiktok' => 'TikTok',
        'linkedin' => 'LinkedIn',
    ];

    /**
     * hard: the platform refuses longer text. Otherwise the limit is the
     * length shown before the text is cut off.
     *
     * @var list<array{platform: string, field: string, name: string, limit: int, hard: bool, counts: 'plain'|'wide', roles: list<string>}>
     */
    public const array FIELDS = [
        ['platform' => 'google', 'field' => 'headline', 'name' => 'RSA headline', 'limit' => 30, 'hard' => true, 'counts' => 'wide', 'roles' => ['headline']],
        ['platform' => 'google', 'field' => 'description', 'name' => 'RSA description', 'limit' => 90, 'hard' => true, 'counts' => 'wide', 'roles' => ['description']],
        ['platform' => 'google', 'field' => 'path', 'name' => 'Display path', 'limit' => 15, 'hard' => true, 'counts' => 'wide', 'roles' => ['path']],
        ['platform' => 'microsoft', 'field' => 'headline', 'name' => 'RSA headline', 'limit' => 30, 'hard' => true, 'counts' => 'wide', 'roles' => ['headline']],
        ['platform' => 'microsoft', 'field' => 'description', 'name' => 'RSA description', 'limit' => 90, 'hard' => true, 'counts' => 'wide', 'roles' => ['description']],
        ['platform' => 'microsoft', 'field' => 'path', 'name' => 'Display path', 'limit' => 15, 'hard' => true, 'counts' => 'wide', 'roles' => ['path']],
        ['platform' => 'meta', 'field' => 'primary_text', 'name' => 'Primary text', 'limit' => 125, 'hard' => false, 'counts' => 'plain', 'roles' => ['description', 'primary_text']],
        ['platform' => 'meta', 'field' => 'headline', 'name' => 'Headline', 'limit' => 40, 'hard' => false, 'counts' => 'plain', 'roles' => ['headline']],
        ['platform' => 'meta', 'field' => 'description', 'name' => 'Description', 'limit' => 25, 'hard' => false, 'counts' => 'plain', 'roles' => ['link_description']],
        ['platform' => 'tiktok', 'field' => 'ad_text', 'name' => 'Ad text', 'limit' => 100, 'hard' => true, 'counts' => 'wide', 'roles' => ['description', 'primary_text', 'ad_text']],
        ['platform' => 'linkedin', 'field' => 'intro_text', 'name' => 'Introductory text', 'limit' => 150, 'hard' => false, 'counts' => 'plain', 'roles' => ['description', 'primary_text', 'intro_text']],
        ['platform' => 'linkedin', 'field' => 'headline', 'name' => 'Headline', 'limit' => 70, 'hard' => false, 'counts' => 'plain', 'roles' => ['headline']],
    ];

    public const array ROLE_NAMES = [
        'headline' => 'Headline',
        'description' => 'Description',
        'path' => 'Path',
        'primary_text' => 'Primary text',
        'link_description' => 'Link description',
        'intro_text' => 'Intro text',
        'ad_text' => 'Ad text',
    ];

    /** What a line without a label is read as: auto guesses by length (30 or fewer characters is a headline). */
    public const array UNLABELED_AS = ['auto', 'headline', 'description', 'primary_text'];

    public const int MAX_ADS = 300;
    /** An ad's lines are compared pairwise for repeats; a responsive search ad has at most 21. */
    public const int MAX_LINES_PER_AD = 100;
    /** Lines checked in one request; ads past it are counted in ads_not_checked. Bounds the answer's memory. */
    public const int MAX_LINES = 10_000;
    public const int MAX_KEYWORDS = 5;
    public const int MAX_KEYWORD_LENGTH = 80;
    public const int MAX_COPY_BYTES = 1_000_000;

    /** The answer's word for each severity. */
    private const array SEVERITY = ['bad' => 'fix', 'warn' => 'check', 'ok' => 'good'];

    private const array RSA_ROLES = ['headline' => true, 'description' => true, 'path' => true];

    private const string ABBREVIATIONS = 'ASAP USA UAE NYC FAQ FAQS CEO CFO CTO COO CMO SEO SEM PPC CPC CPM CPA CPL ROI ROAS API APIS CRM ERP SAAS SDK B2B B2C SMS MMS GPS USB HDMI LED LCD OLED DIY VIP HVAC IRS LLC INC LTD PDF CSV XML JSON HTML CSS PHP SQL AWS GDPR HIPAA SOC ISO NFL NBA MLB NHL NCAA BBQ DVD ATM PIN RSVP ETA EST PST CST MST GMT UTC MBA PHD CPR EMT DMV DUI CBD UPS DHL USPS FEDEX NASA FIFA ESPN BMW AMD IBM CNN BBC MIT NYU UCLA ADA FDA USDA KPI KPIS OKR MRR ARR SLA SSO MFA VPN WIFI IOT NFT CPU GPU RAM SSD HDD UHD SUV ATV TBD OEM RFP SOW';
    private const string STOP_WORDS = 'a an and the of for to in on at by with from or is are be it my me i you your our we how what where when which who why can do does get all now new';
    private const string ATTRIBUTES = 'diabetic|diabetes|depressed|depression|anxious|anxiety|overweight|obese|bald|balding|acne|pregnant|infertile|infertility|divorced|singles|gay|lesbian|bisexual|transgender|christians?|muslims?|jewish|hindus?|buddhists?|catholics?|hispanic|latinos?|latinas?|seniors|in debt|bankrupt|broke|unemployed|felons?|criminal record|disabled|a disability|adhd|cancer|arthritis|(?:40|50|60|70)s';
    private const string DECOR = '[\x{2605}\x{2606}\x{2713}\x{2714}\x{2717}\x{2718}\x{2022}\x{25CF}\x{25A0}\x{25A1}\x{25B6}\x{25BA}\x{2190}-\x{21FF}\x{203B}\x{2726}\x{272A}\x{2665}\x{2764}\x{2794}\x{27A4}\x{261B}\x{261E}]';
    private const array ALL_PLATFORMS = ['google', 'microsoft', 'meta', 'tiktok', 'linkedin'];

    /**
     * @var list<array{id: string, pattern: string, platforms: list<string>, sev: string, what: string, why: string, fix: string}>
     */
    private const array RISKS = [
        ['id' => 'attr', 'pattern' => '', 'platforms' => ['meta'], 'sev' => 'bad',
            'what' => 'Says the reader has a personal attribute',
            'why' => 'Meta’s ad standards don’t allow ads that assert or imply a personal attribute of the viewer: health, religion, age, finances and more.',
            'fix' => 'Describe the product, not the reader: “Meals planned for diabetes” rather than “Are you diabetic?”.'],
        ['id' => 'cure', 'pattern' => '/\b(?:miracle|cures?|cured)\b/iu', 'platforms' => self::ALL_PLATFORMS, 'sev' => 'bad',
            'what' => 'Cure or miracle claim',
            'why' => 'Google doesn’t allow unproven claims of cures, and every platform here restricts health claims.',
            'fix' => 'Say what the product does that you can show: “Gentle on sore joints”.'],
        ['id' => 'weight', 'pattern' => '/\b(?:lose|drop|shed|burn)\s+(?:[0-9]+\s*(?:lbs?|pounds|kg|kilos)|weight|fat|belly fat)\b[^.!?]{0,30}?\b(?:fast|quick(?:ly)?|in [0-9]+\s*(?:days?|weeks?)|overnight|without (?:diet(?:ing)?|exercise))\b|\blose [0-9]+\s*(?:lbs?|pounds|kg)\b/iu', 'platforms' => self::ALL_PLATFORMS, 'sev' => 'bad',
            'what' => 'Weight loss promised in a time frame',
            'why' => 'Google doesn’t allow claims of unrealistic weight loss in a set time or with little effort.',
            'fix' => 'Drop the number and the time frame: “A plan built around your week”.'],
        ['id' => 'money', 'pattern' => '/\b(?:get rich|risk[- ]free (?:investment|returns?|profits?|income|trading)|guaranteed (?:returns?|income|profits?)|double your money|passive income)\b/iu', 'platforms' => self::ALL_PLATFORMS, 'sev' => 'bad',
            'what' => 'Promises easy money',
            'why' => 'Google doesn’t allow unrealistic promises of large returns with little risk or effort, or investments shown as risk-free.',
            'fix' => 'Say what the product does, in wording your compliance team has signed off.'],
        ['id' => 'guarantee', 'pattern' => '/\b(?:guarantee[ds]?|money[- ]back)\b/iu', 'platforms' => ['google'], 'sev' => 'warn',
            'what' => 'Guarantee',
            'why' => 'Google requires a clear, easy-to-find refund policy when an ad guarantees a result.',
            'fix' => 'Keep it if the landing page links a refund policy, and say what’s guaranteed: “30-day money-back guarantee”.'],
        ['id' => 'super', 'pattern' => '/(?:#\s?1\b|\bno\.\s?1\b|\bnumber one\b|\bbest\b|\bcheapest\b|\blowest prices?\b|\btop[- ]rated\b)/iu', 'platforms' => ['microsoft', 'google'], 'sev' => 'warn',
            'what' => 'Superlative claim',
            'why' => 'Microsoft may ask for third-party proof of a claim, and Google disapproves claims that mislead.',
            'fix' => 'Name the proof (“Rated 4.8 on G2”) or say something only you can say.'],
        ['id' => 'click', 'pattern' => '/\bclick here\b/iu', 'platforms' => ['google'], 'sev' => 'warn',
            'what' => '“Click here”',
            'why' => 'Google’s style rules don’t allow a generic call to action that could fit any ad.',
            'fix' => 'Say what happens next: “Start your free trial”, “Get the price list”.'],
    ];

    /** Wording swaps that keep the meaning, tried in order until a line fits its hard limit. */
    private const array SWAPS = [
        ['/\bin order to\b/iu', 'to'],
        ['/\b(?:very|really|truly|simply|just|actually)\s+/iu', ''],
        ['/\bat no cost\b/iu', 'free'],
        ['/\bfor free\b/iu', 'free'],
        ['/\bfree of charge\b/iu', 'free'],
        ['/\byour own\b/iu', 'your'],
        ['/\bwith the help of\b/iu', 'with'],
        ['/\bmore than\b/iu', 'over'],
        ['/\bas well as\b/iu', 'and'],
        ['/\bdo not\b/iu', 'don’t'],
        ['/\bcannot\b/iu', 'can’t'],
        ['/\bit is\b/iu', 'it’s'],
        ['/\byou are\b/iu', 'you’re'],
        ['/\bminutes\b/iu', 'mins'],
    ];

    /**
     * Reads pasted copy and checks it.
     *
     * @param list<string> $platforms keys of PLATFORMS; empty for all
     * @param list<string> $keywords at most MAX_KEYWORDS
     * @param 'auto'|'headline'|'description'|'primary_text' $unlabeledAs
     * @return array<string, mixed>
     * @throws \InvalidArgumentException naming what is wrong with the copy
     */
    public static function checkCopy(string $copy, array $platforms = [], array $keywords = [], string $unlabeledAs = 'auto'): array
    {
        if (!in_array($unlabeledAs, self::UNLABELED_AS, true)) {
            throw new \InvalidArgumentException('unlabeled_as must be one of ' . implode(', ', self::UNLABELED_AS));
        }
        if (!mb_check_encoding($copy, 'UTF-8')) {
            throw new \InvalidArgumentException('is not valid UTF-8 text');
        }
        if (AdCopyText::trim($copy) === '') {
            throw new \InvalidArgumentException('is empty: paste headlines and descriptions, one per line, or an ad export');
        }
        $read = AdCopyReader::read($copy, $unlabeledAs);
        if ($read['offered'] === 0) {
            throw new \InvalidArgumentException('holds no ad text: put one headline or description on each line, or paste an export with Headline and Description columns');
        }

        return self::check($read['ads'], $read['format'], $read['skipped'], $platforms, $keywords, $read['not_checked']);
    }

    /**
     * The account's saved text ads, each a headline and a description. They
     * are one-headline ads, so the responsive search ad counts and pins are
     * not asked of them.
     *
     * @param list<array{text_ad_id: int, text_ad_name: string, text_ad_headline: string, text_ad_description: string, text_ad_display_url: string}> $rows
     * @param list<string> $platforms
     * @param list<string> $keywords
     * @return array<string, mixed>
     */
    public static function checkTextAds(array $rows, array $platforms = [], array $keywords = [], int $notRead = 0): array
    {
        $ads = [];
        $skipped = [];
        foreach ($rows as $row) {
            $assets = [];
            foreach (['headline' => $row['text_ad_headline'], 'description' => $row['text_ad_description']] as $role => $text) {
                if (!mb_check_encoding($text, 'UTF-8')) {
                    $skipped[] = 'text ad ' . $row['text_ad_id'] . ' (' . $role . ' is not valid UTF-8)';
                    continue 2;
                }
                if (AdCopyText::trim($text) !== '') {
                    $assets[] = ['role' => $role, 'index' => 1, 'text' => $text, 'pin' => null, 'guessed' => false];
                }
            }
            if ($assets === []) {
                $skipped[] = 'text ad ' . $row['text_ad_id'] . ' (no headline or description)';
                continue;
            }
            $name = mb_check_encoding($row['text_ad_name'], 'UTF-8') ? AdCopyText::trim($row['text_ad_name']) : '';
            $ads[] = [
                'label' => $name !== '' ? $name : 'Text ad ' . $row['text_ad_id'],
                'url' => '',
                'assets' => $assets,
                'text_ad_id' => $row['text_ad_id'],
            ];
        }

        return self::check($ads, 'text_ads', $skipped, $platforms, $keywords, $notRead);
    }

    /**
     * Why the platforms, keywords or unlabelled-line role asked for cannot
     * be used, by field; empty when they can. The checks refuse these rather
     * than drop an unknown platform or a sixth keyword unseen.
     *
     * @param array<array-key, mixed> $platforms
     * @param array<array-key, mixed> $keywords
     * @return array<string, string>
     */
    public static function inputErrors(array $platforms, array $keywords, string $unlabeledAs = 'auto'): array
    {
        $errors = [];
        if (!array_is_list($platforms)) {
            $errors['platforms'] = 'must be a list of ' . implode(', ', array_keys(self::PLATFORMS));
        } else {
            foreach ($platforms as $i => $p) {
                $why = self::platformError($p);
                if ($why !== null) {
                    $errors["platforms.$i"] = $why;
                }
            }
        }
        if (!array_is_list($keywords)) {
            $errors['keywords'] = 'must be a list of at most ' . self::MAX_KEYWORDS . ' keywords';
        } elseif (count($keywords) > self::MAX_KEYWORDS) {
            $errors['keywords'] = 'at most ' . self::MAX_KEYWORDS . ' keywords, ' . count($keywords) . ' given';
        } else {
            foreach ($keywords as $i => $k) {
                $why = self::keywordError($k);
                if ($why !== null) {
                    $errors["keywords.$i"] = $why;
                }
            }
        }
        if (!in_array($unlabeledAs, self::UNLABELED_AS, true)) {
            $errors['unlabeled_as'] = 'must be one of ' . implode(', ', self::UNLABELED_AS);
        }

        return $errors;
    }

    /** Why $platform is not one this checks for, or null when it is. */
    public static function platformError(mixed $platform): ?string
    {
        return is_string($platform) && isset(self::PLATFORMS[$platform]) ? null : 'must be one of ' . implode(', ', array_keys(self::PLATFORMS));
    }

    /** Why $keyword cannot be looked for, or null when it can. */
    public static function keywordError(mixed $keyword): ?string
    {
        if (!is_string($keyword) || !mb_check_encoding($keyword, 'UTF-8') || AdCopyText::trim($keyword) === '') {
            return 'must be a word or phrase';
        }

        return AdCopyText::length($keyword) > self::MAX_KEYWORD_LENGTH ? 'at most ' . self::MAX_KEYWORD_LENGTH . ' characters' : null;
    }

    /**
     * @param list<array<string, mixed>> $ads as AdCopyReader reads them; text_ad_id marks a saved text ad
     * @param list<string> $skipped
     * @param list<string> $platforms
     * @param list<string> $keywords
     * @return array<string, mixed>
     */
    private static function check(array $ads, string $format, array $skipped, array $platforms, array $keywords, int $notRead = 0): array
    {
        $errors = self::inputErrors($platforms, $keywords);
        if ($errors !== []) {
            throw new \InvalidArgumentException(implode('; ', array_map(static fn (string $f, string $why): string => "$f $why", array_keys($errors), $errors)));
        }
        $plats = $platforms === [] ? self::ALL_PLATFORMS : array_values(array_filter(self::ALL_PLATFORMS, static fn (string $p): bool => in_array($p, $platforms, true)));
        $keywords = array_map(AdCopyText::trim(...), $keywords);
        $budget = new AdCopyBudget();
        $kept = [];
        foreach ($ads as $ad) {
            $n = count($ad['assets']);
            $took = $budget->admit($n);
            if ($took === 'check') {
                $kept[] = $ad;
            } elseif ($took === 'too_long') {
                $skipped[] = AdCopyBudget::tooLong((string) ($ad['label'] ?? 'Ad'), $n);
            }
        }
        $cut = $budget->notChecked() + $notRead;
        $ads = $kept;
        $fields = array_values(array_filter(self::FIELDS, static fn (array $f): bool => in_array($f['platform'], $plats, true)));
        $search = in_array('google', $plats, true) || in_array('microsoft', $plats, true);

        foreach ($ads as $a => $ad) {
            $ads[$a]['issues'] = [];
            foreach ($ad['assets'] as $i => $asset) {
                $ads[$a]['assets'][$i] = self::checkLine($asset, $fields, $plats);
            }
            self::markDuplicates($ads[$a]['assets']);
            $rsa = $search && !isset($ad['text_ad_id']) && self::isResponsiveSearchAd($ads[$a]['assets']);
            $ads[$a]['issues'] = self::adIssues($ads[$a], $plats, $rsa, $keywords);
            if ($rsa) {
                self::markPathCharacters($ads[$a]['assets'], in_array('microsoft', $plats, true));
            }
        }

        return self::answer($ads, $format, $skipped, $cut, $plats, $keywords, $fields);
    }

    /**
     * @param array<string, mixed> $asset
     * @param list<array<string, mixed>> $fields
     * @param list<string> $plats
     * @return array<string, mixed>
     */
    private static function checkLine(array $asset, array $fields, array $plats): array
    {
        $text = (string) $asset['text'];
        $role = (string) $asset['role'];
        $dyn = AdCopyText::resolveDynamic(AdCopyText::trim($text));
        $asset['clean'] = $dyn['text'];
        $asset['counts'] = [];
        foreach ($fields as $f) {
            if (in_array($role, $f['roles'], true)) {
                $n = AdCopyText::count($dyn['text'], $f['counts']);
                $asset['counts'][] = ['f' => $f, 'n' => $n, 'over' => $n - $f['limit']];
            }
        }
        $wide = AdCopyText::wideCount($dyn['text']);
        $issues = self::lineIssues($text, $role, $plats);

        $hardOver = array_values(array_filter($asset['counts'], static fn (array $x): bool => $x['f']['hard'] && $x['over'] > 0));
        $softOver = array_values(array_filter($asset['counts'], static fn (array $x): bool => !$x['f']['hard'] && $x['over'] > 0));
        if ($hardOver !== []) {
            $worst = $hardOver[0];
            foreach ($hardOver as $x) {
                if ($x['over'] > $worst['over']) {
                    $worst = $x;
                }
            }
            $names = array_values(array_unique(array_map(static fn (array $x): string => self::PLATFORMS[$x['f']['platform']], $hardOver)));
            array_unshift($issues, self::issue(
                'bad',
                'len',
                $worst['n'] . ' characters, over the ' . $worst['f']['limit'] . ' limit',
                self::andList($names) . ' won’t accept it.'
                    . ($wide > 0 ? ' It has ' . self::plural($wide, 'double-width character') . ', which count as 2 there.' : ''),
                'Cut ' . self::plural($worst['over'], 'character') . '.',
                array_values(array_unique(array_map(static fn (array $x): string => $x['f']['platform'], $hardOver)))
            ));
        }
        if ($softOver !== []) {
            $issues[] = self::issue(
                'warn',
                'cut',
                'Cut off on ' . self::andList(array_map(static fn (array $x): string => self::PLATFORMS[$x['f']['platform']] . ' after ' . $x['f']['limit'], $softOver)),
                'Longer text gets folded behind “See more” or cut short, so the end of the line may never be read.',
                'Put the point and the offer in the first part of the line.',
                array_values(array_unique(array_map(static fn (array $x): string => $x['f']['platform'], $softOver)))
            );
        }
        if ($dyn['unknown'] !== []) {
            $issues[] = self::issue(
                'warn',
                'dyn',
                implode(' ', array_slice($dyn['unknown'], 0, 2)) . ' has no fixed length',
                'The count leaves it out. If the final text runs over the limit, the platform shows a default or skips the asset.',
                'Check the longest value it can insert.'
            );
        }

        $fixed = self::tidy($text, $issues);
        $hard = null;
        foreach ($asset['counts'] as $x) {
            if ($x['f']['hard'] && ($hard === null || $x['f']['limit'] < $hard['f']['limit'])) {
                $hard = $x;
            }
        }
        if ($hard !== null && AdCopyText::count(AdCopyText::resolveDynamic($fixed)['text'], $hard['f']['counts']) > $hard['f']['limit']) {
            $fixed = self::tighten($fixed, $hard['f']['limit'], $hard['f']['counts'], $role);
        }
        $asset['issues'] = $issues;
        $asset['fixed'] = $fixed;
        $asset['fixed_over'] = $hard !== null
            ? AdCopyText::count(AdCopyText::resolveDynamic($fixed)['text'], $hard['f']['counts']) - $hard['f']['limit']
            : 0;

        return $asset;
    }

    /**
     * The checks on one line's own text.
     *
     * @param list<string> $plats
     * @return list<array<string, mixed>>
     */
    public static function lineIssues(string $text, string $role, array $plats): array
    {
        $out = [];
        $on = static fn (string $p): bool => in_array($p, $plats, true);
        $rsa = isset(self::RSA_ROLES[$role]);
        $search = $rsa && ($on('google') || $on('microsoft'));
        $sp = self::andList(array_values(array_filter([$on('google') ? 'Google’s' : '', $on('microsoft') ? 'Microsoft’s' : ''], static fn (string $s): bool => $s !== ''))) . ' rules';

        if (preg_match('/^\s|\s$|\s{2,}/uD', $text) === 1) {
            $out[] = self::issue('warn', 'space', 'Extra spaces', 'Leading, trailing or double spaces read like a typo in the ad.', 'Trim them.');
        }
        $body = AdCopyText::resolveDynamic($text)['text'];

        $words = AdCopyText::matchAll('/[\p{L}\p{N}][\p{L}\p{N}\'’&-]*/u', $body);
        $abbr = array_flip(explode(' ', self::ABBREVIATIONS));
        $caps = [];
        foreach ($words as $w) {
            if (preg_match('/^\p{Lu}[\p{Lu}\'’&-]{2,}$/uD', $w) === 1
                && !isset($abbr[mb_strtoupper(AdCopyText::replace('/[\'’&-]/u', '', $w), 'UTF-8')])
                && !in_array($w, $caps, true)) {
                $caps[] = $w;
            }
        }
        if ($caps !== []) {
            $issue = self::issue(
                $search ? 'bad' : 'warn',
                'caps',
                'Words in capitals: ' . implode(', ', array_slice($caps, 0, 4)),
                $search ? $sp . ' don’t allow capitals used for emphasis, like FREE. Abbreviations, coupon codes and brand names written that way are fine.' : 'Capitals for emphasis read as shouting.',
                'Write ' . self::andList(array_map(self::titleWord(...), array_slice($caps, 0, 3))) . '. If it’s your brand name written that way, keep it.'
            );
            $issue['caps'] = $caps;
            $out[] = $issue;
        }
        $odd = array_values(array_filter($words, static fn (string $w): bool => count(AdCopyText::matchAll('/\p{Ll}\p{Lu}/u', $w)) >= 2));
        if ($odd !== []) {
            $out[] = self::issue($search ? 'bad' : 'warn', 'oddcaps', 'Random capitals: ' . implode(', ', array_slice($odd, 0, 3)), 'Google and Microsoft don’t allow gimmicky capitals like “AmAzinG”.', 'Use normal capitals, unless it’s a brand spelled that way.');
        }

        if (preg_match('/([^\p{L}\p{N}\s])\1+|[!?]{2,}/u', $body, $rep) === 1) {
            $out[] = self::issue($search ? 'bad' : 'warn', 'rep', 'Repeated punctuation “' . $rep[0] . '”', $search ? $sp . ' don’t allow punctuation or symbols repeated in a row.' : 'Repeated punctuation reads as spam.', 'Keep one.');
        }
        $emoji = array_filter(
            AdCopyText::matchAll('/\p{Extended_Pictographic}/u', $body),
            static fn (string $c): bool => preg_match('/[©®™]/u', $c) !== 1 && preg_match('/' . self::DECOR . '/u', $c) !== 1
        );
        if ($search && $emoji !== []) {
            $out[] = self::issue('bad', 'emoji', 'Emoji', 'Google lists emoji as unsupported characters, and Microsoft doesn’t allow emoticons in ad copy.', 'Remove it. On Meta, TikTok and LinkedIn it can stay.');
        }
        if ($search && (preg_match('/' . self::DECOR . '/u', $body) === 1 || preg_match('/(^|\s)\*\S|\S\*(\s|$)/uD', $body) === 1)) {
            $out[] = self::issue('bad', 'decor', 'Decorative symbol', 'Google and Microsoft don’t allow bullets, stars, arrows or asterisks used to grab attention. An asterisk for a real footnote can be reviewed on request.', 'Remove the symbol.');
        }
        if ($on('microsoft') && $rsa && preg_match('/[<>=§¤]/u', $body) === 1) {
            $out[] = self::issue('bad', 'math', 'Symbol Microsoft doesn’t allow', 'Microsoft doesn’t allow symbols such as <, >, = or § in ad copy.', 'Write it in words: “up to”, “more than”.');
        }
        if ($search && (preg_match('/(?:\b\p{L}\.){3,}\p{L}\b|(?:\b\p{L}\.){4,}/u', $body) === 1 || preg_match('/\p{Ll}[@$0134]\p{Ll}/u', $body) === 1)) {
            $out[] = self::issue('bad', 'gimmick', 'Gimmicky spelling', 'Google doesn’t allow letters swapped for symbols or numbers (“fl@wers”, “f1owers”) or words spelled out with dots.', 'Spell the word normally.');
        }
        $stop = array_flip(explode(' ', self::STOP_WORDS));
        $seen = [];
        foreach ($words as $w) {
            $k = AdCopyText::lower($w);
            if (AdCopyText::length($k) >= 3 && !isset($stop[$k])) {
                $seen[$k] = ($seen[$k] ?? 0) + 1;
            }
        }
        $repeated = array_keys(array_filter($seen, static fn (int $n): bool => $n >= 3));
        if ($repeated !== [] && $search) {
            $first = (string) $repeated[0];
            $out[] = self::issue('bad', 'repword', '“' . $first . '” used ' . $seen[$first] . ' times', 'Google doesn’t allow gimmicky or unnecessary repetition of words.', 'Say it once.');
        }
        if ($on('tiktok') && in_array($role, ['ad_text', 'primary_text', 'description'], true) && preg_match('/[{}]/', $text) === 1) {
            $out[] = self::issue('warn', 'brace', 'Curly braces', 'TikTok doesn’t accept { } in ad text, so keyword insertion won’t carry over.', 'Write the TikTok version without the insertion code.');
        }
        foreach (self::RISKS as $risk) {
            $ps = array_values(array_filter($risk['platforms'], $on));
            if ($ps === []) {
                continue;
            }
            if (in_array($risk['id'], ['click', 'guarantee', 'super'], true) && !$rsa) {
                continue;
            }
            $pattern = $risk['id'] === 'attr'
                ? '/\b(?:are you|do you have|do you suffer from|you\'re|you’re|you are|your|meet other|other)\b[^.!?]{0,30}?\b(?:' . self::ATTRIBUTES . ')\b/iu'
                : $risk['pattern'];
            if (preg_match($pattern, $body, $m) === 1) {
                $out[] = self::issue(
                    $risk['sev'],
                    'risk-' . $risk['id'],
                    $risk['id'] === 'click' ? $risk['what'] : $risk['what'] . ': “' . AdCopyText::trim($m[0]) . '”',
                    $risk['why'],
                    $risk['fix'],
                    $ps
                );
            }
        }

        return $out;
    }

    /**
     * Safe changes only: spaces, repeated punctuation, emoji and symbols a
     * search ad refuses, and capitals used for emphasis.
     *
     * @param list<array<string, mixed>> $issues
     */
    public static function tidy(string $text, array $issues): string
    {
        $codes = array_column($issues, 'code');
        $s = AdCopyText::trim(AdCopyText::replace('/\s+/u', ' ', $text));
        if (in_array('rep', $codes, true)) {
            $s = AdCopyText::replace('/([^\p{L}\p{N}\s])\1+/u', '$1', $s);
            $s = self::replaceEach('/[!?]{2,}/u', static fn (array $m): string => $m[0][0], $s);
        }
        if (in_array('emoji', $codes, true)) {
            $s = self::replaceEach('/\p{Extended_Pictographic}\x{FE0F}?/u', static fn (array $m): string => preg_match('/[©®™]/u', $m[0]) === 1 ? $m[0] : '', $s);
        }
        if (in_array('decor', $codes, true)) {
            $s = str_replace('*', '', AdCopyText::replace('/' . self::DECOR . '\x{FE0F}?/u', '', $s));
        }
        foreach ($issues as $issue) {
            if ($issue['code'] !== 'caps') {
                continue;
            }
            foreach ($issue['caps'] as $w) {
                $s = self::replaceEach(
                    '/(^|[^\p{L}])' . preg_quote($w, '/') . '(?=$|[^\p{L}])/uD',
                    static fn (array $m): string => $m[1] . self::titleWord($w),
                    $s
                );
            }
            break;
        }

        return AdCopyText::trim(AdCopyText::replace('/\s+([,.!?])/u', '$1', AdCopyText::replace('/\s{2,}/u', ' ', $s)));
    }

    /**
     * @param 'plain'|'wide' $how
     */
    public static function tighten(string $text, int $limit, string $how, string $role): string
    {
        $len = static fn (string $x): int => AdCopyText::count(AdCopyText::resolveDynamic($x)['text'], $how);
        $t = $text;
        foreach (self::SWAPS as [$pattern, $to]) {
            if ($len($t) <= $limit) {
                break;
            }
            $t = AdCopyText::trim(AdCopyText::replace('/\s{2,}/u', ' ', AdCopyText::replace($pattern, $to, $t)));
        }
        if ($role === 'headline' && $len($t) > $limit) {
            $t = AdCopyText::replace('/\s+and\s+/iu', ' & ', $t);
        }

        return $t;
    }

    /**
     * 'dki' when the text inserts the keyword, 'exact' when it holds the
     * phrase, 'words' when it holds every word (plurals folded), else 'none'.
     */
    public static function keywordMatch(string $text, string $keyword): string
    {
        $k = AdCopyText::trim(AdCopyText::replace('/[^\p{L}\p{N}]+/u', ' ', AdCopyText::lower($keyword)));
        if ($k === '') {
            return 'none';
        }
        if (preg_match('/\{keyword:/iu', $text) === 1) {
            return 'dki';
        }
        $resolved = AdCopyText::lower(AdCopyText::resolveDynamic($text)['text']);
        if (preg_match('/[\x{3040}-\x{9FFF}\x{AC00}-\x{D7A3}\x{FF00}-\x{FFEF}]/u', $k) === 1) {
            return str_contains($resolved, str_replace(' ', '', $k)) ? 'exact' : 'none';
        }
        $t = ' ' . AdCopyText::trim(AdCopyText::replace('/[^\p{L}\p{N}]+/u', ' ', $resolved)) . ' ';
        if (str_contains($t, ' ' . $k . ' ')) {
            return 'exact';
        }
        $words = array_flip(array_map(self::stem(...), explode(' ', trim($t))));
        foreach (explode(' ', $k) as $w) {
            if (!isset($words[self::stem($w)])) {
                return 'none';
            }
        }

        return 'words';
    }

    /**
     * Repeats within one ad, per role: the same text is a fault, nearly the
     * same text a warning.
     *
     * @param list<array<string, mixed>> $assets
     */
    private static function markDuplicates(array &$assets): void
    {
        foreach (['headline', 'description', 'primary_text', 'ad_text', 'intro_text', 'link_description'] as $role) {
            $at = array_keys(array_filter($assets, static fn (array $a): bool => $a['role'] === $role));
            if (count($at) < 2) {
                continue;
            }
            $keys = [];
            $tokens = [];
            foreach ($at as $i) {
                $keys[] = self::normKey((string) $assets[$i]['text']);
                $tokens[] = self::tokens((string) $assets[$i]['text']);
            }
            $roleName = AdCopyText::lower(self::ROLE_NAMES[$role]);
            for ($i = 1, $n = count($at); $i < $n; $i++) {
                for ($j = 0; $j < $i; $j++) {
                    if ($keys[$i] !== '' && $keys[$i] === $keys[$j]) {
                        array_unshift($assets[$at[$i]]['issues'], self::issue('bad', 'dup', 'Same as ' . $roleName . ' ' . $assets[$at[$j]]['index'], 'A repeat wastes a slot, and Google’s repetition rules don’t allow the same text across assets.', 'Replace it with a new angle: a benefit, a proof point or an offer.'));
                        break;
                    }
                    if (count($tokens[$i]) >= 3 && self::jaccard($tokens[$i], $tokens[$j]) >= 0.75) {
                        $assets[$at[$i]]['issues'][] = self::issue('warn', 'near', 'Nearly the same as ' . $roleName . ' ' . $assets[$at[$j]]['index'], 'Near-copies give the platform fewer real combinations to test.', 'Change the angle, not just a word.');
                        break;
                    }
                }
            }
        }
    }

    /**
     * The ad as a whole: a responsive search ad's headline and description
     * counts, its pins and paths, and the keyword in its headlines.
     *
     * @param array<string, mixed> $ad
     * @param list<string> $plats
     * @param list<string> $keywords
     * @return list<array<string, mixed>>
     */
    private static function adIssues(array $ad, array $plats, bool $rsa, array $keywords): array
    {
        $out = [];
        $byRole = static fn (string $role): array => array_values(array_filter($ad['assets'], static fn (array $a): bool => $a['role'] === $role));
        $h = $byRole('headline');
        $d = $byRole('description');
        $paths = $byRole('path');
        $hasPin = static fn (array $list): bool => array_filter($list, static fn (array $a): bool => $a['pin'] !== null) !== [];
        $microsoft = in_array('microsoft', $plats, true);

        if ($rsa) {
            $nh = count($h);
            $nd = count($d);
            if ($nh < 3) {
                $out[] = self::issue('bad', 'fewh', self::plural($nh, 'headline'), 'A responsive search ad needs at least 3 headlines on Google and Microsoft.', 'Add ' . (3 - $nh) . ' more.');
            } elseif ($nh > 15) {
                $out[] = self::issue('bad', 'manyh', $nh . ' headlines', 'A responsive search ad takes at most 15 headlines.', 'Drop ' . ($nh - 15) . '.');
            } elseif ($nh < 8) {
                $out[] = self::issue('warn', 'someh', 'Only ' . $nh . ' headlines', 'With fewer headlines the platform has fewer combinations to test.', 'Add a few that each say something different.');
            }
            if ($nd < 2) {
                $out[] = self::issue('bad', 'fewd', self::plural($nd, 'description'), 'A responsive search ad needs at least 2 descriptions.', 'Add ' . (2 - $nd) . ' more.');
            } elseif ($nd > 4) {
                $out[] = self::issue('bad', 'manyd', $nd . ' descriptions', 'A responsive search ad takes at most 4 descriptions.', 'Drop ' . ($nd - 4) . '.');
            }
            foreach ($ad['assets'] as $a) {
                if ($a['pin'] !== null && ($a['pin'] < 1 || ($a['role'] === 'headline' && $a['pin'] > 3) || ($a['role'] === 'description' && $a['pin'] > 2) || ($a['role'] !== 'headline' && $a['role'] !== 'description'))) {
                    $out[] = self::issue('bad', 'pinpos', self::ROLE_NAMES[$a['role']] . ' ' . $a['index'] . ' pinned to position ' . $a['pin'], 'Headlines pin to positions 1 to 3 and descriptions to 1 or 2.', 'Pick a position that exists, or unpin it.');
                }
            }
            $groups = [
                [array_values(array_filter($h, static fn (array $a): bool => !($a['pin'] !== null && ($a['pin'] < 1 || $a['pin'] > 3)))), 3, 'headline'],
                [array_values(array_filter($d, static fn (array $a): bool => !($a['pin'] !== null && ($a['pin'] < 1 || $a['pin'] > 2)))), 2, 'description'],
            ];
            foreach ($groups as [$list, $k, $nm]) {
                if (!$hasPin($list) || count($list) < $k) {
                    continue;
                }
                $pins = array_map(static fn (array $a): ?int => $a['pin'], $list);
                $pinnedTo = array_count_values(array_filter($pins, static fn (?int $p): bool => $p !== null));
                $free = count(array_filter($pins, static fn (?int $p): bool => $p === null));
                if (!self::pinsFill($pins, $k)) {
                    $pos = [];
                    for ($p = 1; $p <= $k; $p++) {
                        if (!isset($pinnedTo[$p])) {
                            $pos[] = (string) $p;
                        }
                    }
                    $s = count($pos) === 1 ? '' : 's';
                    $out[] = self::issue('bad', 'pinfill', 'Pins leave ' . $nm . ' position' . $s . ' ' . self::andList($pos) . ' with nothing to show', 'Every ' . $nm . ' position has to be filled by a different ' . $nm . ', pinned there or unpinned. Google and Microsoft reject pins that can’t fill every position.', 'Unpin ' . count($pos) . ' of the pinned ' . $nm . 's, or add a ' . $nm . ' pinned to position' . $s . ' ' . self::andList($pos) . '.');
                    continue;
                }
                $full = true;
                for ($p = 1; $p <= $k; $p++) {
                    $full = $full && ($pinnedTo[$p] ?? 0) > 0;
                }
                if ($full && $free > 0) {
                    $out[] = self::issue('warn', 'pinall', 'Every ' . $nm . ' position has a pin', 'Google: when every position has a pin, the ' . $free . ' unpinned ' . $nm . ($free === 1 ? '' : 's') . ' won’t show.', 'Unpin one position, or remove the unpinned ' . $nm . 's.');
                }
                for ($p = 1; $p <= $k; $p++) {
                    if (($pinnedTo[$p] ?? 0) === 1 && count($list) > $k) {
                        $out[] = self::issue('warn', 'pinone', 'Only one ' . $nm . ' pinned to position ' . $p, 'That position shows the same text every time, which cuts the combinations the platform can test.', 'If it must be pinned, pin a second ' . $nm . ' to position ' . $p . '.');
                    }
                }
                $weak = $nm === 'headline' ? 3 : 2;
                if (in_array($weak, $pins, true)) {
                    $out[] = self::issue('warn', 'pinweak', ($nm === 'headline' ? 'Headline' : 'Description') . ' pinned to position ' . $weak, 'Google doesn’t always show ' . $nm . ' position ' . $weak . ', so text pinned there can be left out.', 'Text that must appear goes in ' . ($nm === 'headline' ? 'headline position 1 or 2' : 'description position 1') . '.');
                }
            }
            $indexes = array_map(static fn (array $a): int => (int) $a['index'], $paths);
            if (in_array(2, $indexes, true) && !in_array(1, $indexes, true)) {
                $out[] = self::issue('bad', 'path2', 'Path 2 without path 1', 'The second path only shows after the first.', 'Fill path 1 first.');
            }
            if ($microsoft && $ad['url'] !== '' && $paths !== []) {
                $domain = AdCopyText::replace('/^https?:\/\//iu', '', (string) $ad['url']);
                $domain = AdCopyText::replace('/^www\./iu', '', substr($domain, 0, strcspn($domain, '/?#')));
                $len = AdCopyText::length($domain);
                foreach ($paths as $p) {
                    $len += AdCopyText::count((string) $p['clean'], 'wide');
                }
                if ($len > 67) {
                    $out[] = self::issue('bad', 'mslen', 'Domain and paths are ' . $len . ' characters', 'Microsoft allows the domain plus both paths up to 67 characters.', 'Cut ' . ($len - 67) . ' from the paths.');
                }
            }
        }

        if ($keywords !== [] && $h !== []) {
            foreach ($keywords as $kw) {
                $hits = count(array_filter($h, static fn (array $a): bool => self::keywordMatch((string) $a['text'], $kw) !== 'none'));
                $dHits = count(array_filter($d, static fn (array $a): bool => self::keywordMatch((string) $a['text'], $kw) !== 'none'));
                $titled = mb_strtoupper(mb_substr($kw, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($kw, 1, null, 'UTF-8');
                $example = AdCopyText::count($titled . ' for Small Teams', 'wide') <= 30 ? ' For example “' . $titled . ' for Small Teams”.' : '';
                if ($hits === 0) {
                    $issue = self::issue('bad', 'kw', 'No headline mentions “' . $kw . '”', 'People scan for the words they searched. A headline with the keyword shows the ad matches.', 'Write two or three headlines with “' . $kw . '” in them.' . $example);
                } elseif ($hits < 2 && count($h) >= 5) {
                    $issue = self::issue('warn', 'kw1', 'Only one headline mentions “' . $kw . '”', 'When that headline isn’t picked, the ad shows without the keyword.', 'Add one or two more headlines with “' . $kw . '”.');
                } else {
                    $issue = self::issue('ok', 'kwok', self::plural($hits, 'headline') . ' mention' . ($hits === 1 ? 's' : '') . ' “' . $kw . '”', $dHits > 0 ? 'So ' . ($dHits === 1 ? 'does 1 description' : 'do ' . $dHits . ' descriptions') . '.' : 'No description mentions it yet.', '');
                }
                $issue['keyword'] = $kw;
                $out[] = $issue;
            }
        }

        return $out;
    }

    /**
     * Copy read as a responsive search ad: headlines with descriptions, a
     * pinned headline, a path, or three headlines or more.
     *
     * @param list<array<string, mixed>> $assets
     */
    private static function isResponsiveSearchAd(array $assets): bool
    {
        $roles = array_count_values(array_map(static fn (array $a): string => (string) $a['role'], $assets));
        $pinnedHeadline = array_filter($assets, static fn (array $a): bool => $a['role'] === 'headline' && $a['pin'] !== null) !== [];
        $h = $roles['headline'] ?? 0;

        return ($h > 0 && ($roles['description'] ?? 0) > 0) || $pinnedHeadline || ($roles['path'] ?? 0) > 0 || $h >= 3;
    }

    /**
     * A path is one piece of the shown link: Microsoft refuses a slash and
     * shows a space as an underscore.
     *
     * @param list<array<string, mixed>> $assets
     */
    private static function markPathCharacters(array &$assets, bool $microsoft): void
    {
        foreach ($assets as $i => $a) {
            $text = AdCopyText::trim((string) $a['text']);
            if ($a['role'] !== 'path' || preg_match('/[\/\s]/u', $text) !== 1) {
                continue;
            }
            $assets[$i]['issues'][] = self::issue(
                $microsoft ? 'bad' : 'warn',
                'pathch',
                'Slash or space in a path',
                'A path is one piece of the shown link: Microsoft doesn’t allow “/” and shows spaces as “_”.',
                'Use a hyphen: “' . AdCopyText::replace('/[\/\s]+/u', '-', $text) . '”.'
            );
        }
    }

    /**
     * Whether every position 1..k can be filled by a different asset, each
     * pinned to one position or free: a matching, tried by backtracking
     * (at most 15 assets over 3 positions).
     *
     * @param list<?int> $pins
     * @param list<bool> $used
     */
    private static function pinsFill(array $pins, int $k, int $position = 1, array $used = []): bool
    {
        if ($position > $k) {
            return true;
        }
        foreach ($pins as $i => $pin) {
            if (($used[$i] ?? false) || ($pin !== null && $pin !== $position)) {
                continue;
            }
            $used[$i] = true;
            if (self::pinsFill($pins, $k, $position + 1, $used)) {
                return true;
            }
            $used[$i] = false;
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $ads
     * @param list<string> $skipped
     * @param list<string> $plats
     * @param list<string> $keywords
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private static function answer(array $ads, string $format, array $skipped, int $cut, array $plats, array $keywords, array $fields): array
    {
        $lines = [];
        foreach ($ads as $ad) {
            foreach ($ad['assets'] as $a) {
                $lines[] = $a;
            }
        }
        $has = static fn (array $a, callable $test): bool => array_filter($a['issues'], $test) !== [];
        $bad = static fn (array $i): bool => $i['sev'] === 'bad';
        $warn = static fn (array $i): bool => $i['sev'] === 'warn';
        $policy = static fn (array $i): bool => preg_match('/^(caps|oddcaps|rep|emoji|decor|math|gimmick|repword|risk-)/', (string) $i['code']) === 1;
        $count = static fn (callable $test): int => count(array_filter($lines, $test));

        $byField = [];
        foreach ($fields as $f) {
            $n = $over = $longest = 0;
            foreach ($lines as $a) {
                foreach ($a['counts'] as $x) {
                    if ($x['f'] === $f) {
                        $n++;
                        $over += $x['over'] > 0 ? 1 : 0;
                        $longest = max($longest, $x['n']);
                    }
                }
            }
            if ($n > 0) {
                $byField[] = self::fieldOut($f) + ['lines' => $n, 'over' => $over, 'longest' => $longest];
            }
        }

        $adBad = 0;
        foreach ($ads as $ad) {
            $adBad += count(array_filter($ad['issues'], $bad));
        }

        return [
            'platforms' => $plats,
            'keywords' => $keywords,
            'format' => $format,
            'summary' => [
                'ads' => count($ads),
                'lines' => count($lines),
                'lines_to_fix' => $count(static fn (array $a): bool => $has($a, $bad)),
                'lines_to_check' => $count(static fn (array $a): bool => !$has($a, $bad) && $has($a, $warn)),
                'over_hard_limit' => $count(static fn (array $a): bool => $has($a, static fn (array $i): bool => $i['code'] === 'len')),
                'cut_off' => $count(static fn (array $a): bool => $has($a, static fn (array $i): bool => $i['code'] === 'cut')),
                'style_or_policy' => $count(static fn (array $a): bool => $has($a, $policy)),
                'style_or_policy_to_fix' => $count(static fn (array $a): bool => $has($a, static fn (array $i): bool => $policy($i) && $bad($i))),
                'ad_problems' => $adBad,
            ],
            'fields' => $byField,
            'ads' => array_map(self::adOut(...), $ads),
            'skipped' => $skipped,
            'ads_not_checked' => $cut,
            'limits' => array_map(self::fieldOut(...), $fields),
        ];
    }

    /**
     * @param array<string, mixed> $ad
     * @return array<string, mixed>
     */
    private static function adOut(array $ad): array
    {
        $lines = array_map(static function (array $a): array {
            $issues = array_map(self::issueOut(...), $a['issues']);
            $status = 'fits';
            foreach ($a['issues'] as $i) {
                if ($i['sev'] === 'bad') {
                    $status = 'fix';
                    break;
                }
                if ($i['sev'] === 'warn') {
                    $status = 'check';
                }
            }
            $original = AdCopyText::trim((string) $a['text']);

            return [
                'role' => $a['role'],
                'index' => (int) $a['index'],
                'text' => $original,
                'pin' => $a['pin'],
                'label_guessed' => (bool) $a['guessed'],
                'counts' => array_map(static fn (array $x): array => [
                    'platform' => $x['f']['platform'],
                    'field' => $x['f']['field'],
                    'count' => $x['n'],
                    'limit' => $x['f']['limit'],
                    'hard' => $x['f']['hard'],
                    'over' => max(0, $x['over']),
                ], $a['counts']),
                'status' => $status,
                'issues' => $issues,
                'suggested' => $a['fixed'] !== $original ? $a['fixed'] : null,
                'suggested_still_over' => max(0, (int) $a['fixed_over']),
            ];
        }, $ad['assets']);

        return [
            'label' => $ad['label'],
            'text_ad_id' => $ad['text_ad_id'] ?? null,
            'issues' => array_map(self::issueOut(...), $ad['issues']),
            'lines' => $lines,
        ];
    }

    /**
     * @param array<string, mixed> $issue
     * @return array<string, mixed>
     */
    private static function issueOut(array $issue): array
    {
        $out = [
            'severity' => self::SEVERITY[$issue['sev']],
            'code' => $issue['code'],
            'what' => $issue['what'],
            'why' => $issue['why'],
            'fix' => $issue['fix'] !== '' ? $issue['fix'] : null,
        ];
        if ($issue['platforms'] !== []) {
            $out['platforms'] = $issue['platforms'];
        }
        if (isset($issue['keyword'])) {
            $out['keyword'] = $issue['keyword'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $f
     * @return array<string, mixed>
     */
    private static function fieldOut(array $f): array
    {
        return [
            'platform' => $f['platform'],
            'field' => $f['field'],
            'name' => $f['name'],
            'limit' => $f['limit'],
            'hard' => $f['hard'],
            'counts_double_width_as_2' => $f['counts'] === 'wide',
        ];
    }

    /**
     * @param list<string> $platforms
     * @return array{sev: string, code: string, what: string, why: string, fix: string, platforms: list<string>}
     */
    private static function issue(string $sev, string $code, string $what, string $why, string $fix, array $platforms = []): array
    {
        return ['sev' => $sev, 'code' => $code, 'what' => $what, 'why' => $why, 'fix' => $fix, 'platforms' => $platforms];
    }

    private static function replaceEach(string $pattern, callable $to, string $text): string
    {
        $out = preg_replace_callback($pattern, $to, $text);
        if ($out === null) {
            throw new \InvalidArgumentException('Ad text could not be read: ' . preg_last_error_msg());
        }

        return $out;
    }

    private static function normKey(string $text): string
    {
        return AdCopyText::replace('/[^\p{L}\p{N}]+/u', '', AdCopyText::lower(AdCopyText::resolveDynamic($text)['text']));
    }

    /**
     * @return array<string, true>
     */
    private static function tokens(string $text): array
    {
        $stop = array_flip(explode(' ', self::STOP_WORDS));
        $out = [];
        foreach (AdCopyText::matchAll('/[\p{L}\p{N}]+/u', AdCopyText::lower(AdCopyText::resolveDynamic($text)['text'])) as $w) {
            if (!isset($stop[$w])) {
                $out[$w] = true;
            }
        }

        return $out;
    }

    /**
     * @param array<string, true> $a
     * @param array<string, true> $b
     */
    private static function jaccard(array $a, array $b): float
    {
        $both = count(array_intersect_key($a, $b));
        $union = count($a) + count($b) - $both;

        return $union > 0 ? $both / $union : 0.0;
    }

    private static function stem(string $w): string
    {
        if (AdCopyText::length($w) <= 3) {
            return $w;
        }

        return AdCopyText::replace('/(?:es|s)$/uD', '', AdCopyText::replace('/ies$/uD', 'y', $w));
    }

    private static function titleWord(string $w): string
    {
        return mb_substr($w, 0, 1, 'UTF-8') . AdCopyText::lower(mb_substr($w, 1, null, 'UTF-8'));
    }

    /**
     * @param list<string> $items
     */
    private static function andList(array $items): string
    {
        if (count($items) < 2) {
            return implode('', $items);
        }

        return implode(', ', array_slice($items, 0, -1)) . ' and ' . $items[count($items) - 1];
    }

    private static function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }
}
