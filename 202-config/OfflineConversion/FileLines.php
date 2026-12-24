<?php

declare(strict_types=1);

namespace Prosper202\OfflineConversion;

use Prosper202\Consent\RecordedYes;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\RowCurrency;

/**
 * One file's lines, written a conversion at a time as OfflineExport::query()
 * reads them, and the count of every conversion left out and why.
 */
final class FileLines
{
    /** @var array<string, int> */
    private array $leftOut;
    private int $conversions = 0;
    private int $rows = 0;
    private ClickSeconds $seconds;

    /**
     * @param resource|null $handle null writes nothing and only counts
     * @param \Closure(string): bool $mayBeEuropean whether an address may be a European visitor's
     */
    public function __construct(
        private ExportOptions $options,
        private string $zone,
        private string $currency,
        private $handle,
        private \Closure $mayBeEuropean
    ) {
        $this->leftOut = array_fill_keys(LeftOut::values(), 0);
        $this->seconds = new ClickSeconds();
    }

    /** @param array<string, mixed> $row */
    public function add(array $row): void
    {
        $format = $this->options->format;
        $convId = StoredRow::int($row, 'conv_id');
        $time = StoredRow::int($row, 'conv_time');
        // Before the name filter: the platforms' API references key a
        // duplicate by click and second alone, so a URL for one name leaves
        // the other names' seconds to them.
        $key = $format->secondKey(OfflineExport::ids($row, $format));
        if ($key !== null) {
            $time = $this->seconds->take($key, $time, $convId);
        }
        $stored = StoredRow::nullableText($row, 'conversion_name');
        $name = $this->options->conversionName ?? ($stored !== '' ? $stored : null);
        if ($this->options->onlyConversionName !== null && $name !== $this->options->onlyConversionName) {
            return;
        }
        $this->conversions++;
        $reason = OfflineExport::reasonFor($row, $this->options, $name);
        $consent = [$this->options->adUserData, $this->options->adPersonalization];
        // Asked last: only a conversion that would be a line has its address placed.
        if ($reason === null && $format->takesConsent()) {
            $consent = $this->consent($row);
            $reason = $consent === null ? LeftOut::NO_RECORDED_YES : null;
        }
        $limit = $format->rowLimit();
        if ($reason === null && $limit !== null && $this->rows >= $limit) {
            $reason = LeftOut::OVER_ROW_LIMIT;
        }
        if ($reason !== null) {
            $this->leftOut[$reason->value]++;
            return;
        }
        if ($this->handle !== null && $name !== null && $consent !== null) {
            OfflineExport::put($this->handle, $format->cells(
                OfflineExport::ids($row, $format),
                $name,
                $format->time($time, $this->zone),
                $format->value(Amount::toUnits(StoredRow::text($row, 'counted_amount'))),
                RowCurrency::read(StoredRow::text($row, 'currency')),
                $convId,
                $consent[0],
                $consent[1]
            ));
        }
        $this->rows++;
    }

    /**
     * A Google line's two consent columns: what the account states, or, for
     * a visitor who may be in Europe, their recorded yes. Null when they
     * have none, and the conversion is left out.
     *
     * @param array<string, mixed> $row
     * @return array{0: Consent|null, 1: Consent|null}|null
     */
    private function consent(array $row): ?array
    {
        [$userData, $personalization] = [$this->options->adUserData, $this->options->adPersonalization];
        if (!($this->mayBeEuropean)(StoredRow::nullableText($row, 'ip_address') ?? '')) {
            return [$userData, $personalization];
        }
        $signals = RecordedYes::signals(['ad_user_data' => $userData?->value, 'ad_personalization' => $personalization?->value]);
        if ($signals === null || !RecordedYes::isYes(StoredRow::nullableInt($row, 'recorded_yes'))) {
            return null;
        }

        return [Consent::from($signals['ad_user_data']), Consent::tryFrom($signals['ad_personalization'] ?? '')];
    }

    public function summary(): ExportSummary
    {
        return new ExportSummary(
            $this->options->format,
            $this->options->from(),
            $this->options->now,
            $this->zone,
            $this->currency,
            $this->conversions,
            $this->rows,
            $this->leftOut
        );
    }
}
