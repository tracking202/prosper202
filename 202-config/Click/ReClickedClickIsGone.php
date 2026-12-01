<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * A re-click (rtr.php, ?lpr=) found the visitor's last click, and by the
 * time its transaction locked the click the click had no rows: automatic
 * deletion removed it in between (invariants/click.md CLICK-31). Nothing was
 * written. The visit is asked again, and with the click gone it is a new
 * click, as a re-click that finds none is.
 */
final class ReClickedClickIsGone extends \RuntimeException
{
    public function __construct(public readonly int $clickId)
    {
        parent::__construct('The re-clicked click ' . $clickId . ' was deleted before its re-click locked it');
    }
}
