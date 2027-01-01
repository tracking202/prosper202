<?php

declare(strict_types=1);

namespace Prosper202\AgentGuard;

/**
 * The spend guard's policy: its shape, the one an account starts from, and
 * the names of the writes Prosper202 itself checks.
 *
 * Every write a guarded key makes through the API is one of these tools
 * (RouteTool): pausing or turning on a ChatGPT Ads campaign, ad group or ad,
 * setting an ad group's bid target, setting a tracking template or event
 * settings, deleting, or another setup change. A tool for one area (`campaigns.write`,
 * `rotators.delete`) takes the place of the general one when the policy
 * names it. Tools an agent runs elsewhere (an ad platform's own budget or
 * bid tools) are added under their own names and checked with
 * POST /agent-guard/check.
 */
final class Policy
{
    public const VERSION = 1;
    /** The most changes in 24 hours a policy may allow: GuardStore reads one more than this to count them. */
    public const MAX_CHANGES_PER_24H = 5000;
    /** How far back the kill switch looks for what agents changed, in hours, until an owner says otherwise. */
    public const PAUSE_HOURS = 72;

    /** Prosper202's own writes, as RouteTool names them. */
    public const PAUSE_TOOLS = ['ad_campaign_pause', 'ad_group_pause', 'ad_pause'];
    public const ENABLE_TOOLS = ['ad_campaign_activate', 'ad_group_activate', 'ad_activate'];
    public const TEMPLATE_TOOL = 'ad_tracking_template';
    public const EVENT_SETTINGS_TOOL = 'ad_event_settings';
    public const AD_GROUP_TARGET_TOOL = 'ad_group_set_target';
    public const DELETE_TOOL = 'delete';
    public const SETUP_TOOL = 'setup_change';

    private const TOP_KEYS = ['version', 'mode', 'currency', 'default_action', 'caps', 'steps', 'approval', 'kill_switch', 'anomaly', 'audit', 'tools'];
    private const GROUP_KEYS = [
        'caps' => ['daily_spend', 'monthly_spend', 'campaign_daily_budget'],
        'steps' => ['max_budget_change_pct', 'max_bid_change_pct', 'max_budget_cut_pct', 'max_changes_per_24h', 'cooldown_hours'],
        'approval' => ['any_increase', 'budget_increase_over', 'new_spend'],
        'kill_switch' => ['target_cpa', 'cpa_multiple', 'hours', 'min_spend', 'roas_floor', 'pause_hours'],
        'anomaly' => ['spend_multiple', 'baseline_hours'],
    ];
    private const TOOL_KEYS = ['kind', 'action', 'campaign_arg', 'value_arg', 'scale'];
    private const NAME = '/^[A-Za-z0-9_.\-]{1,64}$/D';

    private function __construct()
    {
    }

    /**
     * The policy an account has until it saves its own, in force from the
     * start: whatever adds spend (a raise of a budget or bid, turning
     * something on) asks a person first, spend may be lowered, pausing is
     * always allowed, and deletes and other setup changes run. No spend caps
     * until they are set.
     *
     * @return array<string, mixed>
     */
    public static function starting(string $currency): array
    {
        $tools = [];
        foreach (self::PAUSE_TOOLS as $name) {
            $tools[$name] = ['kind' => 'pause', 'action' => 'check', 'campaign_arg' => 'object_id'];
        }
        foreach (self::ENABLE_TOOLS as $name) {
            $tools[$name] = ['kind' => 'enable', 'action' => 'check', 'campaign_arg' => 'object_id'];
        }
        $tools[self::TEMPLATE_TOOL] = ['kind' => 'other', 'action' => 'allow'];
        $tools[self::EVENT_SETTINGS_TOOL] = ['kind' => 'other', 'action' => 'allow'];
        $tools[self::AD_GROUP_TARGET_TOOL] = [
            'kind' => 'bid', 'action' => 'check', 'campaign_arg' => 'object_id', 'value_arg' => 'target_micros', 'scale' => 1000000,
        ];
        $tools[self::DELETE_TOOL] = ['kind' => 'delete', 'action' => 'allow'];
        $tools[self::SETUP_TOOL] = ['kind' => 'other', 'action' => 'allow'];

        return [
            'version' => self::VERSION,
            'mode' => 'enforce',
            'currency' => $currency,
            'default_action' => 'ask',
            'caps' => ['daily_spend' => 0, 'monthly_spend' => 0, 'campaign_daily_budget' => 0],
            'steps' => ['max_budget_change_pct' => 20, 'max_bid_change_pct' => 15, 'max_budget_cut_pct' => 0, 'max_changes_per_24h' => 12, 'cooldown_hours' => 24],
            'approval' => ['any_increase' => true, 'budget_increase_over' => 0, 'new_spend' => true],
            'kill_switch' => ['target_cpa' => 0, 'cpa_multiple' => 1, 'hours' => 6, 'min_spend' => 0, 'roas_floor' => 0, 'pause_hours' => self::PAUSE_HOURS],
            'anomaly' => ['spend_multiple' => 3, 'baseline_hours' => 24],
            'audit' => GuardEngine::AUDIT_FIELDS,
            'tools' => $tools,
        ];
    }

