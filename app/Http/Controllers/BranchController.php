<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\CashReport;
use App\Models\Delivery;
use App\Models\EodReport;
use App\Models\Inventory;
use App\Models\InventoryLog;
use App\Models\InventoryRequest;
use App\Models\Marination;
use App\Models\Product;
use App\Models\Production;
use App\Models\Sale;
use App\Models\StockAdjustment;
use App\Services\CommissaryService;
use App\Services\DeliveryPlanner;
use App\Services\InventoryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

class BranchController extends Controller
{
    /** Starter items that always appear in the staff dropdown. */
    private const ITEMS = [
        'Pouch',
        'Marinade',
        'Fresh Chicken',
        'Marinated Chicken',
        'Large Plastic',
    ];

    /** Suggested marinade units per this many chickens (shown as a hint when marinating; staff can change it). */
    private const MARINADE_PER_CHICKENS = 9;

    /** How far back the owner may enter or correct an end-of-day / cash report. Staff: today and yesterday. */
    private const OWNER_BACKDATE_DAYS = 60;

    public function __construct(private InventoryService $stock)
    {
    }

    /** Landing page: today's numbers and one card per branch (staff see only their own). */
    public function dashboard(DeliveryPlanner $planner)
    {
        $user = auth()->user();
        $today = Carbon::today();

        // Staff without a branch see nothing until the owner assigns one
        $branches = Branch::orderBy('branch_id')
            ->when(!$user->isOwner(), fn ($q) => $q->where('branch_id', $user->branch_id ?? 0))
            ->get();

        $produced = Production::whereDate('production_date', $today)
            ->selectRaw('branch_id, SUM(actual_quantity) AS qty')->groupBy('branch_id')->pluck('qty', 'branch_id');
        $eods = EodReport::whereDate('report_date', $today)->get()->keyBy('branch_id');

        $cards = $branches->map(function ($b) use ($planner, $today, $produced, $eods) {
            $plan = $planner->planBranch($b, $today);
            $eod = $eods->get($b->branch_id);

            $status = $plan['is_commissary']
                ? match (true) {
                    $plan['level'] === 'danger' && $plan['runs_out'] !== null
                        => __('Commissary chicken runs out :date. Buy more.', ['date' => $this->day($plan['runs_out'])]),
                    !$plan['schedule'] => __('No supplier delivery days set'),
                    $plan['recommended'] > 0 => __('Buy about :n fresh chickens for :date', ['n' => $plan['recommended'], 'date' => $this->day($plan['next'])]),
                    default => __('Enough chicken until the supplier delivers :date', ['date' => $this->day($plan['next'])]),
                }
                : match (true) {
                    $plan['level'] === 'danger' && $plan['runs_out'] !== null
                        => __('Marinated chicken runs out :date', ['date' => $this->day($plan['runs_out'])]),
                    !$plan['schedule'] => __('No marinated chicken delivery schedule'),
                    $plan['level'] === 'warning' => __('Marinated chicken will be low before the delivery'),
                    default => __('Marinated chicken is enough until :date', ['date' => $this->day($plan['next'])]),
                };

            return [
                'id' => $b->branch_id,
                'name' => $b->branch_name,
                'photo' => $b->photo,
                'about' => $b->description,
                'produced' => (int) ($produced[$b->branch_id] ?? 0),
                'sold' => $eod ? $eod->chickensSold() : null,
                'raw' => $plan['on_hand'],
                'is_commissary' => $plan['is_commissary'],
                'level' => $plan['level'],
                'status' => $status,
                'next' => $plan['next'],
            ];
        });

        $hour = now()->hour;

        return view('index', [
            'greeting' => $hour < 12 ? 'Magandang umaga' : ($hour < 18 ? 'Magandang hapon' : 'Magandang gabi'),
            'user' => $user,
            'cards' => $cards,
            'grilled' => $cards->sum('produced'),
            'sales' => (float) EodReport::whereDate('report_date', $today)
                ->whereIn('branch_id', $branches->pluck('branch_id'))->sum('expected_sales'),
            'eod_done' => $eods->whereIn('branch_id', $branches->pluck('branch_id'))->count(),
            'pending' => $user->isOwner() ? InventoryRequest::where('status', 'pending')->count() : null,
            'incoming' => Delivery::where('status', 'in_transit')->whereIn('branch_id', $branches->pluck('branch_id'))->count(),
            'urgent' => $cards->where('level', 'danger')->count(),
        ]);
    }

