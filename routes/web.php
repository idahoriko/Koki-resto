<?php

use App\Http\Controllers\AccountMappingController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\CancellationReportController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerMenuController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\DiningTableController;
use App\Http\Controllers\FinanceReportController;
use App\Http\Controllers\GuestOrderController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\MenuOptionController;
use App\Http\Controllers\MenuPhotoController;
use App\Http\Controllers\OutletStaffController;
use App\Http\Controllers\PosTableStatusController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\RecipeIngredientController;
use App\Http\Controllers\ShiftReportController;
use App\Http\Controllers\Staff\CashierRecapController;
use App\Http\Controllers\Staff\GuestOrderController as StaffGuestOrderController;
use App\Http\Controllers\Staff\HomeController;
use App\Http\Controllers\Staff\KitchenDisplayController;
use App\Http\Controllers\Staff\MenuManageController;
use App\Http\Controllers\Staff\OccupiedTableController;
use App\Http\Controllers\Staff\PairingController;
use App\Http\Controllers\Staff\PrinterController;
use App\Http\Controllers\Staff\PrinterTestController;
use App\Http\Controllers\Staff\PurchaseRequestController;
use App\Http\Controllers\Staff\ReadyToServeController;
use App\Http\Controllers\Staff\ReceiptController;
use App\Http\Controllers\Staff\SessionController;
use App\Http\Controllers\Staff\ShiftController;
use App\Http\Controllers\Staff\StockCountController;
use App\Http\Controllers\Staff\TableManageController;
use App\Http\Controllers\Staff\WasteController;
use App\Http\Controllers\SubmissionController;
use App\Http\Controllers\TableServiceReportController;
use App\Http\Middleware\EnsureStaffSignedIn;
use App\Http\Middleware\ResolveStaffDevice;
use App\Models\MenuCategory;
use Illuminate\Support\Facades\Route;

// Back office starts at today's overview of every outlet (layout D); staff devices open /staf.
Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('input/{submission}/kirim-ulang', [DashboardController::class, 'retry'])->name('submissions.retry');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';

Route::middleware(['auth'])->group(function () {
    Route::get('submissions', [SubmissionController::class, 'index'])->name('submissions.index');
    Route::post('submissions', [SubmissionController::class, 'store'])->name('submissions.store');
});

Route::middleware(['auth'])->group(function () {
    Route::get('perangkat', [DeviceController::class, 'index'])->name('devices.index');
    Route::post('perangkat', [DeviceController::class, 'store'])->name('devices.store');
    Route::post('perangkat/{device}/kode', [DeviceController::class, 'pairingCode'])->name('devices.code');
    Route::delete('perangkat/{device}', [DeviceController::class, 'destroy'])->name('devices.destroy');

    Route::get('staf-outlet', [OutletStaffController::class, 'index'])->name('outlet-staff.index');
    Route::post('staf-outlet', [OutletStaffController::class, 'store'])->name('outlet-staff.store');
    Route::put('staf-outlet/{staffMember}', [OutletStaffController::class, 'update'])->name('outlet-staff.update');
    Route::post('staf-outlet/{staffMember}/pin', [OutletStaffController::class, 'pin'])->name('outlet-staff.pin');
});

