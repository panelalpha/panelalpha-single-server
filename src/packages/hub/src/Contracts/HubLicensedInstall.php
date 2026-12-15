<?php

namespace PanelAlpha\Hub\Contracts;

/**
 * A panel whose licence the licence server knows by the panel's install id
 * (licensing v2: the `app_id`, with or without a licence key stored on the
 * panel). While it is not paired it asks the Hub for a GO! token by its
 * install id, as a panel with a licence key does (contract §10, 2.). Not part
 * of `HubPanel`: a product without licences (Community) does not implement it.
 */
interface HubLicensedInstall
{
    /**
     * Whether the panel holds a paid licence now, read from what the panel
     * keeps (never the licence server): the Hub decides again on every call.
     */
    public function hasPaidLicence(): bool;
}
