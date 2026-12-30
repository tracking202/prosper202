<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * Clicks ClickDeletion will not delete: an app install names each one, and
 * the install's goal outcomes would keep counting what the click's deleted
 * conversions paid. Nothing of these clicks was written.
 */
final class ClickDeletionRefused extends \RuntimeException
{
    /** @param array<int, int> $installsByClick click id => how many installs name it */
    public function __construct(public readonly array $installsByClick)
    {
        parent::__construct(
            'An app install was attributed to click' . (count($installsByClick) > 1 ? 's ' : ' ')
            . implode(', ', array_keys($installsByClick)) . ', so ' . (count($installsByClick) > 1 ? 'they are' : 'it is')
            . ' not deleted: the install\'s goal outcomes would still count what the click\'s conversions paid.'
        );
    }
}
