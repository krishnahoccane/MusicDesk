<?php

use Illuminate\Support\Facades\Route;
use LabelDesk\Addons\EnterpriseConnect\Http\Controllers\ConnectController;
use LabelDesk\Addons\EnterpriseConnect\Http\Controllers\QcController;
use LabelDesk\Addons\EnterpriseConnect\Http\Controllers\ReleaseController;
use LabelDesk\Addons\EnterpriseConnect\Http\Controllers\WebhookController;
use LabelDesk\Addons\EnterpriseConnect\Http\Controllers\WhiteLabelController;

/*
 * Stateless node-to-node API (no session, no CSRF). Authenticated per endpoint:
 *  - /enterprise/connect uses the client id + secret the parent issued (the
 *    handshake that delivers the shared HMAC secret).
 *  - all other endpoints are HMAC-signed and go through the node.auth middleware,
 *    which attaches the verified peer to the request.
 *
 * Mounted under /api by the service provider.
 */
Route::prefix('enterprise')->group(function () {
    Route::post('connect', [ConnectController::class, 'connect'])->name('enterprise.api.connect');

    Route::middleware('node.auth')->group(function () {
        // White-label requests travel up; decisions travel down.
        Route::post('whitelabel/request', [WhiteLabelController::class, 'request'])->name('enterprise.api.whitelabel.request');
        Route::post('whitelabel/decision', [WhiteLabelController::class, 'decision'])->name('enterprise.api.whitelabel.decision');

        // Release submission (up the chain) and its chunked media transfer.
        Route::post('release/submit', [ReleaseController::class, 'submit'])->name('enterprise.api.release.submit');
        Route::post('release/media/init', [ReleaseController::class, 'mediaInit'])->name('enterprise.api.release.media.init');
        Route::post('release/media/chunk', [ReleaseController::class, 'mediaChunk'])->name('enterprise.api.release.media.chunk');
        Route::post('release/media/complete', [ReleaseController::class, 'mediaComplete'])->name('enterprise.api.release.media.complete');
        // Finalize: media is streamed, put the mirror into this tier's QC stage (up the chain).
        Route::post('release/finalize', [ReleaseController::class, 'finalize'])->name('enterprise.api.release.finalize');

        // QC decisions travel down: approval/rejection/return relayed one hop toward the origin.
        Route::post('qc/decision', [QcController::class, 'decision'])->name('enterprise.api.qc.decision');

        // Inbound webhook events from a chain peer (idempotent + loop-safe).
        Route::post('webhooks/receive', [WebhookController::class, 'receive'])->name('enterprise.api.webhooks.receive');
    });
});
