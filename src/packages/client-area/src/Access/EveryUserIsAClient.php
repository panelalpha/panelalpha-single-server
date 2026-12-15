<?php

namespace PanelAlpha\ClientArea\Access;

use Illuminate\Database\Eloquent\Model;
use PanelAlpha\ClientArea\Contracts\ClientAccounts;

/**
 * The default {@see ClientAccounts}: Community has no archive and no
 * sub-users, so any row of the users table is the panel's one account.
 */
final class EveryUserIsAClient implements ClientAccounts
{
    public function exist(): bool
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $model::query()->exists();
    }
}
