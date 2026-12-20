<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\AiConsole\Http\Controllers\ConsoleController;
use PanelAlpha\AiConsole\Http\Controllers\ConversationController;

/*
| The AI Console API (`/api/ai-console/*`, session `auth`). Every conversation
| route is scoped to its owner in `Conversations::find()`; a turn's events
| arrive over Reverb on the user's own channel.
*/
Route::get('/', [ConsoleController::class, 'show'])->name('ai-console.show');
Route::put('/settings', [ConsoleController::class, 'updateSettings'])->name('ai-console.settings.update');
// Remove key: an empty key field keeps the stored key.
Route::delete('/settings/key', [ConsoleController::class, 'forgetKey'])
    ->middleware('throttle:ai-console.writes')
    ->name('ai-console.settings.key.destroy');
// The models the provider lists: GET with the saved settings, POST with the ones the Settings page holds.
Route::match(['get', 'post'], '/models', [ConsoleController::class, 'models'])
    ->middleware('throttle:ai-console.writes')
    ->name('ai-console.models');
// The free PanelAlpha AI's spend this period (a Hub call, kept a minute).
Route::get('/panelalpha/usage', [ConsoleController::class, 'freeUsage'])
    ->middleware('throttle:ai-console.writes')
    ->name('ai-console.panelalpha.usage');
Route::put('/preferences', [ConsoleController::class, 'updatePreferences'])
    ->middleware('throttle:ai-console.writes')
    ->name('ai-console.preferences.update');

// Skill updates from PanelAlpha's GitHub repository: the switch, and a check now (it asks GitHub, so a few an hour).
Route::put('/skills', [ConsoleController::class, 'updateSkills'])
    ->middleware('throttle:ai-console.writes')
    ->name('ai-console.skills.update');
Route::post('/skills/sync', [ConsoleController::class, 'syncSkills'])
    ->middleware('throttle:ai-console.skills-sync')
    ->name('ai-console.skills.sync');

Route::get('/conversations', [ConversationController::class, 'index'])->name('ai-console.conversations.index');
Route::post('/conversations', [ConversationController::class, 'store'])
    ->middleware('throttle:ai-console.turns')
    ->name('ai-console.conversations.store');

Route::prefix('/conversations/{conversation}')
    ->whereUuid('conversation')
    ->group(function (): void {
        Route::get('/', [ConversationController::class, 'show'])->name('ai-console.conversations.show');
        Route::patch('/', [ConversationController::class, 'update'])->name('ai-console.conversations.update');
        Route::delete('/', [ConversationController::class, 'destroy'])->name('ai-console.conversations.destroy');
        // Older pages of the thread (`?before=<message id>`), and one tool call's whole result.
        Route::get('/messages', [ConversationController::class, 'messages'])->name('ai-console.conversations.messages.index');
        Route::get('/messages/{message}/tool-calls/{call}', [ConversationController::class, 'toolCall'])
            ->whereUuid('message')
            ->where('call', '[^/]{1,255}')
            ->name('ai-console.conversations.tool-calls.show');
        Route::post('/messages', [ConversationController::class, 'message'])
            ->middleware('throttle:ai-console.turns')
            ->name('ai-console.conversations.messages');
        Route::post('/retry', [ConversationController::class, 'retry'])
            ->middleware('throttle:ai-console.turns')
            ->name('ai-console.conversations.retry');
        Route::post('/approvals', [ConversationController::class, 'approvals'])
            ->middleware('throttle:ai-console.turns')
            ->name('ai-console.conversations.approvals');
        Route::post('/stop', [ConversationController::class, 'stop'])->name('ai-console.conversations.stop');
        Route::post('/compact', [ConversationController::class, 'compact'])
            ->middleware('throttle:ai-console.turns')
            ->name('ai-console.conversations.compact');
        // The Activity tab (every tool call, paginated) and the Files tab (uploads and tool images).
        Route::get('/activity', [ConversationController::class, 'activity'])->name('ai-console.conversations.activity');
        Route::get('/files', [ConversationController::class, 'files'])->name('ai-console.conversations.files.index');
        Route::get('/files/{name}', [ConversationController::class, 'file'])
            ->where('name', '[A-Za-z0-9.\-]+')
            ->name('ai-console.conversations.files');
    });
