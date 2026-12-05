<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * Thrown by a learner that reached LearningContext::$deadline before it
 * finished. It says nothing about the subject's data, so the run records
 * nothing for it and the subject stays due (no failure is counted).
 */
final class LearningOutOfTime extends \RuntimeException
{
}
