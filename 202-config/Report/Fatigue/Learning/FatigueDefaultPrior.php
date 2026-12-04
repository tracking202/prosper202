<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

use Prosper202\Report\Fatigue\FatigueModel;

/** FatigueModel's own prior, the one every account starts from. */
final class FatigueDefaultPrior implements FatiguePriorSource
{
    public function prior(): array
    {
        return FatigueModel::prior([]);
    }

    public function name(): string
    {
        return 'default';
    }
}