// Staff screens on registered outlet phones and tablets. Identity comes from the device cookie + PIN, not a user account.
Route::prefix('staf')->name('staf.')->group(function () {
    Route::get('pasang', [PairingController::class, 'show'])->name('pair');
    Route::post('pasang', [PairingController::class, 'store'])->name('pair.store');
    // A device that kept inputs without signal past the session lifetime gets a fresh session and CSRF token here.
    Route::get('sinyal', fn () => response()->noContent())->name('signal');

    Route::middleware(ResolveStaffDevice::class)->group(function () {
        Route::get('/', [SessionController::class, 'create'])->name('login');
        Route::post('masuk', [SessionController::class, 'store'])->middleware('throttle:30,1')->name('login.store');
        Route::post('keluar', [SessionController::class, 'destroy'])->name('logout');

        Route::middleware(EnsureStaffSignedIn::class)->group(function () {
            Route::get('beranda', HomeController::class)->name('home');
            Route::get('waste', [WasteController::class, 'create'])->name('waste.create');
            Route::post('waste', [WasteController::class, 'store'])->name('waste.store');
            Route::get('hitung', [StockCountController::class, 'create'])->name('count.create');
            Route::post('hitung', [StockCountController::class, 'store'])->name('count.store');
            Route::get('minta', [PurchaseRequestController::class, 'create'])->name('request.create');
            Route::post('minta', [PurchaseRequestController::class, 'store'])->name('request.store');
            Route::get('terima', [ReceiptController::class, 'index'])->name('receipts.index');
            Route::get('terima/{receipt}', [ReceiptController::class, 'show'])->whereNumber('receipt')->name('receipts.show');
            Route::post('terima/{receipt}', [ReceiptController::class, 'store'])->whereNumber('receipt')->name('receipts.store');
            // Service station (POS P3): guest orders from the QR, confirmed or refused at the table; dishes sold out today.
            Route::get('pesanan', [StaffGuestOrderController::class, 'index'])->name('orders.index');
            Route::post('pesanan/{order}/konfirmasi', [StaffGuestOrderController::class, 'confirm'])->whereNumber('order')->name('orders.confirm');
            Route::post('pesanan/{order}/pelanggan', [StaffGuestOrderController::class, 'customerProfile'])->whereNumber('order')->name('orders.customer');
            Route::post('pesanan/{order}/tolak', [StaffGuestOrderController::class, 'reject'])->whereNumber('order')->name('orders.reject');
            Route::post('pesanan/{order}/cetak-ulang', [StaffGuestOrderController::class, 'reprint'])->whereNumber('order')->name('orders.reprint');
            Route::post('pesanan/baris/{line}/batal-kasir', [StaffGuestOrderController::class, 'voidLine'])->whereNumber('line')->name('orders.void');
            Route::post('meja-terisi/tagihan/{bill}/lunas', [OccupiedTableController::class, 'pay'])->whereNumber('bill')->name('occupied.pay');
            Route::post('meja-terisi/{session}/pindah', [OccupiedTableController::class, 'move'])->whereNumber('session')->name('occupied.move');
            Route::post('meja-terisi/{session}/buka', [OccupiedTableController::class, 'unlock'])->whereNumber('session')->name('occupied.unlock');
            Route::post('menu/{item}/habis', [StaffGuestOrderController::class, 'soldOut'])->whereNumber('item')->name('menu.soldout');
            // Kitchen and bar screens (POS P4): confirmed dishes per station until marked out.
            Route::get('layar/{station}', [KitchenDisplayController::class, 'index'])->whereIn('station', MenuCategory::STATIONS)->name('display.index');
            Route::post('layar/{station}/keluar', [KitchenDisplayController::class, 'out'])->whereIn('station', MenuCategory::STATIONS)->name('display.out');
            Route::post('layar/{station}/kembalikan', [KitchenDisplayController::class, 'back'])->whereIn('station', MenuCategory::STATIONS)->name('display.back');
            Route::post('layar/{station}/batal', [KitchenDisplayController::class, 'cancel'])->whereIn('station', MenuCategory::STATIONS)->name('display.cancel');
            // Siap saji: dishes out of the kitchen and bar until a waiter takes them to the table (then to the cashier).
            Route::get('siap-saji', [ReadyToServeController::class, 'index'])->name('ready.index');
            Route::post('siap-saji/antar', [ReadyToServeController::class, 'serve'])->name('ready.serve');
            Route::post('siap-saji/kembalikan', [ReadyToServeController::class, 'back'])->name('ready.back');
            // The cashier's recap: QR orders the cashier copies by hand while their cashier is not on Odoo 20.
            Route::get('kasir', [CashierRecapController::class, 'index'])->name('cashier.index');
            Route::post('kasir/catat', [CashierRecapController::class, 'record'])->name('cashier.record');
            // A trial of the outlet's Bluetooth receipt printers (no data stored).
            Route::get('uji-printer', PrinterTestController::class)->name('printer.test');
            // Kitchen and bar tickets on Bluetooth receipt printers, for outlets that print instead of the screens.
            Route::get('printer', [PrinterController::class, 'index'])->name('printer.index');
            Route::post('printer/stasiun', [PrinterController::class, 'stations'])->name('printer.stations');
            Route::post('printer/antrean', [PrinterController::class, 'queue'])->name('printer.queue');
            Route::post('printer/tercetak', [PrinterController::class, 'printed'])->name('printer.printed');
            Route::post('printer/cetak-ulang', [PrinterController::class, 'reprint'])->name('printer.reprint');
            Route::post('printer/cetak-lagi', [PrinterController::class, 'again'])->name('printer.again');
            // The outlet's manager (staff role lead): open the outlet's shift, close it, and read its summary.
            Route::get('shift', [ShiftController::class, 'index'])->name('shift.index');
            Route::post('shift/buka', [ShiftController::class, 'open'])->name('shift.open');
            Route::post('shift/tutup', [ShiftController::class, 'close'])->name('shift.close');
            Route::get('shift/{shift}', [ShiftController::class, 'show'])->whereNumber('shift')->name('shift.show');
            // The outlet's manager (staff role lead): tables and seats on the Odoo cashier's floor plan.
            Route::get('kelola/meja', [TableManageController::class, 'index'])->name('tables.index');
            Route::get('kelola/meja/cetak', [TableManageController::class, 'print'])->name('tables.print');
            Route::post('kelola/meja', [TableManageController::class, 'store'])->name('tables.store');
            Route::put('kelola/meja/{table}', [TableManageController::class, 'update'])->whereNumber('table')->name('tables.update');
            Route::post('kelola/meja/{table}/nonaktif', [TableManageController::class, 'deactivate'])->whereNumber('table')->name('tables.deactivate');
            // The outlet's manager: the menu in the Odoo cashier (new dishes, prices and removals wait for back office).
            Route::get('kelola/menu', [MenuManageController::class, 'index'])->name('menu.manage');
            Route::post('kelola/menu', [MenuManageController::class, 'store'])->name('menu.store');
            Route::put('kelola/menu/{item}', [MenuManageController::class, 'update'])->whereNumber('item')->name('menu.update');
            Route::post('kelola/menu/{item}/kosong', [MenuManageController::class, 'unavailable'])->whereNumber('item')->name('menu.unavailable');
            Route::post('kelola/menu/{item}/hapus', [MenuManageController::class, 'archive'])->whereNumber('item')->name('menu.archive');
        });
    });
});

