<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\CashReport;
use App\Models\CommissaryPurchase;
use App\Models\Inventory;
use App\Models\Marination;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DeliverySchedule;
use App\Models\EodReport;
use App\Models\InventoryLog;
use App\Models\InventoryRequest;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Services\CommissaryService;
use App\Services\DeliveryPlanner;
use App\Services\InventoryService;
use App\Services\SummaryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Owner-only pages: verify staff entries, pricing setup, raw chicken deliveries, commissary stock. */
class OwnerController extends Controller
{
    public function __construct(private InventoryService $stock, private CommissaryService $commissary)
    {
    }

    // ---------------- Verify staff inventory entries ----------------

    public function verify(Request $r, SummaryService $summary)
    {
        $branchId = ctype_digit((string) $r->query('branch')) ? (int) $r->query('branch') : null;
        $today = Carbon::today();
        $names = Branch::orderBy('branch_id')->pluck('branch_name', 'branch_id')->all();

        $pending = InventoryRequest::with('branch', 'requester')->where('status', 'pending')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('requested_at')->get();

        $history = InventoryRequest::with('branch', 'requester', 'reviewer')->where('status', '!=', 'pending')
            ->whereColumn('requested_by', '!=', 'reviewed_by')   // staff entries only
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderByDesc('reviewed_at')->limit(20)->get();

        // Stock that staff used by hand (not production) in the last 7 days: who, what, why
        $usage = InventoryLog::with('user', 'branch')
            ->where(fn ($q) => $q->whereNull('reason')->orWhere('reason', '!=', 'Production'))
            ->whereHas('user', fn ($q) => $q->where('role', 'staff'))
            ->where('log_date', '>=', $today->copy()->subDays(6)->toDateString())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderByDesc('log_date')->orderByDesc('log_id')->limit(40)->get();

        // Today's end of day checklist per branch
        $eods = EodReport::whereDate('report_date', $today)->get()->keyBy('branch_id');
        $cash = CashReport::whereDate('report_date', $today)->get()->keyBy('branch_id');
        $short = Delivery::with('items', 'branch', 'receiver')->where('status', 'received')
            ->where('received_at', '>=', $today->copy()->subDays(7))
            ->get()->filter(fn ($d) => $d->items->contains(fn ($i) => (int) $i->qty_received !== (int) $i->qty_sent));

        $today_status = Branch::orderBy('branch_id')->get()->map(function ($b) use ($eods, $cash) {
            $e = $eods->get($b->branch_id);
            $c = $cash->get($b->branch_id);

            return [
                'branch' => $b->branch_name,
                'id' => $b->branch_id,
                'eod' => $e,
                'cash' => $c,
                'variance' => CashReport::variance($e, $c),
            ];
        });

        return view('owner.verify', [
            'pending' => $pending,
            'history' => $history,
            'usage' => $usage,
            'loss_reasons' => InventoryLog::LOSS_REASONS,
            'missing' => $summary->missingReports($branchId, $names),
            'today_status' => $today_status,
            'short_deliveries' => $short,
            'branches' => Branch::orderBy('branch_id')->get(),
            'selected' => $branchId,
        ]);
    }

    public function approve(Request $r, $id)
    {
        $note = $r->validate(['review_note' => 'nullable|string|max:255'])['review_note'] ?? null;
        $done = $this->review((int) $id, 'approved', $note);

        return back()->with($done ? 'success' : 'error', $done ? 'Entry approved and added to stock.' : 'That entry was already reviewed.');
    }

    public function reject(Request $r, $id)
    {
        $note = $r->validate(['review_note' => 'nullable|string|max:255'])['review_note'] ?? null;
        $done = $this->review((int) $id, 'rejected', $note);

        return back()->with($done ? 'success' : 'error', $done ? 'Entry rejected. Stock was not changed.' : 'That entry was already reviewed.');
    }

    public function approveAll(Request $r)
    {
        $ids = $r->validate(['ids' => 'required|array', 'ids.*' => 'integer'])['ids'];
        $count = 0;
        foreach ($ids as $id) {
            $count += $this->review((int) $id, 'approved', null) ? 1 : 0;
        }

        return back()->with('success', "Approved {$count} entr" . ($count === 1 ? 'y.' : 'ies.'));
    }

    /** Approve or reject one pending entry. Returns false if it was already reviewed. */
    private function review(int $id, string $status, ?string $note): bool
    {
        return DB::transaction(function () use ($id, $status, $note) {
            $req = InventoryRequest::whereKey($id)->lockForUpdate()->first();
            if (!$req || $req->status !== 'pending') {
                return false;
            }

            if ($status === 'approved') {
                $this->stock->add($req->branch_id, $req->item_name, $req->qty);
            }

            $req->update([
                'status' => $status,
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
                'review_note' => $note,
            ]);

            return true;
        });
    }

    // ---------------- Pricing setup: whole and half ----------------

    public function pricing()
    {
        return view('owner.pricing', [
            'products' => Product::orderBy('product_id')->get(),
            'history' => PriceHistory::with('product', 'user')->orderByDesc('changed_at')->limit(20)->get(),
        ]);
    }

