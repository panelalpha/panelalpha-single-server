<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The project limit a single-server licence names: as in the old panel,
 * another project is refused once the panel holds the licence's
 * `instance_limit`. Community and Multi have none.
 */
interface LicenceProjectLimit
{
    /**
     * The licence's panel-wide project limit, or null when it names none (a
     * source build, a test, a licence without one, or Multi).
     */
    public function limit(): ?int;
}
