<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\StockkeeepingLog;
use App\Services\StockKeeping\StockKeepingClient;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class ReturnController extends Controller
{
    public function index(Request $request): View
    {
        $returns = ReturnRequest::with('order')
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('admin.returns.index', [
            'returns' => $returns,
            'statuses' => ReturnRequest::STATUS_LABELS,
        ]);
    }

    public function show(ReturnRequest $return): View
    {
        return view('admin.returns.show', [
            'return' => $return->load('order', 'user'),
            'statuses' => ReturnRequest::STATUS_LABELS,
        ]);
    }

    public function update(Request $request, ReturnRequest $return, StockKeepingClient $stockKeeping): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:approved,rejected,received'],
            'admin_note' => ['nullable', 'string', 'max:500'],
        ]);

        // Received = the goods are back in stock. That happens once, and is not taken back from here.
        if ($return->status === ReturnRequest::STATUS_RECEIVED && $data['status'] !== ReturnRequest::STATUS_RECEIVED) {
            return back()->with('error', 'کالای این مرجوعی دریافت و به موجودی برگشته است؛ وضعیت آن دیگر تغییر نمی‌کند.');
        }
        $note = ['admin_note' => $data['admin_note'] ?? null];
        if ($data['status'] === ReturnRequest::STATUS_RECEIVED) {
            if (\App\Services\StockKeeping\OrderCancel::claimReceived($return, $note + ['resolved_at' => now()])) {
                $this->restock($return, $stockKeeping);
            } else {
                $return->update($note);
            }
        } else {
            $return->update($note + ['status' => $data['status'], 'resolved_at' => now()]);
        }

        return redirect()->route('admin.returns.show', $return)->with('success', 'وضعیت مرجوعی به‌روزرسانی شد.');
    }

    private function restock(ReturnRequest $return, StockKeepingClient $stockKeeping): void
    {
        $skItems = [];
        foreach ($return->items as $it) {
            $qty = (int) ($it['quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            // A kit puts its components back (a kit StoqS knows: its placeholder variant, StoqS expands it).
            $variant = ! empty($it['product_variant_id']) ? ProductVariant::with('product')->find($it['product_variant_id']) : null;
            $plan = \App\Services\StockKeeping\StoqsKits::restock($variant, $qty,
                ! empty($it['stockkeeping_variant_id']) ? (int) $it['stockkeeping_variant_id'] : null, ! empty($it['sku']) ? (string) $it['sku'] : null, $return->order?->number);
            foreach ($plan['local'] as $id => $n) {
                ProductVariant::where('id', $id)->increment('stock_qty', $n);
            }
            array_push($skItems, ...$plan['stoqs']);
        }

        if (\App\Services\StockKeeping\StoqsSites::supports('sale_returns')) {
            \App\Services\StockKeeping\StoqsReturns::receive($return);   // 5.2.138: StoqS restocks itself
        } elseif ($skItems) {
            $ref = 'RET-'.$return->id;
            $orderId = $return->order_id ?? null;
            try {
                $stockKeeping->adjustStock($skItems, 'website_return', $ref);
                StockkeeepingLog::record(
                    StockkeeepingLog::TYPE_RETURN_RESTOCK, 'out', $ref, $orderId, $skItems,
                );
            } catch (Throwable $e) {
                report($e); // local restock already done; StoqS sync is best-effort
                StockkeeepingLog::record(
                    StockkeeepingLog::TYPE_RETURN_RESTOCK, 'out', $ref, $orderId, $skItems,
                    'failed', null, $e->getMessage(),
                );
            }
        }
    }
}
