<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\McpOAuth\OAuthConsentController;

// The Client Area's consent page for an MCP client's OAuth request (Passport's
// `GET /oauth/authorize` sends the browser there). Every edition serves it at
// the path the one Client Area SPA calls.
Route::get('authorization', [OAuthConsentController::class, 'show'])
    ->name('mcp.oauth-consent.show');
// The user's choice of projects and tools, kept before the page approves. Logged
// as the MCP key it makes for the client.
Route::post('authorization', [OAuthConsentController::class, 'store'])
    ->defaults('activity', 'user.mcp.tokens.store')
    ->name('mcp.oauth-consent.store');
