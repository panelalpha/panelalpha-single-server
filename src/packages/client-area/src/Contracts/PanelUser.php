<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A Client Area user who can receive panel notifications and websocket
 * broadcasts; every edition's configured user model implements it, so the
 * notification code need not guess what `Authenticatable` leaves out.
 */
interface PanelUser extends Authenticatable
{
    /**
     * The private channel the Client Area subscribes to.
     */
    public function receivesBroadcastNotificationsOn(): string;

    /**
     * @param  mixed  $notification
     * @return mixed
     */
    public function notify($notification);
}