    /**
     * The policy a person starts over from when the stored one does not read:
     * a dry run, so nothing a held key sends runs until they have looked, and
     * deletes ask.
     *
     * @return array<string, mixed>
     */
    public static function startingOver(string $currency): array
    {
        $policy = self::starting($currency);
        $policy['mode'] = 'dry_run';
        $policy['tools'][self::DELETE_TOOL]['action'] = 'ask';

        return $policy;
    }

    /**
     * Every way $p is not a policy, keyed by the field it names. Unknown
     * keys are refused, never dropped, and a value is never coerced.
     *
     * @return array<string, string>
     */
    public static function errors(mixed $p): array
    {
        if (!is_array($p) || ($p !== [] && array_is_list($p))) {
            return ['policy' => 'A JSON object with mode, tools and the limits.'];
        }
        $e = [];
        foreach (array_diff(array_keys($p), self::TOP_KEYS) as $k) {
            $e['policy.' . $k] = 'Not a field of the policy. Valid: ' . implode(', ', self::TOP_KEYS) . '.';
        }
        foreach (['mode', 'tools'] as $required) {
            if (!array_key_exists($required, $p)) {
                $e['policy.' . $required] = 'Required.';
            }
        }
        if (array_key_exists('version', $p) && !(is_int($p['version']) && $p['version'] >= 1)) {
            $e['policy.version'] = 'A whole number of 1 or more, which the log keeps with each decision.';
        }
        if (array_key_exists('currency', $p) && !(is_string($p['currency']) && preg_match('/^[A-Z]{3}$/D', $p['currency']) === 1)) {
            $e['policy.currency'] = 'A three-letter currency code, like USD: the currency of the caps and of the spend they are held to.';
        }
        if (array_key_exists('default_action', $p) && !in_array($p['default_action'], ['allow', 'ask', 'deny'], true)) {
            $e['policy.default_action'] = 'allow, ask or deny: what a tool the policy does not list gets.';
        }
        foreach (self::GROUP_KEYS as $group => $keys) {
            if (!array_key_exists($group, $p)) {
                continue;
            }
            $g = $p[$group];
            if (!is_array($g) || ($g !== [] && array_is_list($g))) {
                $e['policy.' . $group] = 'An object with ' . implode(', ', $keys) . '.';
                continue;
            }
            foreach ($g as $k => $v) {
                $field = 'policy.' . $group . '.' . $k;
                if (!in_array($k, $keys, true)) {
                    $e[$field] = 'Not a field of ' . $group . '. Valid: ' . implode(', ', $keys) . '.';
                } elseif (in_array($k, GuardEngine::SWITCHES, true)) {
                    if (!is_bool($v)) {
                        $e[$field] = 'true or false.';
                    }
                } elseif (!((is_int($v) || is_float($v)) && is_finite((float) $v) && $v >= 0)) {
                    $e[$field] = 'A number of 0 or more; 0 turns it off.';
                } elseif ($k === 'max_changes_per_24h' && $v > self::MAX_CHANGES_PER_24H) {
                    $e[$field] = 'At most ' . self::MAX_CHANGES_PER_24H . '; 0 turns it off.';
                } elseif ($k === 'max_budget_cut_pct' && $v >= 100) {
                    $e[$field] = 'Under 100: no cut is larger than the whole budget. 0 turns it off.';
                } elseif ($k === 'pause_hours' && $v > GuardStore::KEEP_DAYS * 24) {
                    $e[$field] = 'At most ' . GuardStore::KEEP_DAYS * 24 . ', the ' . GuardStore::KEEP_DAYS . ' days the log is kept; 0 pauses nothing.';
                }
            }
        }
        if (array_key_exists('audit', $p)) {
            $audit = $p['audit'];
            if (!is_array($audit) || !array_is_list($audit)) {
                $e['policy.audit'] = 'A list of the fields each log entry keeps: ' . implode(', ', GuardEngine::AUDIT_FIELDS) . '.';
            } else {
                foreach ($audit as $i => $f) {
                    if (!is_string($f) || !in_array($f, GuardEngine::AUDIT_FIELDS, true)) {
                        $e['policy.audit.' . $i] = 'Not a log field. Valid: ' . implode(', ', GuardEngine::AUDIT_FIELDS) . '.';
                    }
                }
            }
        }
        if (array_key_exists('tools', $p)) {
            $tools = $p['tools'];
            if (!is_array($tools) || ($tools !== [] && array_is_list($tools))) {
                $e['policy.tools'] = 'An object of tool name to its rule ({"kind": …, "action": …}).';
            } elseif (count($tools) > 200) {
                $e['policy.tools'] = 'At most 200 tools.';
            } else {
                foreach ($tools as $name => $t) {
                    $field = 'policy.tools.' . $name;
                    if (!is_string($name) || preg_match(self::NAME, $name) !== 1) {
                        $e[$field] = 'A tool name is letters, numbers, dots, underscores or hyphens, up to 64.';
                        continue;
                    }
                    if (!is_array($t) || ($t !== [] && array_is_list($t))) {
                        $e[$field] = 'An object with kind and action.';
                        continue;
                    }
                    foreach (array_diff(array_keys($t), self::TOOL_KEYS) as $k) {
                        $e[$field . '.' . $k] = 'Not a field of a tool. Valid: ' . implode(', ', self::TOOL_KEYS) . '.';
                    }
                    foreach (['campaign_arg', 'value_arg'] as $k) {
                        if (array_key_exists($k, $t) && !(is_string($t[$k]) && preg_match(self::NAME, $t[$k]) === 1)) {
                            $e[$field . '.' . $k] = 'The name of the tool\'s argument, letters, numbers, dots, underscores or hyphens.';
                        }
                    }
                    if (array_key_exists('scale', $t) && !((is_int($t['scale']) || is_float($t['scale'])) && is_finite((float) $t['scale']) && $t['scale'] > 0)) {
                        $e[$field . '.scale'] = 'A number over 0 the value is divided by (1000000 for micros).';
                    }
                }
            }
        }
        if ($e !== []) {
            return $e;
        }
        foreach (GuardEngine::validatePolicy($p) as $i => $message) {
            $e['policy.' . ($i === 0 ? 'rules' : 'rules.' . $i)] = $message;
        }

        return $e;
    }

    /**
     * The policy as stored and answered: every group present, so a reader
     * never has to know a default. A limit the policy leaves out takes its
     * value in starting().
     *
     * @param array<string, mixed> $p a policy errors() accepts
     * @return array<string, mixed>
     */
    public static function normalized(array $p, string $accountCurrency): array
    {
        $start = self::starting($accountCurrency);
        $out = [
            'version' => $p['version'] ?? self::VERSION,
            'mode' => $p['mode'],
            'currency' => $p['currency'] ?? $accountCurrency,
            'default_action' => $p['default_action'] ?? 'ask',
        ];
        foreach (array_keys(self::GROUP_KEYS) as $group) {
            $given = $p[$group] ?? [];
            $out[$group] = [];
            foreach (self::GROUP_KEYS[$group] as $k) {
                // A limit left out is the starting one, never 0: 0 turns a limit off.
                $out[$group][$k] = array_key_exists($k, $given) ? $given[$k] : $start[$group][$k];
            }
        }
        $out['audit'] = $p['audit'] ?? $start['audit'];
        $out['tools'] = $p['tools'];

        return $out;
    }
}
