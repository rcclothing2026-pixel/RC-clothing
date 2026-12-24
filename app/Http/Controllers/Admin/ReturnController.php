<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReturnRequest;
use App\Services\StockKeeping\OrderCancel;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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

    public function update(Request $request, ReturnRequest $return): RedirectResponse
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
            if (! OrderCancel::receive($return, $note + ['resolved_at' => now()])) {
                $return->update($note);
            }
        } else {
            $return->update($note + ['status' => $data['status'], 'resolved_at' => now()]);
        }

        return redirect()->route('admin.returns.show', $return)->with('success', 'وضعیت مرجوعی به‌روزرسانی شد.');
    }
}
