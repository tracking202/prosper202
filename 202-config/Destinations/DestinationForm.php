<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Http\PostedId;

/**
 * Setup › Destinations' edit form, read into the patch DestinationStore::
 * update() takes. Settings are replaced whole there, so the patch starts
 * from the stored ones and a setting the form does not show keeps its value.
 * A credential left blank is left out: the page saves with
 * $keepUnnamedCredentials, so blank means keep.
 */
final class DestinationForm
{
    /** Blank rows offered for a new event parameter or per-campaign action. */
    public const BLANK_ROWS = 2;

    /** Display the stored share as a percentage without rounding it to whole basis points. */
    public static function refundPercent(float $rate): string
    {
        // Shift the decimal point on the stored representation. Multiplying the
        // float first can introduce extra digits, and small shares may use e-notation.
        [$number, $power] = array_pad(explode('e', json_encode($rate, JSON_THROW_ON_ERROR)), 2, '0');
        [$whole, $fraction] = array_pad(explode('.', $number), 2, '');
        $digits = $whole . $fraction;
        $point = strlen($whole) + (int) $power + 2;
        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point) . $digits;
            $point = 1;
        }
        $digits = str_pad($digits, $point, '0');
        $left = ltrim(substr($digits, 0, $point), '0');
        $right = rtrim(substr($digits, $point), '0');

        return ($left === '' ? '0' : $left) . ($right === '' ? '' : '.' . $right);
    }

    /**
     * @param array<string, mixed> $post the posted form
     * @param array<string, mixed> $destination as DestinationStore::get() shapes it
     * @return array{name: string, settings: array<string, mixed>, credentials?: array<string, string>}
     */
    public static function patch(array $post, array $destination, DestinationType $type): array
    {
        $str = static fn (string $key): string => self::text($post, $key);
        $settings = (array) $destination['settings'];
        unset($settings['settings_invalid']);

        if (($post['all_campaigns'] ?? '') === '1') {
            $settings['campaign_ids'] = [];
        } else {
            $ids = self::ids($post['campaign_ids'] ?? [], 'settings.campaign_ids', 'campaign_ids');
            if ($ids === []) {
                throw new DestinationInputException('settings.campaign_ids', 'Pick the campaigns it sends, or tick Every campaign.');
            }
            $settings['campaign_ids'] = $ids;
        }
        $settings['send_user_data'] = ($post['send_user_data'] ?? '') === '1';
        if (array_key_exists('ip_address', $post)) {
            $ip = $str('ip_address');
            unset($settings['ip_address']);
            if ($ip !== VisitorIp::FULL) {
                $settings['ip_address'] = $ip;
            }
        }
        if (array_key_exists('refund_rate_percent', $post)) {
            // Blank uses the account's own refunds (RefundRate); a percent is kept as the share it names, and a type
            // whose platform takes refunds back refuses one (DestinationStore).
            $saved = $settings[RefundRate::SETTING] ?? null;
            $percent = $str('refund_rate_percent');
            if ($percent === '') {
                unset($settings[RefundRate::SETTING]);
            } elseif ((!is_float($saved) && !is_int($saved)) || $percent !== self::refundPercent($saved)) {
                if (preg_match('/\A[0-9]{1,2}(\.[0-9]{1,2})?\z/D', $percent) !== 1) {
                    throw new DestinationInputException('settings.' . RefundRate::SETTING, 'Expected refunds must be a percent from 0 to ' . (RefundRate::MAX * 100) . ', such as 4 or 2.5, or blank to learn it from your refunds.');
                }
                $settings[RefundRate::SETTING] = RefundRate::parse(round((float) $percent / 100, 4));
            }
        }
        if ($type->takesConsent()) {
            $settings['consent'] = array_filter(['ad_user_data' => $str('ad_user_data'), 'ad_personalization' => $str('ad_personalization')], static fn (string $v): bool => $v !== '');
        }
        $settings = $type->formSettings($post, $settings);

        $patch = ['name' => $str('name'), 'settings' => $settings];
        $credentials = [];
        foreach ($type->credentialKeys() as $key) {
            if ($str($key) !== '') {
                $credentials[$key] = $str($key);
            }
        }
        if ($credentials !== []) {
            $patch['credentials'] = $credentials;
        }

        return $patch;
    }

    /**
     * The rows of two parallel lists where the second is filled: a row with
     * a blank second value is one the operator removed.
     *
     * @param array<string, mixed> $post
     * @return list<array{0: string, 1: string}>
     */
    public static function pairs(array $post, string $first, string $second, string $field, string $firstMissing): array
    {
        $a = $post[$first] ?? [];
        $b = $post[$second] ?? [];
        if (!is_array($a) || !is_array($b) || !array_is_list($a) || !array_is_list($b) || count($a) !== count($b) || count($a) > 600) {
            throw new DestinationInputException($field, 'The form\'s rows could not be read; reload the page and try again.');
        }
        $out = [];
        foreach ($a as $i => $one) {
            $one = is_string($one) ? trim($one) : '';
            $two = is_string($b[$i]) ? trim($b[$i]) : '';
            if ($two === '') {
                continue;
            }
            if ($one === '') {
                throw new DestinationInputException($field, $firstMissing);
            }
            $out[] = [$one, $two];
        }

        return $out;
    }

    /** A posted text field, trimmed; '' when it is absent or not text. */
    public static function text(array $post, string $key): string
    {
        return is_string($post[$key] ?? null) ? trim($post[$key]) : '';
    }

    /** @return list<int> */
    public static function ids(mixed $posted, string $field, string $name): array
    {
        if (!is_array($posted) || !array_is_list($posted)) {
            throw new DestinationInputException($field, $name . ' could not be read; reload the page and try again.');
        }
        $ids = [];
        foreach ($posted as $value) {
            $id = PostedId::read($value) ?? throw new DestinationInputException($field, $name . ' names a campaign from the list.');
            $ids[$id] = $id;
        }

        return array_values($ids);
    }
}