    /** Production, inventory, deliveries and end-of-day page for one branch. */
    public function show(Request $r, $id, DeliveryPlanner $planner)
    {
        $branch = Branch::findOrFail($id);
        $this->authorizeBranch($branch->branch_id);
        $isOwner = auth()->user()->isOwner();
        $today = Carbon::today();

        // End-of-day form date: today by default; staff may also pick yesterday, the owner up to 60 days back
        $reportDate = $this->allowedDate($r->query('date')) ?? $today->toDateString();

        // Inventory Records: current stock rows (green) + used-stock log rows (red) + owner corrections, newest first
        $activity = $branch->inventory()->get()
            ->map(fn ($row) => [
                'date' => (string) $row->update_date, 'item' => $row->item_name, 'qty' => $row->stock_qty,
                'kind' => 'stock', 'by' => null, 'reason' => null,
            ])
            ->concat(
                InventoryLog::with('user')->where('branch_id', $id)->orderByDesc('log_date')->orderByDesc('log_id')->limit(60)->get()
                    ->map(fn ($l) => [
                        'date' => (string) $l->log_date, 'item' => $l->item_name, 'qty' => $l->qty_used,
                        'kind' => 'used', 'by' => $l->user?->name, 'reason' => $l->reason,
                    ])
            )
            ->concat(
                StockAdjustment::with('user')->where('branch_id', $id)->orderByDesc('adjusted_at')->limit(20)->get()
                    ->map(fn ($a) => [
                        'date' => $a->adjusted_at->toDateString(), 'item' => $a->item_name, 'qty' => "{$a->old_qty} → {$a->new_qty}",
                        'kind' => 'count', 'by' => $a->user?->name, 'reason' => $a->reason,
                    ])
            )
            ->sortByDesc('date')
            ->values();

        $eodForDate = EodReport::where('branch_id', $id)->whereDate('report_date', $reportDate)->first();
        $cashForDate = CashReport::where('branch_id', $id)->whereDate('report_date', $reportDate)->first();
        $producedOnDate = $this->producedOn((int) $id, $reportDate);
        $carriedIn = $this->carriedInto((int) $id, $reportDate);

        $cashByDate = CashReport::where('branch_id', $id)->where('report_date', '>=', $today->copy()->subDays(14)->toDateString())
            ->get()->keyBy(fn ($c) => $c->report_date->toDateString());

        return view('branch', [
            'inventoryItems' => $this->addableItems($branch),
            'branch_id' => $branch->branch_id,
            'branch' => $branch,
            'production_records' => $branch->production()->with('recorder')
                ->where('production_date', '>=', $today->copy()->subDays(60)->toDateString())
                ->orderBy('production_date')->orderBy('production_id')->get(),
            'inventory_records' => $branch->inventory()->orderBy('item_name')->get(),
            'inventory_activity' => $activity,
            'use_reasons' => InventoryLog::REASONS,
            'requests' => InventoryRequest::with('requester', 'reviewer')->where('branch_id', $id)
                ->orderByDesc('requested_at')->limit(10)->get(),
            'incoming' => Delivery::with('items')->where('branch_id', $id)->where('status', 'in_transit')
                ->orderBy('delivery_date')->get(),
            'received' => Delivery::with('items', 'receiver')->where('branch_id', $id)->where('status', 'received')
                ->orderByDesc('received_at')->limit(5)->get(),
            'plan' => $planner->planBranch($branch, $today),
            'prices' => Product::prices(),
            'report_date' => Carbon::parse($reportDate),
            'date_choices' => $this->dateChoices(),
            'eod_today' => $eodForDate,
            'cash_today' => $cashForDate,
            'produced_today' => $producedOnDate,
            'carried_in' => $carriedIn,
            'today_done' => EodReport::where('branch_id', $id)->whereDate('report_date', $today)->exists()
                && CashReport::where('branch_id', $id)->whereDate('report_date', $today)->exists(),
            'today_eod_only' => EodReport::where('branch_id', $id)->whereDate('report_date', $today)->exists(),
            'eod_history' => EodReport::where('branch_id', $id)->orderByDesc('report_date')->limit(7)->get()
                ->map(function ($e) use ($id, $cashByDate) {
                    $cash = $cashByDate->get($e->report_date->toDateString())
                        ?? CashReport::where('branch_id', $id)->whereDate('report_date', $e->report_date)->first();
                    $made = $this->producedOn((int) $id, $e->report_date->toDateString());

                    return [
                        'date' => $e->report_date->translatedFormat('D M d'),
                        'whole' => $e->whole_sold,
                        'half' => $e->half_sold,
                        'wasted' => $e->wasted,
                        'leftover' => $e->leftover($made),
                        'expected' => $e->expected_sales,
                        'collected' => $cash?->collected(),
                        'discounts' => $cash?->discounts,
                        'variance' => CashReport::variance($e, $cash),
                    ];
                }),
            'is_owner' => $isOwner,
            'marinations' => $branch->is_commissary
                ? Marination::with('user')->where('branch_id', $id)->orderByDesc('recorded_at')->limit(8)->get() : collect(),
            'marinade_per' => self::MARINADE_PER_CHICKENS,
        ]);
    }