Route::middleware(['auth'])->group(function () {
    Route::get('persetujuan', [ApprovalController::class, 'index'])->name('approvals.index');
    Route::post('persetujuan/{submission}/setujui', [ApprovalController::class, 'approve'])->name('approvals.approve');
    Route::post('persetujuan/{submission}/tolak', [ApprovalController::class, 'reject'])->name('approvals.reject');
    Route::get('persetujuan/{submission}/foto', [ApprovalController::class, 'photo'])->name('approvals.photo');
    Route::get('pembatalan', [CancellationReportController::class, 'index'])->name('cancellations.index');
    Route::get('pembatalan/unduh', [CancellationReportController::class, 'download'])->name('cancellations.download');
    Route::get('layanan', [TableServiceReportController::class, 'index'])->name('table-service.index');
    Route::get('shift', [ShiftReportController::class, 'index'])->name('shifts.index');
    Route::get('shift/unduh', [ShiftReportController::class, 'download'])->name('shifts.download');
    Route::get('pelanggan', [CustomerController::class, 'index'])->name('customers.index');
    Route::get('pelanggan/unduh', [CustomerController::class, 'download'])->name('customers.download');
    Route::get('keuangan', [FinanceReportController::class, 'index'])->name('finance.index');
    Route::get('keuangan/unduh', [FinanceReportController::class, 'download'])->name('finance.download');
    Route::get('keuangan/akun', [AccountMappingController::class, 'index'])->name('finance.accounts');
    Route::post('keuangan/akun', [AccountMappingController::class, 'store'])->name('finance.accounts.store');
    // Standard recipes and food cost per recipe, outlet, and central kitchen (finance stage L3).
    Route::get('resep', [RecipeController::class, 'index'])->name('recipes.index');
    Route::get('resep/bahan', [RecipeIngredientController::class, 'index'])->name('recipes.ingredients');
    Route::post('resep/bahan', [RecipeIngredientController::class, 'store'])->name('recipes.ingredients.store');
    Route::get('resep/{recipe}', [RecipeController::class, 'show'])->whereNumber('recipe')->name('recipes.show');
    Route::post('resep/{recipe}', [RecipeController::class, 'update'])->whereNumber('recipe')->name('recipes.update');
});

