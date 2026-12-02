<?php

use Illuminate\Support\Facades\Route;
use LabelDesk\Addons\EnterpriseConnect\Livewire\ConnectToParent;

// Settings → Enterprise Connect (child connects to its parent).
Route::get('settings/enterprise-connect', ConnectToParent::class)
    ->middleware('permission:enterprise.manage')
    ->name('settings.enterprise.connect');
