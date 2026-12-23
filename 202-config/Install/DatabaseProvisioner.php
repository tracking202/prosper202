<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * How a host makes a database and its user. The engine is the same whichever
 * is used: AdminProvisioner runs SQL as an administrator, ExistingProvisioner
 * takes what the host's panel made. A panel with an API of its own (cPanel's
 * UAPI) is a third implementation of this interface.
 */
interface DatabaseProvisioner
{
    /**
     * Refuse now, while nothing is written, what apply() could not do.
     *
     * @throws InstallProblem
     */
    public function check(DatabaseTarget $target): void;

    /**
     * Leave $target connecting to its database. Safe to run again.
     *
     * @return bool whether anything was made
     * @throws InstallProblem
     */
    public function apply(DatabaseTarget $target): bool;
}
