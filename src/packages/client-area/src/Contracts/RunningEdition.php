<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The edition the panel runs right now (`/home` `app.edition`, for display and
 * telemetry). It differs from {@see PanelEdition} only on a paid image whose
 * licence does not cover it: the panel keeps its mode and users but runs as
 * Community, and must not be named as a paid edition.
 */
interface RunningEdition
{
    /** One of the {@see PanelEdition} constants. */
    public function running(): string;
}
