<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * A queued job that changes something outside the panel's own database (an
 * Engine, a DNS or e-mail server, a webhook receiver). A demo panel takes such
 * jobs off the queue unrun ({@see \PanelAlpha\ClientArea\Support\DemoMode}).
 */
interface ChangesOutsideThePanel {}
