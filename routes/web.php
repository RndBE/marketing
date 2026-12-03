<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PenawaranController;
use App\Http\Controllers\PenawaranTermTemplateController;
use App\Http\Controllers\PriceListController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\PicController;
use App\Http\Controllers\AlurPenawaranController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\UserRoleController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\KomponenController;
use App\Http\Controllers\HargaModalController;
use App\Http\Controllers\PenawaranHargaController;
use App\Http\Controllers\UsulanPenawaranController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\LaporanPerjalananMarketingController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\ProspectController;
use App\Http\Controllers\LeadReportController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\ActiveCompanyController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\AsistenController;



Route::get('/', function () {
    return redirect()->route('penawaran.index');
})->middleware('auth');

Route::get('/dashboard', function () {
    return redirect()->route('penawaran.index');
})->middleware('auth')->name('dashboard');

Route::middleware(['auth'])->group(function () {
    /*
    |---------------- NOTIFIKASI ----------------|
    */
    Route::prefix('notifikasi')->name('notifications.')->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::post('/baca-semua', [NotificationController::class, 'readAll'])->name('read-all');
        Route::get('/{notification}/buka', [NotificationController::class, 'open'])->name('open');
    });

    /*
    |---------------- ASISTEN AI ----------------|
    | Panel chat; tiap langkah = satu panggilan berbayar ke API, jadi dibatasi per pengguna.
    */
    Route::prefix('asisten')->name('asisten.')->middleware(['permission:use-asisten-ai', 'throttle:60,1'])->group(function () {
        Route::get('/', [AsistenController::class, 'index'])->name('index');
        Route::post('/pesan', [AsistenController::class, 'pesan'])->name('pesan');
        Route::get('/{percakapan}', [AsistenController::class, 'show'])->name('show');
        Route::post('/{percakapan}/langkah', [AsistenController::class, 'langkah'])->name('langkah');
        Route::post('/{percakapan}/setujui', [AsistenController::class, 'setujui'])->name('setujui');
    });

    // Pemantauan semua percakapan (hanya baca); prefix terpisah supaya tidak bentrok dengan /asisten/{percakapan}.
    Route::prefix('pantau-asisten')->name('asisten.pantau.')->middleware('permission:view-all-asisten')->group(function () {
        Route::get('/', [AsistenController::class, 'pantau'])->name('index');
        Route::get('/{percakapan}', [AsistenController::class, 'pantauLihat'])->name('show');
    });

    /*
    |---------------- TEMPLATES ----------------|
    */
    Route::prefix('invoice-templates')->name('templates.')->group(function () {
        Route::get('/', [TemplateController::class, 'index'])->name('index');
        Route::post('/signature', [TemplateController::class, 'storeSignature'])->name('signature.store');
        Route::delete('/signature/{template}', [TemplateController::class, 'deleteSignature'])->name('signature.delete');

        Route::post('/term', [TemplateController::class, 'storeTerm'])->name('term.store');
        Route::delete('/term/{template}', [TemplateController::class, 'deleteTerm'])->name('term.delete');
    });

    /*
    |---------------- PENAWARAN ----------------|
    */
    Route::prefix('penawaran')->name('penawaran.')->group(function () {
        // Index (semua user bisa lihat)
        Route::get('/', [PenawaranController::class, 'index'])->name('index');

        // Export Excel
        Route::get('/export-excel', [PenawaranController::class, 'exportExcel'])->name('export-excel');

        // Create (butuh permission) - HARUS sebelum /{penawaran}
        Route::middleware('permission:create-penawaran')->group(function () {
            Route::get('/create', [PenawaranController::class, 'create'])->name('create');
            Route::post('/', [PenawaranController::class, 'store'])->name('store');
            Route::post('/{penawaran}/duplicate', [PenawaranController::class, 'duplicate'])->name('duplicate');
        });

        // View specific (setelah /create)
        Route::get('/{penawaran}', [PenawaranController::class, 'show'])->name('show');
        Route::get('/{penawaran}/pdf', [PenawaranController::class, 'downloadPdf'])->name('pdf');
        Route::get('/{penawaran}/excel', [PenawaranController::class, 'downloadItemsExcel'])->name('excel');
        Route::post('/{penawaran}/visibility', [PenawaranController::class, 'updateVisibility'])
            ->middleware('superadmin')
            ->name('visibility.update');

        // Edit (butuh permission)
        Route::middleware('permission:edit-penawaran')->group(function () {
            Route::get('/{penawaran}/edit', [PenawaranController::class, 'edit'])->name('edit');
            Route::put('/{penawaran}', [PenawaranController::class, 'update'])->name('update');
            Route::post('/{penawaran}/cover', [PenawaranController::class, 'upsertCover'])->name('cover.upsert');
            Route::post('/{penawaran}/validity', [PenawaranController::class, 'upsertValidity'])->name('validity.upsert');
            Route::post('/{penawaran}/items/bundle', [PenawaranController::class, 'addBundle'])->name('items.bundle');
            Route::post('/{penawaran}/items/custom', [PenawaranController::class, 'addCustomItem'])->name('items.custom');
            Route::put('/{penawaran}/items/{item}', [PenawaranController::class, 'updateItem'])->name('items.update');
            Route::post('/{penawaran}/items/reorder', [PenawaranController::class, 'reorderItems'])->name('items.reorder');
            Route::delete('/{penawaran}/items/{item}', [PenawaranController::class, 'deleteItem'])->name('items.delete');
            Route::post('/{penawaran}/items/{item}/details', [PenawaranController::class, 'addItemDetail'])->name('item_details.add');
            Route::put('/{penawaran}/items/{item}/details/{detail}', [PenawaranController::class, 'updateItemDetail'])->name('item_details.update');
            Route::post('/{penawaran}/items/{item}/details/reorder', [PenawaranController::class, 'reorderItemDetails'])->name('item_details.reorder');
            Route::delete('/{penawaran}/items/{item}/details/{detail}', [PenawaranController::class, 'deleteItemDetail'])->name('item_details.delete');
            Route::post('/{penawaran}/terms', [PenawaranController::class, 'addTerm'])->name('terms.add');
            Route::put('/{penawaran}/terms/{term}', [PenawaranController::class, 'updateTerm'])->name('terms.update');
            Route::post('/{penawaran}/terms/reorder', [PenawaranController::class, 'reorderTerms'])->name('terms.reorder');
            Route::delete('/{penawaran}/terms/{term}', [PenawaranController::class, 'deleteTerm'])->name('terms.delete');
            Route::post('/{penawaran}/signatures', [PenawaranController::class, 'addSignature'])->name('signatures.add');
            Route::delete('/{penawaran}/signatures/{signature}/ttd', [PenawaranController::class, 'deleteSignatureTtd'])->name('signatures.ttd.delete');
            Route::delete('/{penawaran}/signatures/{signature}', [PenawaranController::class, 'deleteSignature'])->name('signatures.delete');
            Route::post('/{penawaran}/attachments', [PenawaranController::class, 'addAttachment'])->name('attachments.add');
            Route::delete('/{penawaran}/attachments/{attachment}', [PenawaranController::class, 'deleteAttachment'])->name('attachments.delete');
            Route::put('/{penawaran}/pricing', [PenawaranController::class, 'upsertPricing'])->name('pricing.upsert');
            Route::post('/{penawaran}/keterangan', [PenawaranController::class, 'upsertKeterangan'])->name('keterangan.upsert');
            Route::post('/{penawaran}/toggle-goal', [PenawaranController::class, 'toggleGoal'])->name('toggle-goal');
        });

        // Delete (butuh permission)
        Route::delete('/{penawaran}', [PenawaranController::class, 'destroy'])
            ->middleware('permission:delete-penawaran')->name('destroy');

        // Deleted list dan request delete
        Route::get('/deleted/list', [PenawaranController::class, 'deletedList'])->name('deleted.list');
        Route::post('/{penawaran}/request-delete', [PenawaranController::class, 'requestDelete'])->name('request.delete');
    });

    /*
    |---------------- USULAN PENAWARAN ------------|
    */
    /*
    |---------------- USULAN PENAWARAN ------------|
    */
    // Usulan internal: pengajuan di dalam perusahaan sendiri.
    Route::prefix('usulan')->name('usulan.')->group(function () {
        Route::get('/', [UsulanPenawaranController::class, 'index'])->name('index')->middleware('permission:view-usulan');
        Route::get('/create', [UsulanPenawaranController::class, 'create'])->name('create')->middleware('permission:create-usulan');
        Route::post('/', [UsulanPenawaranController::class, 'store'])->name('store')->middleware('permission:create-usulan');
        Route::get('/{usulan}', [UsulanPenawaranController::class, 'show'])->name('show')->middleware('permission:view-usulan');
        Route::get('/{usulan}/edit', [UsulanPenawaranController::class, 'edit'])->name('edit')->middleware('permission:edit-usulan');
        Route::put('/{usulan}', [UsulanPenawaranController::class, 'update'])->name('update')->middleware('permission:edit-usulan');
        Route::post('/{usulan}/visibility', [UsulanPenawaranController::class, 'updateVisibility'])->name('visibility.update')->middleware('superadmin');
        Route::post('/{usulan}/tanggapi', [UsulanPenawaranController::class, 'tanggapi'])->name('tanggapi')->middleware('permission:respond-usulan');
        Route::post('/{usulan}/buat-penawaran', [PenawaranHargaController::class, 'buatPenawaran'])->name('buat-penawaran')->middleware('permission:respond-usulan');
        Route::delete('/{usulan}', [UsulanPenawaranController::class, 'destroy'])->name('destroy')->middleware('permission:delete-usulan');
        Route::delete('/attachment/{attachment}', [UsulanPenawaranController::class, 'deleteAttachment'])->name('attachment.delete')->middleware('permission:edit-usulan');
    });

    // Penawaran Harga: permintaan harga ke perusahaan lain sampai penawarannya terbit.
    Route::prefix('penawaran-harga')->name('penawaran-harga.')->group(function () {
        Route::get('/', [PenawaranHargaController::class, 'index'])->name('index')->middleware('permission:view-usulan');
        Route::get('/create', [PenawaranHargaController::class, 'create'])->name('create')->middleware('permission:create-usulan');
        Route::post('/', [PenawaranHargaController::class, 'store'])->name('store')->middleware('permission:create-usulan');
        Route::get('/{usulan}/pdf', [PenawaranHargaController::class, 'downloadPdf'])->name('pdf')->middleware('permission:view-usulan');
        Route::get('/{usulan}/penawaran-pdf', [PenawaranHargaController::class, 'downloadQuotationPdf'])->name('quotation.pdf')->middleware('permission:view-usulan');
        Route::get('/{usulan}/penawaran', [PenawaranHargaController::class, 'showQuotation'])->name('quotation.show')->middleware('permission:view-usulan');
        Route::put('/{usulan}/penawaran', [PenawaranHargaController::class, 'updateQuotation'])->name('quotation.update')->middleware('permission:respond-usulan');
        Route::post('/{usulan}/signature', [PenawaranHargaController::class, 'updateSignature'])->name('signature.update')->middleware('permission:edit-usulan');
        Route::delete('/{usulan}/signature', [PenawaranHargaController::class, 'deleteSignature'])->name('signature.delete')->middleware('permission:edit-usulan');
        Route::get('/{usulan}', [PenawaranHargaController::class, 'show'])->name('show')->middleware('permission:view-usulan');
        Route::get('/{usulan}/edit', [PenawaranHargaController::class, 'edit'])->name('edit')->middleware('permission:edit-usulan');
        Route::put('/{usulan}', [PenawaranHargaController::class, 'update'])->name('update')->middleware('permission:edit-usulan');
        Route::post('/{usulan}/visibility', [PenawaranHargaController::class, 'updateVisibility'])->name('visibility.update')->middleware('superadmin');
        Route::post('/{usulan}/tanggapi', [PenawaranHargaController::class, 'tanggapi'])->name('tanggapi')->middleware('permission:respond-usulan');
        Route::post('/{usulan}/buat-penawaran', [PenawaranHargaController::class, 'buatPenawaran'])->name('buat-penawaran')->middleware('permission:respond-usulan');
        Route::post('/{usulan}/kirim-penawaran', [PenawaranHargaController::class, 'sendQuotation'])->name('kirim-penawaran')->middleware('permission:respond-usulan');
        Route::post('/{usulan}/tanggapi-penawaran', [PenawaranHargaController::class, 'respondQuotation'])->name('tanggapi-penawaran')->middleware('permission:view-usulan');
        Route::delete('/{usulan}', [PenawaranHargaController::class, 'destroy'])->name('destroy')->middleware('permission:delete-usulan');
        Route::delete('/attachment/{attachment}', [PenawaranHargaController::class, 'deleteAttachment'])->name('attachment.delete')->middleware('permission:edit-usulan');
        Route::get('/{usulan}/attachments/{attachment}/download', [PenawaranHargaController::class, 'downloadAttachment'])->name('attachments.download')->middleware('permission:view-usulan');
    });

    /*
    |---------------- PRICE LIST ----------------|
    */
    Route::prefix('price-list')->name('price_list.')->middleware('permission:manage-pricelist')->group(function () {
        Route::get('/', [PriceListController::class, 'index'])->name('index');
        // Harga Sekarang hanya untuk pemegang izin view-harga-sekarang (di atas manage-pricelist).
        Route::get('/sekarang', [PriceListController::class, 'sekarang'])->name('sekarang')
            ->middleware('permission:view-harga-sekarang');
        Route::get('/create', [PriceListController::class, 'create'])->name('create');
        Route::post('/', [PriceListController::class, 'store'])->name('store');
        Route::post('/bulk-import', [PriceListController::class, 'bulkImport'])->name('bulk-import');
        Route::get('/{product}', [PriceListController::class, 'show'])->name('show');
        Route::middleware('permission:view-harga-sekarang')->group(function () {
            Route::get('/{product}/sekarang', [PriceListController::class, 'showSekarang'])->name('show_sekarang');
            Route::get('/{product}/sekarang/edit', [PriceListController::class, 'editSekarang'])->name('edit_sekarang');
            Route::post('/{product}/sekarang/details', [PriceListController::class, 'addDetailSekarang'])->name('details.add_sekarang');
            Route::put('/{product}/sekarang/details/{detail}', [PriceListController::class, 'updateDetailSekarang'])->name('details.update_sekarang');
            Route::delete('/{product}/sekarang/details/{detail}', [PriceListController::class, 'deleteDetailSekarang'])->name('details.delete_sekarang');
            Route::delete('/{product}/sekarang', [PriceListController::class, 'destroySekarang'])->name('destroy_sekarang');
        });
        Route::get('/{product}/edit', [PriceListController::class, 'edit'])->name('edit');
        Route::put('/{product}', [PriceListController::class, 'update'])->name('update');
        Route::delete('/{product}', [PriceListController::class, 'destroy'])->name('destroy');
        Route::post('/{product}/details', [PriceListController::class, 'addDetail'])->name('details.add');
        Route::put('/{product}/details/{detail}', [PriceListController::class, 'updateDetail'])->name('details.update');
        Route::delete('/{product}/details/{detail}', [PriceListController::class, 'deleteDetail'])->name('details.delete');
        Route::post('/{product}/details/reorder', [PriceListController::class, 'reorderDetail'])->name('details.reorder');
        Route::post('/{product}/duplicate', [PriceListController::class, 'duplicate'])->name('duplicate');
        Route::get('/{product}/details/partial', [PriceListController::class, 'detailsPartial'])->name('details.partial');
    });

    /*
    |---------------- KOMPONEN ------------------|
    */
    Route::prefix('komponen')->name('komponen.')->middleware('permission:manage-pricelist')->group(function () {
        Route::get('/', [KomponenController::class, 'index'])->name('index');
        // Komponen Sekarang (lihat + kelola harga Sekarang) hanya untuk pemegang
        // izin view-harga-sekarang, di atas manage-pricelist.
        Route::middleware('permission:view-harga-sekarang')->group(function () {
            Route::get('/sekarang', [KomponenController::class, 'sekarang'])->name('sekarang');
            Route::post('/sekarang', [KomponenController::class, 'storeSekarang'])->name('sekarang.store');
            Route::post('/sekarang/bulk-import', [KomponenController::class, 'bulkImportSekarang'])->name('sekarang.bulk-import');
            Route::delete('/sekarang/bulk-delete', [KomponenController::class, 'bulkDeleteSekarang'])->name('sekarang.bulk-delete');
            Route::put('/sekarang/{komponen}', [KomponenController::class, 'updateSekarang'])->name('sekarang.update');
            Route::delete('/sekarang/{komponen}', [KomponenController::class, 'destroySekarang'])->name('sekarang.destroy');
        });
        Route::post('/', [KomponenController::class, 'store'])->name('store');
        Route::post('/bulk-import', [KomponenController::class, 'bulkImport'])->name('bulk-import');
        Route::delete('/bulk-delete', [KomponenController::class, 'bulkDelete'])->name('bulk-delete');
        Route::put('/{komponen}', [KomponenController::class, 'update'])->name('update');
        Route::delete('/{komponen}', [KomponenController::class, 'destroy'])->name('destroy');
    });

    // API untuk komponen (tanpa middleware permission agar bisa diakses dari modal)
    Route::get('/api/komponen', [KomponenController::class, 'list'])->name('api.komponen.list');
    Route::get('/api/komponen/{komponen}', [KomponenController::class, 'show'])->name('api.komponen.show');

    /*
    |---------------- TERM TEMPLATES ------------|
    */
    Route::prefix('term-templates')->name('term_templates.')->middleware('permission:edit-penawaran')->group(function () {
        Route::get('/', [PenawaranTermTemplateController::class, 'index'])->name('index');
        Route::get('/create', [PenawaranTermTemplateController::class, 'create'])->name('create');
        Route::post('/', [PenawaranTermTemplateController::class, 'store'])->name('store');
        Route::get('/{template}/edit', [PenawaranTermTemplateController::class, 'edit'])->name('edit');
        Route::put('/{template}', [PenawaranTermTemplateController::class, 'update'])->name('update');
        Route::post('/reorder', [PenawaranTermTemplateController::class, 'reorder'])->name('reorder');
        Route::delete('/{template}', [PenawaranTermTemplateController::class, 'destroy'])->name('destroy');
    });

    /*
    |---------------- PIC -----------------------|
    */
    Route::prefix('pics')->name('pics.')->middleware('permission:manage-pic')->group(function () {
        Route::get('/', [PicController::class, 'index'])->name('index');
        Route::get('/create', [PicController::class, 'create'])->name('create');
        Route::post('/', [PicController::class, 'store'])->name('store');
        Route::get('/{pic}/edit', [PicController::class, 'edit'])->name('edit');
        Route::put('/{pic}', [PicController::class, 'update'])->name('update');
        Route::delete('/{pic}', [PicController::class, 'destroy'])->name('destroy');
    });

    /*
    |---------------- PROSPEK -------------------|
    */
    Route::prefix('prospek')->name('prospects.')->group(function () {
        Route::get('/', [ProspectController::class, 'index'])->name('index')->middleware('permission:view-prospect');
        Route::get('/export-excel', [ProspectController::class, 'exportExcel'])->name('export-excel')->middleware('permission:view-prospect');
        Route::get('/create', [ProspectController::class, 'create'])->name('create')->middleware('permission:create-prospect');
        Route::post('/', [ProspectController::class, 'store'])->name('store')->middleware('permission:create-prospect');
        Route::get('/{prospect}', [ProspectController::class, 'show'])->name('show')->middleware('permission:view-prospect');
        Route::post('/{prospect}/visibility', [ProspectController::class, 'updateVisibility'])->name('visibility.update')->middleware('superadmin');
        Route::get('/{prospect}/edit', [ProspectController::class, 'edit'])->name('edit')->middleware('permission:edit-prospect');
        Route::put('/{prospect}', [ProspectController::class, 'update'])->name('update')->middleware('permission:edit-prospect');
        Route::post('/{prospect}/updates', [ProspectController::class, 'storeUpdate'])->name('updates.store')->middleware('permission:edit-prospect');
        Route::post('/{prospect}/attach-penawaran', [ProspectController::class, 'attachPenawaran'])->name('attach-penawaran')->middleware('permission:edit-prospect');
        Route::delete('/{prospect}/penawarans/{penawaran}', [ProspectController::class, 'detachPenawaran'])->name('detach-penawaran')->middleware('permission:edit-prospect');
        Route::post('/{prospect}/attach-usulan', [ProspectController::class, 'attachUsulan'])->name('attach-usulan')->middleware('permission:edit-prospect');
        Route::delete('/{prospect}/usulans/{usulan}', [ProspectController::class, 'detachUsulan'])->name('detach-usulan')->middleware('permission:edit-prospect');
        Route::delete('/{prospect}', [ProspectController::class, 'destroy'])->name('destroy')->middleware('permission:delete-prospect');
        Route::post('/{prospect}/buat-penawaran', [ProspectController::class, 'buatPenawaran'])->name('buat-penawaran')->middleware('permission:create-penawaran');
    });

    /*
    |---------------- ALUR APPROVAL -------------|
    */
    Route::prefix('alur-penawaran')->name('alurpenawaran.')->middleware('permission:manage-alur')->group(function () {
        Route::get('/', [AlurPenawaranController::class, 'index'])->name('index');
        Route::post('/', [AlurPenawaranController::class, 'store'])->name('store');
        Route::put('/{id}', [AlurPenawaranController::class, 'update'])->name('update');
        Route::delete('/{id}', [AlurPenawaranController::class, 'destroy'])->name('destroy');
    });

    /*
    |---------------- APPROVAL ------------------|
    */
    Route::post('/penawaran/{id}/submit-approval', [ApprovalController::class, 'submitPenawaran'])
        ->name('penawaran.submitApproval');

    Route::post('/approval/process', [ApprovalController::class, 'processStep'])
        ->middleware('permission:approve-penawaran')
        ->name('approval.process');

    /*
    |---------------- PROFILE -------------------|
    */
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    /*
    |---------------- USER MANAGEMENT -----------|
    */
    Route::middleware('permission:manage-users')->group(function () {
        Route::delete('/users/{user}/ttd', [UserController::class, 'destroyTtd'])->name('users.ttd.destroy');
        Route::resource('users', UserController::class);
    });

    Route::middleware('superadmin')->group(function () {
        Route::post('/active-company', [ActiveCompanyController::class, 'update'])->name('active-company.update');
        Route::resource('companies', CompanyController::class)->except(['show']);
    });

    Route::get('/audit-logs', [AuditLogController::class, 'index'])
        ->middleware(['permission:view-audit-logs', 'superadmin'])
        ->name('audit-logs.index');

    /*
    |---------------- RBAC ----------------------|
    */
    Route::middleware(['permission:manage-roles', 'superadmin'])->group(function () {
        Route::prefix('roles')->name('roles.')->group(function () {
            Route::get('/', [RoleController::class, 'index'])->name('index');
            Route::post('/', [RoleController::class, 'store'])->name('store');
            Route::put('/{role}', [RoleController::class, 'update'])->name('update');
            Route::delete('/{role}', [RoleController::class, 'destroy'])->name('destroy');
            Route::post('/{role}/permissions', [RoleController::class, 'syncPermissions'])->name('syncPermissions');
        });

        Route::prefix('permissions')->name('permissions.')->group(function () {
            Route::get('/', [PermissionController::class, 'index'])->name('index');
            Route::post('/', [PermissionController::class, 'store'])->name('store');
            Route::put('/{permission}', [PermissionController::class, 'update'])->name('update');
            Route::delete('/{permission}', [PermissionController::class, 'destroy'])->name('destroy');
        });

        Route::prefix('user-roles')->name('user-roles.')->group(function () {
            Route::get('/', [UserRoleController::class, 'index'])->name('index');
            Route::post('/{user}', [UserRoleController::class, 'updateRoles'])->name('update');
        });
    });
    /*
    |---------------- INVOICE -------------------|
    */
    Route::prefix('invoices')->name('invoices.')->group(function () {
        Route::get('/', [InvoiceController::class, 'index'])->name('index');
        Route::get('/create', [InvoiceController::class, 'create'])->name('create');
        Route::post('/', [InvoiceController::class, 'store'])->name('store');

        // From Penawaran
        Route::get('/create-from/{penawaran}', [InvoiceController::class, 'createFromPenawaran'])->name('create_from_penawaran');
        Route::post('/create-from/{penawaran}', [InvoiceController::class, 'storeFromPenawaran'])->name('store_from_penawaran');

        Route::get('/{invoice}', [InvoiceController::class, 'show'])->name('show');
        Route::get('/{invoice}/edit', [InvoiceController::class, 'edit'])->name('edit');
        Route::put('/{invoice}', [InvoiceController::class, 'update'])->name('update');
        Route::delete('/{invoice}', [InvoiceController::class, 'destroy'])->name('destroy');
        Route::get('/{invoice}/pdf', [InvoiceController::class, 'downloadPdf'])->name('pdf');

        // Items
        Route::post('/{invoice}/items/bundle', [InvoiceController::class, 'addBundle'])->name('items.bundle');
        Route::post('/{invoice}/termin', [InvoiceController::class, 'storeTermin'])->name('store_termin'); // New Route for Parent-Child
        Route::post('/{invoice}/items/custom', [InvoiceController::class, 'addCustomItem'])->name('items.custom');
        Route::post('/{invoice}/items/termin', [InvoiceController::class, 'addTerminItem'])->name('items.termin');
        Route::put('/{invoice}/items/{item}', [InvoiceController::class, 'updateItem'])->name('items.update');
        Route::delete('/{invoice}/items/{item}', [InvoiceController::class, 'deleteItem'])->name('items.delete');

        // Item Details
        Route::post('/{invoice}/items/{item}/details', [InvoiceController::class, 'addItemDetail'])->name('item_details.add');
        Route::put('/{invoice}/items/{item}/details/{detail}', [InvoiceController::class, 'updateItemDetail'])->name('item_details.update');
        Route::delete('/{invoice}/items/{item}/details/{detail}', [InvoiceController::class, 'deleteItemDetail'])->name('item_details.delete');

        // Signatures Routes
        Route::post('/{invoice}/signature', [InvoiceController::class, 'saveSignature'])->name('signatures.save');
        Route::delete('/{invoice}/signature', [InvoiceController::class, 'deleteSignature'])->name('signatures.delete');

        // Terms Routes
        Route::post('/{invoice}/terms', [InvoiceController::class, 'addTerm'])->name('terms.add');
        Route::delete('/{invoice}/terms/{term}', [InvoiceController::class, 'deleteTerm'])->name('terms.delete');

        // Load Template Routes (Ajax)
        Route::post('/{invoice}/load-signature-template', [InvoiceController::class, 'loadSignatureTemplate'])->name('load.signature');
        Route::post('/{invoice}/load-term-template', [InvoiceController::class, 'loadTermTemplate'])->name('load.term');
    });

    /*
    |---------------- PURCHASE ORDER ------------|
    */
    Route::prefix('purchase-orders')->name('purchase-orders.')->group(function () {
        Route::get('/', [PurchaseOrderController::class, 'index'])
            ->middleware('permission:view-purchase-order')
            ->name('index');
        Route::get('/create', [PurchaseOrderController::class, 'create'])
            ->middleware('permission:create-purchase-order')
            ->name('create');
        Route::post('/', [PurchaseOrderController::class, 'store'])
            ->middleware('permission:create-purchase-order')
            ->name('store');
        Route::get('/{purchaseOrder}', [PurchaseOrderController::class, 'show'])
            ->middleware('permission:view-purchase-order')
            ->name('show');
        Route::get('/{purchaseOrder}/edit', [PurchaseOrderController::class, 'edit'])
            ->middleware('permission:create-purchase-order')
            ->name('edit');
        Route::put('/{purchaseOrder}', [PurchaseOrderController::class, 'update'])
            ->middleware('permission:create-purchase-order')
            ->name('update');
        Route::get('/{purchaseOrder}/pdf', [PurchaseOrderController::class, 'downloadPdf'])
            ->middleware('permission:view-purchase-order')
            ->name('pdf');
        Route::get('/{purchaseOrder}/document', [PurchaseOrderController::class, 'downloadDocument'])
            ->middleware('permission:view-purchase-order')
            ->name('document.download');
        Route::get('/{purchaseOrder}/terms/{term}/documents/{document}', [PurchaseOrderController::class, 'downloadTermDocument'])
            ->middleware('permission:view-purchase-order')
            ->name('terms.documents.download');
        Route::post('/{purchaseOrder}/verify', [PurchaseOrderController::class, 'verify'])
            ->middleware('permission:create-purchase-order')
            ->name('verify');
        Route::post('/{purchaseOrder}/terms', [PurchaseOrderController::class, 'storeTerm'])
            ->middleware('permission:create-purchase-order')
            ->name('terms.store');
        Route::put('/{purchaseOrder}/terms/{term}', [PurchaseOrderController::class, 'updateTerm'])
            ->middleware('permission:create-purchase-order')
            ->name('terms.update');
        Route::put('/{purchaseOrder}/terms/{term}/billing', [PurchaseOrderController::class, 'updateBilling'])
            ->middleware('permission:create-purchase-order')
            ->name('terms.billing.update');
        Route::put('/{purchaseOrder}/terms/{term}/payment', [PurchaseOrderController::class, 'updatePayment'])
            ->middleware('permission:create-purchase-order')
            ->name('terms.payment.update');
        Route::delete('/{purchaseOrder}/terms/{term}', [PurchaseOrderController::class, 'destroyTerm'])
            ->middleware('permission:create-purchase-order')
            ->name('terms.destroy');
    });

    /*
    |---------------- LAPORAN MARKETING --------|
    */
    Route::prefix('marketing-reports')->name('marketing-reports.')->group(function () {
        Route::get('/', [LaporanPerjalananMarketingController::class, 'index'])
            ->middleware('permission:view-marketing-report')
            ->name('index');

        Route::get('/create', [LaporanPerjalananMarketingController::class, 'create'])
            ->middleware('permission:create-marketing-report')
            ->name('create');
        Route::post('/', [LaporanPerjalananMarketingController::class, 'store'])
            ->middleware('permission:create-marketing-report')
            ->name('store');

        Route::get('/{marketingReport}', [LaporanPerjalananMarketingController::class, 'show'])
            ->middleware('permission:view-marketing-report')
            ->name('show');

        Route::delete('/{marketingReport}/attachments/{attachment}', [LaporanPerjalananMarketingController::class, 'deleteAttachment'])
            ->middleware('permission:edit-marketing-report')
            ->name('attachments.destroy');

        Route::get('/{marketingReport}/edit', [LaporanPerjalananMarketingController::class, 'edit'])
            ->middleware('permission:edit-marketing-report')
            ->name('edit');
        Route::put('/{marketingReport}', [LaporanPerjalananMarketingController::class, 'update'])
            ->middleware('permission:edit-marketing-report')
            ->name('update');

        Route::delete('/{marketingReport}', [LaporanPerjalananMarketingController::class, 'destroy'])
            ->middleware('permission:delete-marketing-report')
            ->name('destroy');
    });

    /*
    |---------------- HARGA MODAL --------------|
    | Data dipinjam dari inventory, tidak disimpan di CRM. Lapis pertama
    | pengamanannya izin di sini; lapis keduanya pengecekan hak per email
    | di sisi inventory, yang balas 403 kalau haknya kurang.
    */
    // Penjaganya memeriksa izin sekaligus perusahaan; lihat CheckAksesHargaModal.
    Route::prefix('harga-modal')->name('harga-modal.')->middleware('harga-modal')->group(function () {
        Route::get('/', [HargaModalController::class, 'index'])->name('index');

        // Bahan di dalam satu batch produksi. Tetap dilayani server supaya kunci
        // API inventory tidak pernah ikut ke browser.
        Route::get('/rincian', [HargaModalController::class, 'rincian'])->name('rincian');
    });

    /*
    |---------------- LEAD REPORTS ----------------|
    */
    Route::prefix('lead-reports')->name('lead-reports.')->group(function () {
        Route::get('/', [LeadReportController::class, 'index'])->name('index');
        Route::get('/upload/create', [LeadReportController::class, 'create'])->name('create');
        Route::post('/', [LeadReportController::class, 'store'])->name('store');
        Route::delete('/{leadReport}', [LeadReportController::class, 'destroy'])->name('destroy');
        Route::get('/{leadReport}', [LeadReportController::class, 'show'])->name('show');
        Route::get('/{leadReport}/download', [LeadReportController::class, 'download'])->name('download');
    });

});

require __DIR__ . '/auth.php';
