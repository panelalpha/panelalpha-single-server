<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether the first-run wizard is still owed: single-user mode is active and
 * the panel has no user yet. Only the Community package has the wizard.
 */
interface SetupState
{
    /**
     * Reads storage, so the answer can change between two calls in a request.
     *
     * @phpstan-impure
     */
    public function required(): bool;

    /**
     * Whether the wizard is closed although the panel still has no account
     * (`app.setup_blocked`): the delivered first-user variables could not
     * create it, so the operator repairs it and no visitor may create one.
     */
    public function blocked(): bool;
}
