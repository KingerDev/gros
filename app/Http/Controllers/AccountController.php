<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Receipt;
use App\Services\AccountHistoryService;
use App\Services\ExpenseClassifier;
use App\Services\Receipts\ItemCategories;
use App\Services\SplitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AccountController extends Controller
{
    public function index(Request $request, AccountHistoryService $history): Response
    {
        $accounts = $request->user()->accounts()->orderByDesc('balance')->get()
            ->each(fn (Account $a) => $a->withTypeLabel());

        return Inertia::render('gros/Accounts', [
            'accounts' => $accounts,
            'total' => (float) $accounts->sum('balance'),
            // zostatky za posledných 12 týždňov, id účtu → rad čísel
            'history' => (object) $history->weekly($request->user()),
        ]);
    }

    public function show(Request $request, Account $account, SplitService $splits, ExpenseClassifier $classifier, ItemCategories $itemCategories): Response
    {
        abort_unless($account->user_id === $request->user()->id, 403);

        // Transakcie účtu + prevody, ktoré na účet prichádzajú (to_account_id)
        $txns = $request->user()->transactions()
            ->where(fn ($q) => $q->where('account_id', $account->id)->orWhere('to_account_id', $account->id))
            ->forList()
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        // Príjmy/výdavky účtu = len skutočné príjmy/výdavky (prevody sa nerátajú)
        $income = (float) $txns->where('type', 'income')->where('account_id', $account->id)->sum('amount');
        $expense = (float) $txns->where('type', 'expense')->where('account_id', $account->id)->sum('amount');
        // Prevody: dnu (na účet) a von (z účtu)
        $transfersIn = (float) $txns->where('type', 'transfer')->where('to_account_id', $account->id)->sum('amount');
        $transfersOut = (float) $txns->where('type', 'transfer')->where('account_id', $account->id)->sum('amount');

        return Inertia::render('gros/AccountDetail', [
            'account' => $account->withTypeLabel(),
            'transactions' => $splits->collapse($txns),
            'accounts' => $request->user()->accounts()->orderBy('name')->get(['id', 'name']),
            'income' => $income,
            'expense' => $expense,
            'net' => $income - $expense,
            'transfersIn' => $transfersIn,
            'transfersOut' => $transfersOut,
            // okná akcií nad riadkom (doklad, rozdelenie) sú tie isté ako v Transakciách
            'receiptlessCategoryIds' => $classifier->receiptlessCategoryIds($request->user()),
            'itemCategories' => $itemCategories->labels($request->user()->id),
            'itemCategoryGroups' => $itemCategories->groups($request->user()->id),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'string', 'max:60'],
            'balance' => ['required', 'numeric'],
        ]);

        $count = $request->user()->accounts()->count();
        $palette = config('gros.palette');
        $data['color'] = $palette[$count % count($palette)];

        $request->user()->accounts()->create($data);

        return back()->with('success', 'Účet pridaný.');
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        abort_unless($account->user_id === $request->user()->id, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'string', 'max:60'],
            'balance' => ['required', 'numeric'],
        ]);

        $account->update($data);

        return back()->with('success', 'Účet upravený.');
    }

    public function destroy(Request $request, Account $account): RedirectResponse
    {
        abort_unless($account->user_id === $request->user()->id, 403);

        // transakcie účtu zmaže DB kaskáda — bločky cez model, nech zmiznú aj ich PDF
        Receipt::whereHas('transaction', fn ($q) => $q->where('account_id', $account->id))->get()->each->delete();

        $account->delete();

        return redirect()->route('accounts.index')->with('success', 'Účet zmazaný.');
    }
}
