<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * A campaign ExportReader read, with what its rows filled in. A \stdClass, as the checks were written
 * for, with its fields declared: an export can hold tens of thousands of
 * rows, and a declared field takes a fraction of a dynamic one's memory.
 */
final class ExportCampaign extends \stdClass
{
    public mixed $name = null;
    public mixed $rows = null;
    public mixed $kw = null;
    /** Its ad groups, and the live ones of them. */
    public int $groups = 0;
    public int $liveGroups = 0;
    public ?int $imprBlock = null;
    public ?int $clicksBlock = null;
    public ?int $costBlock = null;
    public ?int $convBlock = null;
    public ?int $valueBlock = null;
    /** @var array<string, array<int, true>> */
    public array $incomplete = [];
    /** @var array<int, array{impr?: float, clicks?: float}> */
    public array $reportCoverage = [];
    public bool $moneyScopesMatch = true;
    public bool $keywordScopeMatches = false;
    public float $utmReportClicks = NAN;
    public bool $hasActivity = false;
    public bool $costColumn = false;
    public bool $convColumn = false;
    public mixed $statRows = null;
    public mixed $impr = null;
    public mixed $clicks = null;
    public mixed $cost = null;
    public mixed $conv = null;
    public mixed $value = null;
    public mixed $statusCol = null;
    public mixed $fromKw = null;
    public mixed $ctype = null;
    public mixed $networks = null;
    public mixed $budget = null;
    public mixed $bid = null;
    public mixed $tcpa = null;
    public mixed $troas = null;
    public mixed $cstatus = null;
    public mixed $reason = null;
    public mixed $rotation = null;
    public mixed $locopt = null;
    public mixed $is = null;
    public mixed $lostb = null;
    public mixed $lostr = null;
    public mixed $bidL = null;
    public mixed $smart = null;
    public mixed $valueBid = null;
    public mixed $manual = null;
    public mixed $type = null;
    public mixed $live = null;
    public mixed $limited = null;
    public mixed $isv = null;
    public mixed $lostbv = null;
    public mixed $lostrv = null;
    public mixed $tracked = null;
    public mixed $googleConv = null;
    public mixed $googleValue = null;
    public mixed $trackedConv = null;
    public mixed $trackedValue = null;
    /** The share of the row's clicks whose sales its count covers (TrackedSales; 1 for Google's own). */
    public mixed $cover = null;
    public mixed $trackedCover = null;
    /** Whose count conv holds now: TrackedSales::PROSPER202 or TrackedSales::GOOGLE. */
    public mixed $countedBy = null;
}
