<?php

namespace PanelAlpha\ClientArea\Jobs\WordPress;

use RuntimeException;

/**
 * An install step that did not end in time; its message is the reason the
 * install shows.
 */
final class InstallStuckException extends RuntimeException {}
