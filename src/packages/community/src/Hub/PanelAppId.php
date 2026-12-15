<?php

namespace PanelAlpha\Community\Hub;

use PanelAlpha\ClientArea\Settings\PanelAppId as SharedPanelAppId;

/**
 * The panel's own install id (`app_id`, hub-connect-contract.md §11), as
 * Community names it. The id is read and made by the Client Area's
 * {@see SharedPanelAppId}, which the paid Admin Area uses too, so every edition
 * sends the same id; this class is kept for the code that names it.
 */
final class PanelAppId
{
    public const string SETTING = SharedPanelAppId::SETTING;

    public function __construct(
        private readonly SharedPanelAppId $appId,
    ) {}

    /** The stored id; one is made and kept when the row is missing. */
    public function get(): string
    {
        return $this->appId->get();
    }
}
