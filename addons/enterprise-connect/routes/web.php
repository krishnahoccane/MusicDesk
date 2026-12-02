<?php

use Illuminate\Support\Facades\Route;
use LabelDesk\Addons\EnterpriseConnect\Livewire\ConnectToParent;
use LabelDesk\Addons\EnterpriseConnect\Livewire\EnterpriseAudit;
use LabelDesk\Addons\EnterpriseConnect\Livewire\EnterpriseOverview;
use LabelDesk\Addons\EnterpriseConnect\Livewire\EnterpriseWebhooks;

// Settings → Enterprise Connect (child connects to its parent).
Route::get('settings/enterprise-connect', ConnectToParent::class)
    ->middleware('permission:enterprise.manage')
    ->name('settings.enterprise.connect');

// Enterprise admin section.
Route::middleware('permission:enterprise.view')->group(function () {
    Route::get('enterprise', EnterpriseOverview::class)->name('enterprise.overview');
    Route::get('enterprise/audit', EnterpriseAudit::class)->name('enterprise.audit');
});
Route::get('enterprise/webhooks', EnterpriseWebhooks::class)
    ->middleware('permission:enterprise.manage')
    ->name('enterprise.webhooks');