// Restaurant POS: menu and tables copied from each outlet's Odoo restaurant cashier, and the QR stickers.
Route::middleware(['auth'])->group(function () {
    Route::get('menu', [MenuController::class, 'index'])->name('menu.index');
    Route::patch('menu/kategori/{menuCategory}', [MenuController::class, 'station'])->name('menu.station');
    // The guest menu's photos per category, laid out like the printed e-menu (only in the app, not in Odoo).
    Route::post('menu/kategori/{menuCategory}/foto', [MenuPhotoController::class, 'update'])->name('menu.category-photo');
    Route::post('menu/sinkron', [MenuController::class, 'sync'])->name('menu.sync');
    // Back office keeps the menu and tables too, sent to the Odoo cashier at once (it approves the manager's changes).
    Route::post('menu/{outlet}/baru', [MenuController::class, 'store'])->whereNumber('outlet')->name('menu.store');
    Route::put('menu/item/{menuItem}', [MenuController::class, 'update'])->name('menu.update');
    Route::post('menu/item/{menuItem}/kosong', [MenuController::class, 'unavailable'])->name('menu.unavailable');
    Route::post('menu/item/{menuItem}/hapus', [MenuController::class, 'archive'])->name('menu.archive');
    // The shared list of choices (doneness, sauce, quick notes): Odoo no-variant attributes, kept by back office.
    Route::get('menu/pilihan', [MenuOptionController::class, 'index'])->name('menu.options');
    Route::post('menu/pilihan', [MenuOptionController::class, 'store'])->name('menu.options.store');
    Route::put('menu/pilihan/{optionGroup}', [MenuOptionController::class, 'rename'])->whereNumber('optionGroup')->name('menu.options.rename');
    Route::post('menu/pilihan/{optionGroup}/isi', [MenuOptionController::class, 'addValue'])->whereNumber('optionGroup')->name('menu.options.add-value');
    Route::post('menu/pilihan/{optionGroup}/urutan', [MenuOptionController::class, 'reorder'])->whereNumber('optionGroup')->name('menu.options.reorder');
    Route::put('menu/pilihan/isi/{optionValue}', [MenuOptionController::class, 'renameValue'])->whereNumber('optionValue')->name('menu.options.rename-value');
    Route::get('meja', [DiningTableController::class, 'index'])->name('tables.index');
    Route::get('meja/cetak', [DiningTableController::class, 'print'])->name('tables.print');
    Route::post('meja/{outlet}/tambah', [DiningTableController::class, 'store'])->whereNumber('outlet')->name('tables.store');
    Route::put('meja/{diningTable}', [DiningTableController::class, 'update'])->whereNumber('diningTable')->name('tables.update');
    Route::post('meja/{diningTable}/nonaktif', [DiningTableController::class, 'deactivate'])->whereNumber('diningTable')->name('tables.deactivate');
    Route::post('meja/{diningTable}/ganti-kode', [DiningTableController::class, 'regenerate'])->name('tables.regenerate');
    Route::post('meja/{outlet}/take-away', [DiningTableController::class, 'takeaway'])->whereNumber('outlet')->name('tables.takeaway');
    Route::patch('meja/pesan-qr/{outlet}', [DiningTableController::class, 'ordering'])->name('tables.ordering');
    Route::patch('meja/tagihan/{outlet}', [DiningTableController::class, 'billing'])->name('tables.billing');
    Route::patch('meja/tiket/{outlet}', [DiningTableController::class, 'tickets'])->name('tables.tickets');
    Route::patch('meja/lokasi/{outlet}', [DiningTableController::class, 'location'])->name('tables.location');
});

// Guests: the QR on a table opens that outlet's menu and, when the outlet takes them, orders from the table.
// No account; throttled against guessing codes and against flooding the service station.
Route::where(['code' => '[a-z0-9]{6,16}', 'ref' => '[0-9a-fA-F-]{36}'])->group(function () {
    Route::get('m/{code}', [CustomerMenuController::class, 'show'])->middleware('throttle:60,1')->name('guest.menu');
    Route::post('m/{code}/pesan', [GuestOrderController::class, 'store'])->middleware('throttle:guest-order')->name('guest.order.store');
    Route::get('m/{code}/pesanan/{ref}', [GuestOrderController::class, 'show'])->middleware('throttle:guest-order-status')->name('guest.order');
    Route::put('m/{code}/pesanan/{ref}', [GuestOrderController::class, 'update'])->middleware('throttle:guest-order')->name('guest.order.update');
    Route::post('m/{code}/pesanan/{ref}/batal', [GuestOrderController::class, 'cancel'])->middleware('throttle:guest-order')->name('guest.order.cancel');
});

// The guest menu's category photos: public like the menu, named after their content and cached for a year.
Route::get('foto-menu/{tenant}/{file}', [MenuPhotoController::class, 'show'])
    ->where(['tenant' => '[0-9]+', 'file' => '[0-9a-f]{64}\.(jpg|png|webp)'])->middleware('throttle:600,1')->name('menu.photo');

// Table statuses for the outlet's Odoo cashier floor plan (resto_bridge); the secret in the address is the key.
Route::get('kasir/{token}/meja', PosTableStatusController::class)->where('token', '[A-Za-z0-9]{40}')
    ->middleware('throttle:120,1')->name('pos.tables');
