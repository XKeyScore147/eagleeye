<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\LedgerPresenter;
use App\Services\Wallet\WalletService;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public function __construct(private readonly WalletService $wallet) {}

    public function show(Request $request)
    {
        return response()->json(['data' => $this->wallet->summary($request->user()) + [
            'can_recharge' => $request->user()->isApproved(),
            'recharge' => ['web_url' => url('/wallet'), 'mobile_checkout_enabled' => config('eagleeye.recharge.mobile_checkout_enabled'), 'mode' => config('services.razorpay.mode'),
                'min' => \App\Support\Money::toArray((int) config('eagleeye.recharge.min_paise')), 'max' => \App\Support\Money::toArray((int) config('eagleeye.recharge.max_paise')),
                'presets' => array_map(fn ($p) => \App\Support\Money::toArray($p), config('eagleeye.recharge.presets_paise'))],
        ]]);
    }

    public function transactions(Request $request)
    {
        $request->validate(['type' => ['nullable', 'in:credit,debit'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $page = WalletLedgerEntry::where('user_id', $request->user()->id)
            ->when($request->query('type'), fn ($q, $t) => $q->where('direction', $t))
            ->latest('id')->paginate((int) $request->query('per_page', 25));

        return response()->json([
            'data' => collect($page->items())->map(fn ($e) => LedgerPresenter::forCustomer($e)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
        ]);
    }

    public function export(Request $request)
    {
        $entries = WalletLedgerEntry::where('user_id', $request->user()->id)->oldest('id')->cursor();

        return response()->streamDownload(function () use ($entries) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Description', 'Type', 'Amount (INR)', 'Balance after (INR)', 'Reference']);
            foreach ($entries as $e) {
                $row = LedgerPresenter::forCustomer($e);
                fputcsv($out, [$e->created_at->format('Y-m-d H:i:s'), $row['label'], $row['type_label'], number_format($e->signedAmount() / 100, 2, '.', ''), number_format($e->balance_after_paise / 100, 2, '.', ''), $row['reference']]);
            }
            fclose($out);
        }, 'eagleeye-wallet-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv']);
    }
}
