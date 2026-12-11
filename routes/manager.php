<?php

use Elcreator\aFinaSubscriptions\Manager\ModuleController;
use Illuminate\Support\Facades\Route;

/**
 * The manager module's routes, included by `registerRoutingModule()` inside the `modules/{md5 of the module name}`
 * prefix, the `mgr` middleware (manager session and CSRF) and the module ACL (`exec_module`). Reads are GET, the
 * refund actions POST.
 */

Route::get('/', [ModuleController::class, 'index'])->name('afsub.manager.index');
Route::post('/refund', [ModuleController::class, 'refund'])->name('afsub.manager.refund');
Route::post('/withdraw', [ModuleController::class, 'withdraw'])->name('afsub.manager.withdraw');
Route::post('/retry', [ModuleController::class, 'retry'])->name('afsub.manager.retry');
Route::post('/revoke', [ModuleController::class, 'revoke'])->name('afsub.manager.revoke');
Route::post('/clear-reason', [ModuleController::class, 'clearReason'])->name('afsub.manager.clear_reason');