    public function updatePricing(Request $r)
    {
        $data = $r->validate([
            'price' => 'required|array',
            'price.whole' => 'required|numeric|min:1|max:100000',
            'price.half' => 'required|numeric|min:1|max:100000',
        ]);

        if ($data['price']['half'] > $data['price']['whole']) {
            return back()->withInput()->withErrors(['price.half' => 'The half price should not be higher than the whole price.']);
        }

        $changed = 0;
        DB::transaction(function () use ($data, &$changed) {
            foreach (Product::lockForUpdate()->get() as $p) {
                $new = round((float) $data['price'][$p->code], 2);
                if ($new === round($p->price, 2)) {
                    continue;
                }
                PriceHistory::create([
                    'product_id' => $p->product_id,
                    'old_price' => $p->price,
                    'new_price' => $new,
                    'changed_by' => auth()->id(),
                    'changed_at' => now(),
                ]);
                $p->update(['price' => $new, 'updated_at' => now(), 'updated_by' => auth()->id()]);
                $changed++;
            }
        });

        return back()->with('success', $changed ? 'Prices updated. New end-of-day reports will use them.' : 'No price changed.');
    }

    // ---------------- Raw chicken deliveries ----------------

    public function deliveries(DeliveryPlanner $planner)
    {
        $branches = Branch::with('deliverySchedules')->orderBy('branch_id')->get();
        $plans = $planner->plan();

        return view('owner.deliveries', [
            'branches' => $branches,
            'plans' => $plans,
            'commissary' => $planner->commissaryNeed($plans),
            'commissary_stock' => $this->commissaryStock(),
            'deliveries' => Delivery::with('items', 'branch', 'receiver')->orderByDesc('delivery_date')
                ->orderByDesc('delivery_id')->limit(30)->get(),
            'days' => DeliverySchedule::DAYS,
            'items' => $this->commissaryStock()->pluck('item_name')
                ->reject(fn ($n) => in_array($n, [InventoryService::MARINATED_CHICKEN, InventoryService::RAW_CHICKEN], true))->values(),
            'commissary' => Branch::commissary(),
        ]);
    }

