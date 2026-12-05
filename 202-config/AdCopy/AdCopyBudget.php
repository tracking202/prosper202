<?php

declare(strict_types=1);

namespace Prosper202\AdCopy;

/**
 * Which ads one check takes, decided ad by ad as they are read: at most
 * MAX_ADS ads and MAX_LINES lines, and no ad of more than MAX_LINES_PER_AD
 * lines. The readers ask it while reading, so they hold only the ads that
 * will be checked and count the rest, and AdCopyCheck asks it of saved text
 * ads, so both are cut the same way.
 */
final class AdCopyBudget
{
    private int $offered = 0;
    private int $lines = 0;
    private int $notChecked = 0;

    /**
     * @return 'check'|'too_long'|'not_checked'
     */
    public function admit(int $lines): string
    {
        $this->offered++;
        if ($this->offered > AdCopyCheck::MAX_ADS) {
            $this->notChecked++;

            return 'not_checked';
        }
        if ($lines > AdCopyCheck::MAX_LINES_PER_AD) {
            return 'too_long';
        }
        if ($this->lines + $lines > AdCopyCheck::MAX_LINES) {
            $this->notChecked++;

            return 'not_checked';
        }
        $this->lines += $lines;

        return 'check';
    }

    /** Whether the next ad offered can only be counted, not checked. */
    public function full(): bool
    {
        return $this->offered >= AdCopyCheck::MAX_ADS;
    }

    /** Ads offered so far, checked or not. */
    public function offered(): int
    {
        return $this->offered;
    }

    /** Ads past MAX_ADS or MAX_LINES. */
    public function notChecked(): int
    {
        return $this->notChecked;
    }

    /** What `skipped` says of an ad of more than MAX_LINES_PER_AD lines. */
    public static function tooLong(string $label, int $lines): string
    {
        return $label . ' (' . $lines . ' lines; one ad takes at most ' . AdCopyCheck::MAX_LINES_PER_AD
            . ', so put a line of --- between ads)';
    }
}
