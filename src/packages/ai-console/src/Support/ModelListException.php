<?php

namespace PanelAlpha\AiConsole\Support;

use RuntimeException;

/** The provider did not list its models: its message is shown to the user as it is. */
final class ModelListException extends RuntimeException {}
