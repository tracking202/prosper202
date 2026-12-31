<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * An ad ExportReader read. A \stdClass, as the checks were written
 * for, with its fields declared: an export can hold tens of thousands of
 * rows, and a declared field takes a fraction of a dynamic one's memory.
 */
final class ExportAd extends \stdClass
{
    public mixed $campaign = null;
    public mixed $adgroup = null;
    public mixed $status = null;
    public mixed $gstatus = null;
    public mixed $cstatus = null;
    public mixed $impr = null;
    public mixed $clicks = null;
    public mixed $cost = null;
    public mixed $conv = null;
    public mixed $value = null;
    public mixed $H = null;
    public mixed $HP = null;
    public mixed $D = null;
    public mixed $DP = null;
    public mixed $type = null;
    public mixed $path1 = null;
    public mixed $path2 = null;
    public mixed $url = null;
    public mixed $strength = null;
    public mixed $approval = null;
    public mixed $hasPins = null;
    public mixed $live = null;
}
