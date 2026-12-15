<?php

/*
| A project's Cloudflare Tunnel, every edition: the project's Cloudflare API
| token (never answered) and the Cloudflare tunnel hostnames in front of its
| domains. The read is unprivileged like the domain list; the writes use
| `hosting.manage_domains`, as adding a domain does.
*/

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Hosting\CloudflareTunnelController;

Route::get('/projects/{application}/cloudflare-tunnel', [CloudflareTunnelController::class, 'show'])
    ->whereNumber('application')
    ->name('client-area.projects.cloudflare_tunnel.show');
Route::put('/projects/{application}/cloudflare-tunnel/token', [CloudflareTunnelController::class, 'setToken'])
    ->whereNumber('application')
    ->middleware('privilege:hosting.manage_domains')
    ->name('client-area.projects.cloudflare_tunnel.token.update');
Route::delete('/projects/{application}/cloudflare-tunnel/token', [CloudflareTunnelController::class, 'clearToken'])
    ->whereNumber('application')
    ->middleware('privilege:hosting.manage_domains')
    ->name('client-area.projects.cloudflare_tunnel.token.destroy');
Route::post('/projects/{application}/cloudflare-tunnel/tunnels', [CloudflareTunnelController::class, 'store'])
    ->whereNumber('application')
    ->middleware('privilege:hosting.manage_domains')
    ->name('client-area.projects.cloudflare_tunnel.store');
Route::delete('/projects/{application}/cloudflare-tunnel/tunnels/{hostname}', [CloudflareTunnelController::class, 'destroy'])
    ->whereNumber('application')
    ->where('hostname', '[A-Za-z0-9.-]+')
    ->middleware('privilege:hosting.manage_domains')
    ->name('client-area.projects.cloudflare_tunnel.destroy');
