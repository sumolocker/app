<?php

use App\Http\Controllers\JournalController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('journals.index');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::resource('journals', JournalController::class)
        ->only(['index', 'store', 'show', 'update', 'destroy']);

    Route::patch('journals/{journal}/name', [JournalController::class, 'rename'])
        ->name('journals.rename');

    Route::get('journals/{journal}/accounts', [JournalController::class, 'accounts'])
        ->name('journals.accounts');
    Route::post('journals/{journal}/accounts', [JournalController::class, 'storeAccount'])
        ->name('journals.accounts.store');
    Route::post('journals/{journal}/accounts/rename', [JournalController::class, 'renameAccount'])
        ->name('journals.accounts.rename');

    Route::get('journals/{journal}/transactions', [JournalController::class, 'transactions'])
        ->name('journals.transactions');
    Route::post('journals/{journal}/transactions', [JournalController::class, 'storeTransaction'])
        ->name('journals.transactions.store');
    Route::patch('journals/{journal}/transactions/{txId}', [JournalController::class, 'updateTransaction'])
        ->name('journals.transactions.update');
    Route::delete('journals/{journal}/transactions/{txId}', [JournalController::class, 'deleteTransaction'])
        ->name('journals.transactions.delete');

    Route::post('journals/import', [JournalController::class, 'importStore'])
        ->name('journals.import');

    Route::post('journals/{journal}/import/replace', [JournalController::class, 'importReplace'])
        ->name('journals.import.replace');

    Route::get('journals/{journal}/tools/backfill-txid', [JournalController::class, 'backfillTxIdPreview'])
        ->name('journals.tools.backfillTxId');
    Route::post('journals/{journal}/tools/backfill-txid', [JournalController::class, 'backfillTxIdApply'])
        ->name('journals.tools.backfillTxId.apply');
    Route::post('journals/{journal}/normalise-accounts', [JournalController::class, 'normaliseAccounts'])
        ->name('journals.normaliseAccounts');

    Route::get('journals/{journal}/download', [JournalController::class, 'download'])
        ->name('journals.download');

    Route::get('journals/{journal}/balancesheet', [JournalController::class, 'balanceSheet'])
        ->name('journals.balancesheet');

    Route::get('journals/{journal}/profitloss', [JournalController::class, 'profitLoss'])
        ->name('journals.profitloss');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
