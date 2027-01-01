<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * Thrown by a learner, or by its subjects(), that reached
 * LearningContext::$deadline before it finished. When it had the whole cron
 * budget it is recorded as a check that did not finish
 * (LearningRun::OUT_OF_TIME_LIMIT); otherwise nothing is written and the
 * subject stays due.
 */
final class LearningOutOfTime extends \RuntimeException
{
}