    /** Record production. Uses up the same number of raw chickens if the branch tracks them. */
    public function addProduction(Request $r)
    {
        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'chicken_qty' => 'required|integer|min:1|max:5000',
            'planned_quantity' => 'nullable|integer|min:0|max:5000',
        ]);
        $this->authorizeBranch($data['branch_id']);
        $qty = (int) $data['chicken_qty'];
        $branchId = (int) $data['branch_id'];

        $tracksRaw = Inventory::where('branch_id', $branchId)->where('item_name', InventoryService::MARINATED_CHICKEN)->exists();

        try {
            DB::transaction(function () use ($data, $qty, $branchId, $tracksRaw) {
                $production = Production::create([
                    'branch_id' => $branchId,
                    'production_date' => now()->toDateString(),
                    'product' => 'Litson Manok',
                    'planned_quantity' => $data['planned_quantity'] ?? $qty,
                    'actual_quantity' => $qty,
                    'recorded_by' => auth()->id(),
                    'recorded_at' => now(),
                    'raw_used' => $tracksRaw ? $qty : 0,
                ]);

                if ($tracksRaw) {
                    [$status, $value] = $this->stock->use($branchId, InventoryService::MARINATED_CHICKEN, $qty, auth()->id(), 'Production', $production->production_id);
                    if ($status === 'insufficient') {
                        throw new RuntimeException(__('Only :n marinated chicken(s) in stock.', ['n' => $value]) . ' '
                            . (Branch::find($branchId)?->is_commissary
                                ? __('Marinate more first.')
                                : __('Receive the delivery first, or ask the owner to correct the stock count.')));
                    }
                }
            });
        } catch (RuntimeException $e) {
            return redirect("/branch/{$branchId}#production")->withInput()->withErrors(['chicken_qty' => $e->getMessage()]);
        }

        $note = $tracksRaw ? ' ' . __(':n marinated chicken(s) deducted from stock.', ['n' => $qty]) : '';

        return $this->toBranch($branchId, __('Production saved.') . $note, 'production');
    }

    /** Owner: remove a wrong production entry. The raw chicken it used goes back to stock. */
    public function deleteProduction($productionId)
    {
        abort_unless(auth()->user()->isOwner(), 403, 'Only the owner can remove a production entry.');
        $p = Production::findOrFail($productionId);

        // Do not leave an end-of-day count that sold more chickens than were grilled
        $date = Carbon::parse($p->production_date)->toDateString();
        $eod = EodReport::where('branch_id', $p->branch_id)->whereDate('report_date', $date)->first();
        if ($eod) {
            $after = $this->producedOn($p->branch_id, $date) - (int) $p->actual_quantity + (float) $eod->carried_in;
            if ($eod->chickensSold() + (float) $eod->wasted > $after + 0.001) {
                return redirect("/branch/{$p->branch_id}?date={$date}#eod")->withErrors([
                    'chicken_qty' => "The end-of-day count for {$date} says " . ($eod->chickensSold() + (float) $eod->wasted)
                        . " chickens were sold or thrown away. Without this production entry only {$after} would be available. "
                        . 'Correct the end-of-day count first, then remove the entry.',
                ]);
            }
        }

        DB::transaction(function () use ($p) {
            if ($p->raw_used > 0) {
                $this->stock->add($p->branch_id, InventoryService::MARINATED_CHICKEN, (int) $p->raw_used);
            }
            $p->delete(); // its inventory_log row is removed with it (cascade)
        });

        $back = $p->raw_used > 0 ? " {$p->raw_used} marinated chicken(s) returned to stock." : '';

        return $this->toBranch($p->branch_id, "Production entry of {$p->actual_quantity} on {$p->production_date} removed.{$back}", 'production');
    }

    /**
     * Add stock to an item.
     * Owner: can type any item name (creates new items); stock is added right away.
     * Staff: picks an existing item; the entry waits for the owner to verify it.
     */
    public function addInventory(Request $r)
    {
        $isOwner = auth()->user()->isOwner();

        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'item_name' => $isOwner
                ? ['required', 'string', 'max:100']
                : ['required', Rule::in($this->addableItems(Branch::find((int) $r->input('branch_id'))))],
            'stock_qty' => 'required|integer|min:1|max:100000',
            'note' => 'nullable|string|max:255',
        ]);
        $this->authorizeBranch($data['branch_id']);

        // Clean the name so "fresh chicken" and "Fresh Chicken" are the same item
        $item = InventoryService::normalize($data['item_name']);

        if (!$isOwner) {
            InventoryRequest::create([
                'branch_id' => $data['branch_id'],
                'item_name' => $item,
                'qty' => $data['stock_qty'],
                'note' => $data['note'] ?? null,
                'status' => 'pending',
                'requested_by' => auth()->id(),
                'requested_at' => now(),
            ]);

            return $this->toBranch($data['branch_id'], __('Sent :n :item to the owner for verification. Stock updates once it is approved.', ['n' => $data['stock_qty'], 'item' => $item]), 'inventory');
        }

        DB::transaction(function () use ($data, $item) {
            $this->stock->add((int) $data['branch_id'], $item, (int) $data['stock_qty']);

            // Keep an audit trail of owner entries too, already approved
            InventoryRequest::create([
                'branch_id' => $data['branch_id'],
                'item_name' => $item,
                'qty' => $data['stock_qty'],
                'note' => $data['note'] ?? 'Added by owner',
                'status' => 'approved',
                'requested_by' => auth()->id(),
                'requested_at' => now(),
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]);
        });

        return $this->toBranch($data['branch_id'], __('Added :n to :item.', ['n' => $data['stock_qty'], 'item' => $item]), 'inventory');
    }

    /** Use stock: needs a reason, records who did it; refuses unknown items and quantities above what is available. */
    public function useInventory(Request $r)
    {
        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'item_name' => 'required|string|max:100',
            'qty_used' => 'required|integer|min:1|max:100000',
            'reason' => ['required', Rule::in(InventoryLog::REASONS)],
        ]);
        $this->authorizeBranch($data['branch_id']);
        $item = InventoryService::normalize($data['item_name']);

        if ($data['reason'] === 'Used in cooking' && in_array($item, [InventoryService::MARINATED_CHICKEN, InventoryService::RAW_CHICKEN, InventoryService::MARINADE], true)) {
            $how = $item === InventoryService::MARINATED_CHICKEN
                ? __('Marinated chicken that is grilled is taken out when you record production.')
                : __('Fresh chicken and marinade are taken out when you record a marinated batch.');

            return redirect("/branch/{$data['branch_id']}#inventory")->withInput()
                ->withErrors(['item_name' => $how . ' ' . __('Use this only for spoiled or damaged stock.')]);
        }

        [$status, $value] = $this->stock->use((int) $data['branch_id'], $item, (int) $data['qty_used'], auth()->id(), $data['reason']);

        $back = "/branch/{$data['branch_id']}#inventory";

        if ($status === 'missing') {
            return redirect($back)->withInput()
                ->withErrors(['item_name' => __('":item" does not exist in this branch.', ['item' => $item])]);
        }
        if ($status === 'insufficient') {
            return redirect($back)->withInput()
                ->withErrors(['qty_used' => __('Not enough stock: only :n of :item available.', ['n' => $value, 'item' => $item])]);
        }

        return $this->toBranch($data['branch_id'], __('Used :n of :item (:reason). Remaining: :left.', ['n' => $data['qty_used'], 'item' => $item, 'reason' => __($data['reason']), 'left' => $value]), 'inventory');
    }

    /** Commissary (Calauan) staff or owner: Fresh Chicken + Marinade -> Marinated Chicken. */
    public function marinate(Request $r, CommissaryService $commissary)
    {
        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'chickens' => 'required|integer|min:1|max:5000',
            'marinade_used' => 'required|integer|min:0|max:5000',
        ]);
        $this->authorizeBranch($data['branch_id']);
        $branch = Branch::findOrFail($data['branch_id']);
        abort_unless($branch->is_commissary, 403, __('Marinating is done at the commissary.'));

        if ($error = $commissary->marinate((int) $data['chickens'], (int) $data['marinade_used'], auth()->id())) {
            return redirect("/branch/{$branch->branch_id}#production")->withInput()->withErrors(['chickens' => $error]);
        }

        return $this->toBranch($branch->branch_id, __('Marinated :n chicken(s) using :m marinade. They are now in stock as Marinated Chicken, ready to grill or send.', ['n' => $data['chickens'], 'm' => $data['marinade_used']]), 'production');
    }

    /** Owner: set the stock to what was physically counted, and/or change the reorder level. */
    public function adjustStock(Request $r)
    {
        abort_unless(auth()->user()->isOwner(), 403, 'Only the owner can correct stock.');
        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'item_name' => 'required|string|max:100',
            'counted' => 'nullable|integer|min:0|max:100000',
            'reorder_level' => 'required|integer|min:0|max:100000',
            'reason' => 'nullable|required_with:counted|string|max:255',
        ]);
        $item = InventoryService::normalize($data['item_name']);
        $row = Inventory::where('branch_id', $data['branch_id'])->where('item_name', $item)->firstOrFail();

        $msg = [];
        if ((int) $row->reorder_level !== (int) $data['reorder_level']) {
            $row->update(['reorder_level' => $data['reorder_level']]);
            $msg[] = "reorder level set to {$data['reorder_level']}";
        }
        if (isset($data['counted']) && (int) $data['counted'] !== (int) $row->stock_qty) {
            $old = $row->stock_qty;
            $this->stock->setCount((int) $data['branch_id'], $item, (int) $data['counted'], $data['reason'], auth()->id());
            $msg[] = "stock corrected from {$old} to {$data['counted']}";
        }

        return $this->toBranch($data['branch_id'], $msg ? "{$item}: " . implode(', ', $msg) . '.' : 'Nothing changed.', 'inventory');
    }

    /** Staff confirm what actually arrived from the commissary. Stock is added right away. */
    public function receiveDelivery(Request $r, $deliveryId)
    {
        $delivery = Delivery::with('items')->findOrFail($deliveryId);
        $this->authorizeBranch($delivery->branch_id);

        if ($delivery->status !== 'in_transit') {
            return $this->toBranch($delivery->branch_id, __('This delivery was already received or was cancelled.'), 'deliveries');
        }

        $data = $r->validate([
            'received' => 'required|array',
            'received.*' => 'required|integer|min:0|max:100000',
        ]);

        // Stock may only go up by what the commissary actually sent
        foreach ($delivery->items as $item) {
            $got = (int) ($data['received'][$item->delivery_item_id] ?? $item->qty_sent);
            if ($got > (int) $item->qty_sent) {
                return redirect("/branch/{$delivery->branch_id}#deliveries")->withInput()->withErrors([
                    'received' => __(':item: you entered :got, but only :sent were sent. If more really arrived, enter what was sent and tell the owner so the commissary count can be corrected.', ['item' => $item->item_name, 'got' => $got, 'sent' => $item->qty_sent]),
                ]);
            }
        }

        $short = [];
        DB::transaction(function () use ($delivery, $data, &$short) {
            $locked = Delivery::whereKey($delivery->delivery_id)->lockForUpdate()->first();
            if ($locked->status !== 'in_transit') {
                return;
            }

            foreach ($delivery->items as $item) {
                $got = (int) ($data['received'][$item->delivery_item_id] ?? $item->qty_sent);
                $item->update(['qty_received' => $got]);
                if ($got > 0) {
                    $this->stock->add($delivery->branch_id, $item->item_name, $got);
                }
                if ($got !== (int) $item->qty_sent) {
                    $short[] = __(':item: sent :sent, received :got', ['item' => $item->item_name, 'sent' => $item->qty_sent, 'got' => $got]);
                }
            }

            $locked->update(['status' => 'received', 'received_by' => auth()->id(), 'received_at' => now()]);
        });

        $msg = __('Delivery received and added to stock.');
        if ($short) {
            $msg .= ' ' . __('Difference reported to the owner (:list).', ['list' => implode('; ', $short)]);
        }

        return $this->toBranch($delivery->branch_id, $msg, 'deliveries');
    }

    /**
     * End of day: whole and half chickens sold, plus unsold chickens thrown away.
     * Re-submitting replaces that day's report. Sold + thrown away cannot be more than
     * the chickens grilled that day plus the leftover carried over from the day before.
     */
    public function submitEod(Request $r)
    {
        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'report_date' => 'nullable|date',
            'whole_sold' => 'required|integer|min:0|max:10000',
            'half_sold' => 'required|integer|min:0|max:10000',
            'wasted' => 'nullable|numeric|min:0|max:10000|multiple_of:0.5',
        ]);
        $this->authorizeBranch($data['branch_id']);
        $branchId = (int) $data['branch_id'];

        $date = $this->allowedDate($data['report_date'] ?? null, true);
        if ($date === null) {
            return $this->dateRefused($branchId);
        }

        $wasted = (float) ($data['wasted'] ?? 0);
        $produced = $this->producedOn($branchId, $date);
        $carriedIn = $this->carriedInto($branchId, $date);
        $available = $produced + $carriedIn;
        $sold = $data['whole_sold'] + $data['half_sold'] * 0.5;

        if ($sold + $wasted > $available + 0.001) {
            return redirect("/branch/{$branchId}?date={$date}#eod")->withInput()->withErrors([
                'whole_sold' => __('Sold (:sold) + thrown away (:wasted) is more than the :available chicken(s) available on this day (:produced grilled + :carried left over from the day before). Record the production first, or check the count.', ['sold' => $sold, 'wasted' => $wasted, 'available' => $available, 'produced' => $produced, 'carried' => $carriedIn]),
            ]);
        }

        // Prices: keep the price saved on an existing report (corrections), otherwise today's price
        $existing = EodReport::where('branch_id', $branchId)->whereDate('report_date', $date)->first();
        $prices = $existing
            ? ['whole' => (float) $existing->whole_price, 'half' => (float) $existing->half_price]
            : Product::prices();
        $names = Product::pluck('product_name', 'code');
        $expected = $data['whole_sold'] * $prices['whole'] + $data['half_sold'] * $prices['half'];

        DB::transaction(function () use ($data, $prices, $names, $date, $expected, $wasted, $carriedIn, $branchId) {
            $eod = EodReport::updateOrCreate(
                ['branch_id' => $branchId, 'report_date' => $date],
                [
                    'whole_sold' => $data['whole_sold'],
                    'half_sold' => $data['half_sold'],
                    'wasted' => $wasted,
                    'carried_in' => $carriedIn,
                    'whole_price' => $prices['whole'],
                    'half_price' => $prices['half'],
                    'expected_sales' => $expected,
                    'submitted_by' => auth()->id(),
                    'submitted_at' => now(),
                ]
            );

            // Sales rows feed revenue and sell-through on the summary page
            Sale::where('eod_id', $eod->eod_id)->delete();
            foreach (['whole', 'half'] as $code) {
                $qty = (int) $data["{$code}_sold"];
                if ($qty > 0) {
                    Sale::create([
                        'branch_id' => $branchId,
                        'sale_date' => $date,
                        'product' => $names[$code] ?? ucfirst($code),
                        'quantity' => $qty,
                        'total_amount' => $qty * $prices[$code],
                        'eod_id' => $eod->eod_id,
                    ]);
                }
            }

            // A corrected day changes what the next day starts with
            $next = Carbon::parse($date)->addDay()->toDateString();
            EodReport::where('branch_id', $branchId)->whereDate('report_date', $next)
                ->update(['carried_in' => $eod->leftover($this->producedOn($branchId, $date))]);
        });

        $amount = '₱' . number_format($expected, 2);
        $msg = $date === today()->toDateString()
            ? __('End-of-day count saved. Expected sales: :amount.', ['amount' => $amount])
            : __('End-of-day count saved for :date. Expected sales: :amount.', ['date' => Carbon::parse($date)->translatedFormat('D, M d'), 'amount' => $amount]);

        return $this->toBranch($branchId, $msg, 'eod', $date);
    }

    /** Cash count: drawer cash, change fund, cash paid out, GCash/Maya, and discounts given. */
    public function submitCash(Request $r)
    {
        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'report_date' => 'nullable|date',
            'cash_on_hand' => 'required|numeric|min:0|max:10000000',
            'opening_cash' => 'nullable|numeric|min:0|max:10000000',
            'expenses' => 'nullable|numeric|min:0|max:10000000',
            'ewallet_sales' => 'nullable|numeric|min:0|max:10000000',
            'discounts' => 'nullable|numeric|min:0|max:10000000',
            'notes' => 'nullable|string|max:255',
        ]);
        $this->authorizeBranch($data['branch_id']);
        $branchId = (int) $data['branch_id'];

        $date = $this->allowedDate($data['report_date'] ?? null, true);
        if ($date === null) {
            return $this->dateRefused($branchId);
        }

        $cash = CashReport::updateOrCreate(
            ['branch_id' => $branchId, 'report_date' => $date],
            [
                'cash_on_hand' => $data['cash_on_hand'],
                'opening_cash' => $data['opening_cash'] ?? 0,
                'expenses' => $data['expenses'] ?? 0,
                'ewallet_sales' => $data['ewallet_sales'] ?? 0,
                'discounts' => $data['discounts'] ?? 0,
                'notes' => $data['notes'] ?? null,
                'submitted_by' => auth()->id(),
                'submitted_at' => now(),
            ]
        );

        $msg = __('Cash count saved.');
        $eod = EodReport::where('branch_id', $branchId)->whereDate('report_date', $date)->first();
        $diff = CashReport::variance($eod, $cash);
        if ($diff !== null) {
            $msg .= ' ' . (abs($diff) < 0.01 ? __('Cash matches the sales count.')
                : ($diff < 0 ? __('Short by :amount compared with the sales count.', ['amount' => '₱' . number_format(-$diff, 2)])
                             : __('Over by :amount compared with the sales count.', ['amount' => '₱' . number_format($diff, 2)])));
        }

        return $this->toBranch($branchId, $msg, 'eod', $date);
    }

    // ---------------------------------------------------------------- helpers

    /** Redirect to a branch page with a success message. */
    /** "today" or a short date, in the screen's language. */
    private function day(Carbon $d): string
    {
        return $d->isToday() ? __('today') : $d->translatedFormat('D, M j');
    }

    private function toBranch(int|string $branchId, string $message, string $tab = '', ?string $date = null)
    {
        $query = ($date && $date !== today()->toDateString()) ? "?date={$date}" : '';

        return redirect("/branch/{$branchId}{$query}" . ($tab ? "#{$tab}" : ''))->with('success', $message);
    }

    /** Staff assigned to a branch can only work on that branch. */
    private function authorizeBranch(int|string $branchId): void
    {
        abort_unless(auth()->user()->canAccessBranch((int) $branchId), 403, __('You can only open the branch the owner assigned to you.'));
    }

    /** Starter items + every item name already saved (including ones the owner added). */
    private function itemNames(): array
    {
        $saved = Inventory::query()->distinct()->pluck('item_name')->all();

        $items = array_unique(array_merge(self::ITEMS, $saved));
        sort($items);

        return $items;
    }

    /**
     * Items a person may add by hand at a branch (staff entries still wait for the owner).
     *   Owner: anything.
     *   Commissary (Calauan) staff: everything except Marinated Chicken (that comes from marinating).
     *   Other branches' staff: no Fresh Chicken, Marinade or Marinated Chicken (those come only by delivery).
     */
    private function addableItems(?Branch $branch): array
    {
        if (auth()->user()->isOwner()) {
            return $this->itemNames();
        }
        $blocked = $branch?->is_commissary
            ? [InventoryService::MARINATED_CHICKEN]
            : [InventoryService::RAW_CHICKEN, InventoryService::MARINADE, InventoryService::MARINATED_CHICKEN];

        return array_values(array_diff($this->itemNames(), $blocked));
    }

    private function producedOn(int $branchId, string $date): int
    {
        return (int) Production::where('branch_id', $branchId)->whereDate('production_date', $date)->sum('actual_quantity');
    }

    /** Chickens left over at the end of the day before $date (0 if that day has no end-of-day report). */
    private function carriedInto(int $branchId, string $date): float
    {
        $prev = Carbon::parse($date)->subDay()->toDateString();
        $eod = EodReport::where('branch_id', $branchId)->whereDate('report_date', $prev)->first();

        return $eod ? $eod->leftover($this->producedOn($branchId, $prev)) : 0.0;
    }

    /**
     * The date a report may be entered for. Staff: today or yesterday. Owner: up to 60 days back.
     * Returns null if the date is not allowed (or $strict and the input is not a valid date).
     */
    private function allowedDate(?string $input, bool $strict = false): ?string
    {
        $today = Carbon::today();
        if ($input === null || $input === '') {
            return $today->toDateString();
        }
        try {
            $d = Carbon::parse($input)->startOfDay();
        } catch (\Throwable) {
            return $strict ? null : $today->toDateString();
        }
        $oldest = $today->copy()->subDays(auth()->user()->isOwner() ? self::OWNER_BACKDATE_DAYS : 1);

        if ($d->gt($today) || $d->lt($oldest)) {
            return $strict ? null : $today->toDateString();
        }

        return $d->toDateString();
    }

    /** Dates offered in the end-of-day date picker. */
    private function dateChoices(): array
    {
        $days = auth()->user()->isOwner() ? self::OWNER_BACKDATE_DAYS : 1;

        return ['min' => Carbon::today()->subDays($days)->toDateString(), 'max' => Carbon::today()->toDateString()];
    }

    private function dateRefused(int $branchId)
    {
        $msg = auth()->user()->isOwner()
            ? 'You can enter reports for today or up to ' . self::OWNER_BACKDATE_DAYS . ' days back.'
            : __('Staff can enter reports for today or yesterday only. Ask the owner for older days.');

        return redirect("/branch/{$branchId}#eod")->withErrors(['report_date' => $msg]);
    }
}
