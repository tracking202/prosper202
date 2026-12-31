<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * An ad group ExportReader read. A \stdClass, as the checks were written
 * for, with its fields declared: an export can hold tens of thousands of
 * rows, and a declared field takes a fraction of a dynamic one's memory.
 */
final class ExportGroup extends \stdClass
{
    public mixed $campaign = null;
    public mixed $name = null;
    /** Its keywords, the live ones, its live ads and the responsive search ads of those. */
    public int $keywords = 0;
    public int $liveKeywords = 0;
    public int $liveAds = 0;
    public int $liveRsas = 0;
    public mixed $explicit = null;
    public mixed $status = null;
    public mixed $live = null;
    public mixed $c = null;
}
