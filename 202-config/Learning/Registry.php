<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * Every learned setting the layer runs, in one place. A class listed here
 * implements LearnedSetting and is built with no arguments; the cron, the
 * API's /learning and the page list exactly these.
 */
final class Registry
{
    /** @var list<class-string<LearnedSetting>> */
    public const array SETTINGS = [
        \Prosper202\Destinations\RefundRate::class,
    ];

    /** @var array<string, LearnedSetting> by key, in the order given */
    private readonly array $byKey;

    /** @param list<LearnedSetting> $settings */
    public function __construct(array $settings)
    {
        $byKey = [];
        foreach ($settings as $setting) {
            $key = $setting->key();
            if (preg_match('/^[a-z0-9_.]{1,64}$/D', $key) !== 1) {
                throw new \LogicException(get_class($setting) . "'s key '{$key}' is not [a-z0-9_.], 1 to 64 characters");
            }
            if (str_ends_with($key, LearningRun::LISTING_SUFFIX) || strlen(LearningRun::listingKey($key)) > 64) {
                throw new \LogicException(get_class($setting) . "'s key '{$key}' leaves no room for '"
                    . LearningRun::LISTING_SUFFIX
                    . "', or ends in it: that is where a listing that did not finish is recorded");
            }
            if (isset($byKey[$key])) {
                throw new \LogicException("Two learned settings have the key '{$key}': " . get_class($byKey[$key]) . ' and ' . get_class($setting));
            }
            if ($setting->version() < 1) {
                throw new \LogicException(get_class($setting) . "'s version must be at least 1, got " . $setting->version());
            }
            $byKey[$key] = $setting;
        }
        $this->byKey = $byKey;
    }

    /** The settings listed in SETTINGS. */
    public static function installed(): self
    {
        return new self(array_map(static fn (string $class): LearnedSetting => new $class(), self::SETTINGS));
    }

    /** @return list<LearnedSetting> */
    public function all(): array
    {
        return array_values($this->byKey);
    }

    public function find(string $key): ?LearnedSetting
    {
        return $this->byKey[$key] ?? null;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->byKey);
    }
}
