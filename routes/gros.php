<?php

/*
| Stránky a akcie Groša. Načítavajú sa dvakrát: v routes/web.php pre web
| (session, Inertia) a v routes/api.php pre mobilnú appku (token, JSON).
| Pridaná route je tak hneď dostupná v oboch.
*/

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CarController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\GoalController;
use App\Http\Controllers\InvestmentController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\OutlookController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ReserveController;
use App\Http\Controllers\RetirementController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\WrappedController;
use Illuminate\Support\Facades\Route;

Route::get('dashboard', DashboardController::class)->name('dashboard');

// Účty
Route::get('accounts', [AccountController::class, 'index'])->name('accounts.index');
Route::post('accounts', [AccountController::class, 'store'])->name('accounts.store');
Route::get('accounts/{account}', [AccountController::class, 'show'])->name('accounts.show');
Route::put('accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
Route::delete('accounts/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');

// Transakcie
Route::get('transactions', [TransactionController::class, 'index'])->name('transactions.index');
Route::post('transactions', [TransactionController::class, 'store'])->name('transactions.store');
Route::get('transactions/suggest-category', [TransactionController::class, 'suggestCategory'])->name('transactions.suggest-category');
Route::patch('transactions/event', [TransactionController::class, 'bulkEvent'])->name('transactions.event');
Route::put('transactions/{transaction}', [TransactionController::class, 'update'])->name('transactions.update');
Route::patch('transactions/{transaction}/exclusion', [TransactionController::class, 'exclusion'])->name('transactions.exclusion');
Route::post('transactions/{transaction}/refunds', [TransactionController::class, 'storeRefund'])->name('transactions.refunds.store');
Route::patch('transactions/{transaction}/refund-link', [TransactionController::class, 'refundLink'])->name('transactions.refund-link');
Route::delete('transactions/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');

// Bločky k výdavkom a položky z nich
Route::get('assistant', [AssistantController::class, 'index'])->name('assistant.index');
Route::post('assistant/ask', [AssistantController::class, 'ask'])->middleware('throttle:12,1')->name('assistant.ask');

Route::get('items', [ReceiptController::class, 'index'])->name('items.index');
Route::get('items/detail', [ReceiptController::class, 'itemDetail'])->name('items.detail');
Route::post('receipts', [ReceiptController::class, 'draft'])->middleware('throttle:20,1')->name('receipts.draft');
Route::delete('receipts/{receipt}/draft', [ReceiptController::class, 'discardDraft'])->name('receipts.draft.discard');
Route::post('transactions/{transaction}/receipt', [ReceiptController::class, 'store'])->middleware('throttle:20,1')->name('receipts.store');
Route::get('receipts/{receipt}/file', [ReceiptController::class, 'file'])->name('receipts.file');
Route::get('receipts/{receipt}/split', [ReceiptController::class, 'split'])->name('receipts.split');
Route::post('receipts/{receipt}/reprocess', [ReceiptController::class, 'reprocess'])->middleware('throttle:20,1')->name('receipts.reprocess');
Route::patch('receipts/{receipt}/returned', [ReceiptController::class, 'returnItems'])->name('receipts.returned');
Route::delete('receipts/{receipt}', [ReceiptController::class, 'destroy'])->name('receipts.destroy');
Route::patch('receipt-items/{item}', [ReceiptController::class, 'updateItem'])->name('receipt-items.update');
Route::patch('receipt-items/{item}/returned', [ReceiptController::class, 'returnItem'])->name('receipt-items.returned');

// Investície
Route::get('investments', [InvestmentController::class, 'index'])->name('investments.index');
Route::post('investments', [InvestmentController::class, 'store'])->name('investments.store');
Route::post('investments/refresh', [InvestmentController::class, 'refresh'])->name('investments.refresh');
Route::get('investments/history', [InvestmentController::class, 'history'])->name('investments.history');
Route::get('investments/analytics', [InvestmentController::class, 'analytics'])->name('investments.analytics');
Route::put('investments/{investment}', [InvestmentController::class, 'update'])->name('investments.update');
Route::delete('investments/{investment}', [InvestmentController::class, 'destroy'])->name('investments.destroy');
Route::get('investments/{investment}/history', [InvestmentController::class, 'investmentHistory'])->name('investments.investment-history');
Route::get('investments/{investment}/price', [InvestmentController::class, 'historicalPrice'])->name('investments.price');
Route::patch('investments/{investment}/contributing', [InvestmentController::class, 'contributing'])->name('investments.contributing');
Route::post('investments/{investment}/lots', [InvestmentController::class, 'storeLot'])->name('investments.lots.store');
Route::delete('investments/{investment}/lots/{lot}', [InvestmentController::class, 'destroyLot'])->name('investments.lots.destroy');

// Oplatí sa mi to?
Route::get('purchase', [PurchaseController::class, 'index'])->name('purchase.index');
Route::get('purchase/calculate', [PurchaseController::class, 'calculate'])->name('purchase.calculate');

// Núdzový fond
Route::get('reserve', [ReserveController::class, 'index'])->name('reserve.index');
Route::post('reserve', [ReserveController::class, 'store'])->name('reserve.store');

// Dôchodok
Route::get('retirement', [RetirementController::class, 'index'])->name('retirement.index');
Route::get('retirement/simulate', [RetirementController::class, 'simulate'])->name('retirement.simulate');
Route::post('retirement', [RetirementController::class, 'store'])->name('retirement.store');

// Výhľad účtov, ciele a mesiac po škole
Route::get('outlook', [OutlookController::class, 'index'])->name('outlook.index');
Route::post('outlook/income', [OutlookController::class, 'income'])->name('outlook.income');
Route::post('outlook/after', [OutlookController::class, 'after'])->name('outlook.after');
Route::post('outlook/one-off', [OutlookController::class, 'oneOff'])->name('outlook.one-off');

// Koľko stojí auto
Route::get('car', CarController::class)->name('car');

// Predplatné
Route::get('subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
Route::post('subscriptions', [SubscriptionController::class, 'store'])->name('subscriptions.store');
Route::put('subscriptions/{subscription}', [SubscriptionController::class, 'update'])->name('subscriptions.update');
Route::delete('subscriptions/{subscription}', [SubscriptionController::class, 'destroy'])->name('subscriptions.destroy');

// Úvery
Route::get('loans', [LoanController::class, 'index'])->name('loans.index');
Route::post('loans', [LoanController::class, 'store'])->name('loans.store');
Route::put('loans/{loan}', [LoanController::class, 'update'])->name('loans.update');
Route::delete('loans/{loan}', [LoanController::class, 'destroy'])->name('loans.destroy');

// Sporiace ciele
Route::post('goals', [GoalController::class, 'store'])->name('goals.store');
Route::post('goals/deposit', [GoalController::class, 'deposit'])->name('goals.deposit');
Route::put('goals/{goal}', [GoalController::class, 'update'])->name('goals.update');
Route::delete('goals/{goal}', [GoalController::class, 'destroy'])->name('goals.destroy');

// Udalosti (dovolenka, svadba…) — skupina výdavkov naprieč kategóriami
Route::get('events', [EventController::class, 'index'])->name('events.index');
Route::post('events', [EventController::class, 'store'])->name('events.store');
Route::get('events/{event}', [EventController::class, 'show'])->name('events.show');
Route::put('events/{event}', [EventController::class, 'update'])->name('events.update');
Route::delete('events/{event}', [EventController::class, 'destroy'])->name('events.destroy');
Route::get('events/{event}/candidates', [EventController::class, 'candidates'])->name('events.candidates');
Route::put('events/{event}/transactions', [EventController::class, 'sync'])->name('events.sync');

// Rozpočty
Route::get('budgets', [BudgetController::class, 'index'])->name('budgets.index');
Route::post('budgets', [BudgetController::class, 'store'])->name('budgets.store');
Route::get('budgets/{budget}/transactions', [BudgetController::class, 'transactions'])->name('budgets.transactions');
Route::put('budgets/{budget}', [BudgetController::class, 'update'])->name('budgets.update');
Route::delete('budgets/{budget}', [BudgetController::class, 'destroy'])->name('budgets.destroy');

// Medziročne
// Medziročne je teraz sekcia v Analýzach
Route::redirect('yoy', '/analytics#po-rokoch');

// Analýzy
Route::get('analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
Route::get('analytics/category', [AnalyticsController::class, 'category'])->name('analytics.category');

// Wrapped — ročné zhrnutie
Route::get('wrapped', [WrappedController::class, 'index'])->name('wrapped.index');
Route::post('wrapped/{year}/seen', [WrappedController::class, 'seen'])->whereNumber('year')->name('wrapped.seen');
Route::post('wrapped/{year}/finalize', [WrappedController::class, 'finalize'])->whereNumber('year')->middleware('throttle:6,1')->name('wrapped.finalize');
Route::delete('wrapped/{year}/finalize', [WrappedController::class, 'reopen'])->whereNumber('year')->name('wrapped.reopen');
Route::post('wrapped/{year}/analysis', [WrappedController::class, 'analyze'])->whereNumber('year')->middleware('throttle:6,1')->name('wrapped.analyze');
Route::post('wrapped/{year}/resolutions', [WrappedController::class, 'storeResolutions'])->whereNumber('year')->name('wrapped.resolutions.store');
Route::delete('wrapped/resolutions/{resolution}', [WrappedController::class, 'destroyResolution'])->name('wrapped.resolutions.destroy');

// Kategórie (správa)
Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');