    /** Which weekdays (and what time) raw chicken goes to a branch. */
    public function saveSchedule(Request $r)
    {
        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'days' => 'nullable|array',
            'days.*' => 'integer|between:0,6',
            'delivery_time' => 'required|date_format:H:i',
        ]);

        DB::transaction(function () use ($data) {
            DeliverySchedule::where('branch_id', $data['branch_id'])->delete();
            foreach (array_unique($data['days'] ?? []) as $day) {
                DeliverySchedule::create([
                    'branch_id' => $data['branch_id'],
                    'day_of_week' => $day,
                    'delivery_time' => $data['delivery_time'],
                ]);
            }
        });

        $b = Branch::find($data['branch_id']);

        return redirect('/owner/deliveries')->with('success', $b?->is_commissary
            ? "Supplier delivery days for {$b->branch_name} (commissary) saved."
            : "Marinated chicken delivery schedule for {$b?->branch_name} saved.");
    }

    /**
     * Send marinated chicken (and up to 3 other items) from the commissary to another branch.
     * The items leave the commissary stock now; the branch stock goes up when its staff confirm what arrived.
     */
    public function dispatchDelivery(Request $r)
    {
        $commissaryId = Branch::commissaryId();
        $data = $r->validate([
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'branch_id')->where(fn ($q) => $q->whereRaw('is_commissary = false'))],
            'delivery_date' => 'required|date|after_or_equal:today',
            'raw_qty' => 'nullable|integer|min:0|max:100000',
            'extra' => 'nullable|array|max:5',
            'extra.*.item' => 'nullable|string|max:100',
            'extra.*.qty' => 'nullable|integer|min:1|max:100000|required_with:extra.*.item',
            'notes' => 'nullable|string|max:255',
        ], ['branch_id.exists' => 'Choose a branch to send to. The commissary does not send to itself.']);

        $items = [];
        if (($data['raw_qty'] ?? 0) > 0) {
            $items[] = ['item_name' => InventoryService::MARINATED_CHICKEN, 'qty_sent' => (int) $data['raw_qty']];
        }
        foreach ($data['extra'] ?? [] as $x) {
            if (!empty($x['item'])) {
                $items[] = ['item_name' => InventoryService::normalize($x['item']), 'qty_sent' => (int) $x['qty']];
            }
        }
        if (!$items) {
            return back()->withInput()->withErrors(['raw_qty' => 'Enter how many marinated chickens (or another item) to send.']);
        }
        if (!$commissaryId) {
            return back()->withInput()->withErrors(['raw_qty' => 'No branch is set as the commissary.']);
        }

        try {
            DB::transaction(function () use ($data, $items) {
                $delivery = Delivery::create([
                    'branch_id' => $data['branch_id'],
                    'delivery_date' => $data['delivery_date'],
                    'status' => 'in_transit',
                    'notes' => $data['notes'] ?? null,
                    'dispatched_by' => auth()->id(),
                    'dispatched_at' => now(),
                ]);
                foreach ($items as $item) {
                    DeliveryItem::create($item + ['delivery_id' => $delivery->delivery_id]);
                }
                if ($error = $this->commissary->take($items, $delivery->delivery_id, auth()->id())) {
                    throw new \RuntimeException($error);   // undoes the delivery too
                }
            });
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['raw_qty' => $e->getMessage()]);
        }

        return redirect('/owner/deliveries')->with('success', 'Delivery sent and taken out of the commissary stock. The branch staff will confirm what arrives.');
    }

    /** Cancel a delivery that has not been received yet. Its items go back to the commissary. */
    public function cancelDelivery($id)
    {
        $done = DB::transaction(function () use ($id) {
            $d = Delivery::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($d->status !== 'in_transit') {
                return false;
            }
            $this->commissary->giveBack($d->delivery_id, $d->items->map(fn ($it) => ['item_name' => $it->item_name, 'qty_sent' => (int) $it->qty_sent])->all());
            $d->update(['status' => 'cancelled', 'cancelled_by' => auth()->id(), 'cancelled_at' => now()]);

            return true;
        });

        return redirect('/owner/deliveries')->with($done ? 'success' : 'error',
            $done ? 'Delivery cancelled. The items were returned to the commissary stock.' : 'Only deliveries that are still on the way can be cancelled.');
    }

    // ---------------- Commissary: supplier purchases and stock ----------------

    public function commissary(DeliveryPlanner $planner)
    {
        $plans = $planner->plan();
        $branch = Branch::commissary();

        return view('owner.commissary', [
            'branch' => $branch,
            'stock' => $this->commissaryStock(),
            'purchases' => CommissaryPurchase::with('user')->orderByDesc('purchase_date')->orderByDesc('purchase_id')->limit(30)->get(),
            'marinations' => Marination::with('user')->orderByDesc('recorded_at')->limit(10)->get(),
            'adjustments' => StockAdjustment::with('user')->where('branch_id', $branch?->branch_id ?? 0)->orderByDesc('adjusted_at')->limit(10)->get(),
            'need' => $planner->commissaryNeed($plans),
            'spent30' => (float) CommissaryPurchase::where('purchase_date', '>=', Carbon::today()->subDays(29)->toDateString())->sum('total_cost'),
            'items' => $this->commissaryStock()->pluck('item_name')
                ->merge(DB::table('inventory')->distinct()->pluck('item_name'))
                ->push(InventoryService::RAW_CHICKEN)->push(InventoryService::MARINADE)
                ->reject(fn ($n) => $n === InventoryService::MARINATED_CHICKEN)->unique()->sort()->values(),
        ]);
    }

    public function storePurchase(Request $r)
    {
        $data = $r->validate([
            'purchase_date' => 'required|date|before_or_equal:today',
            'supplier' => 'nullable|string|max:100',
            'item_name' => ['required', 'string', 'max:100', Rule::notIn([InventoryService::MARINATED_CHICKEN])],
            'qty' => 'required|integer|min:1|max:100000',
            'unit_cost' => 'required|numeric|min:0|max:100000',
            'notes' => 'nullable|string|max:255',
        ], ['item_name.not_in' => 'Marinated Chicken is made at the commissary: record Fresh Chicken and Marinade, then marinate.']);
        $p = $this->commissary->purchase($data, auth()->id());

        return redirect('/owner/commissary')->with('success', "Recorded {$p->qty} {$p->item_name} for ₱" . number_format($p->total_cost, 2) . '. Added to the commissary stock.');
    }

    /** Correct a commissary item after a count, and/or set its reorder level. $id = inventory_id of the commissary's row. */
    public function adjustCommissary(Request $r, $id)
    {
        $row = Inventory::where('branch_id', Branch::commissaryId())->findOrFail($id);
        $data = $r->validate([
            'counted' => 'nullable|integer|min:0|max:100000',
            'reorder_level' => 'required|integer|min:0|max:100000',
            'reason' => 'nullable|required_with:counted|string|max:255',
        ]);

        $msg = [];
        if ((int) $row->reorder_level !== (int) $data['reorder_level']) {
            $row->update(['reorder_level' => $data['reorder_level']]);
            $msg[] = "reorder level set to {$data['reorder_level']}";
        }
        if (isset($data['counted']) && (int) $data['counted'] !== (int) $row->stock_qty) {
            $old = $row->stock_qty;
            $this->stock->setCount((int) $row->branch_id, $row->item_name, (int) $data['counted'], $data['reason'], auth()->id());
            $msg[] = "stock corrected from {$old} to {$data['counted']}";
        }

        return redirect('/owner/commissary')->with('success', $msg ? "{$row->item_name}: " . implode(', ', $msg) . '.' : 'Nothing changed.');
    }

    /** The commissary's stock = the commissary branch's inventory. */
    private function commissaryStock()
    {
        return Inventory::where('branch_id', Branch::commissaryId() ?? 0)->orderBy('item_name')->get();
    }
}
