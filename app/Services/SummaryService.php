<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CashReport;
use App\Models\EodReport;
use App\Models\Inventory;
use App\Models\InventoryLog;
use App\Models\InventoryRequest;
use App\Models\Production;
use App\Models\Sale;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Business-intelligence calculations for the summary dashboard.
 * Keeps SummaryController thin: it reads the request and returns the view.
 *
 *   Descriptive  : production, sales, cash, profit for the chosen period
 *   Diagnostic   : anomalies, inventory health per branch, cash differences, missing reports, losses
 *   Predictive   : Holt-Winters production forecast, stock-out dates, chicken demand per branch and for the commissary
 *   Prescriptive : recommended actions, delivery and purchase quantities, reorder suggestions
 */
class SummaryService
{
    public const PERIODS = [7 => 'Last 7 days', 30 => 'Last 30 days', 60 => 'Last 60 days', 90 => 'Last 90 days', 0 => 'All time'];

    private const FORECAST_DAYS = 7;
    private const HISTORY_DAYS = 60;      // the forecast learns from the last 60 days
    private const ANOMALY_Z = 2;          // |z-score| above this = anomaly
    private const DEFAULT_REORDER = 10;
    private const COVER_DAYS_TARGET = 14; // suggested orders cover 14 days
    private const CASH_TOLERANCE = 50;    // pesos; smaller differences are treated as rounding

    public function __construct(private Forecaster $forecaster, private DeliveryPlanner $planner)
    {
    }

    /**
     * Everything summary.blade.php needs, for one branch or all (null).
     * $days = length of the reporting period (0 = all time).
     */
    public function build(?int $branchId, int $days = 30): array
    {
        $names = Branch::orderBy('branch_id')->pluck('branch_name', 'branch_id')->all();
        $from = $days > 0 ? Carbon::today()->subDays($days - 1)->toDateString() : null;

        $production = $this->production($branchId, $from);
        $inventory = $this->inventory($names);
        $invCompare = $this->inventoryComparison($inventory['rows'], $names);
        $eod = $this->endOfDay($branchId, $names, $from);
        $comparison = $this->comparison($names, $from);
        $missing = $this->missingReports($branchId, $names);

        $allPlans = $this->planner->plan();
        $commissary = $this->planner->commissaryNeed($allPlans);
        $plans = $branchId ? array_filter($allPlans, fn ($p) => $p['id'] === $branchId) : $allPlans;

        $myRows = $branchId
            ? array_values(array_filter($inventory['rows'], fn ($r) => $r['branch_id'] === $branchId))
            : $inventory['rows'];

        $mine = $branchId ? array_values(array_filter($comparison, fn ($c) => $c['id'] === $branchId)) : $comparison;

        $kpi = $production['kpi'];
        $kpi['revenue'] = round(array_sum(array_column($mine, 'revenue')), 2);
        $kpi['profit'] = $this->sumOrNull(array_column($mine, 'profit'));
        $kpi['cash_variance'] = $eod['variance_total'];
        $kpi['pending'] = InventoryRequest::where('status', 'pending')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->count();
        $kpi['missing'] = count($missing);

        return [
            'branch_list' => collect($names)->map(fn ($n, $id) => ['id' => (int) $id, 'name' => $n])->values()->all(),
            'periods' => self::PERIODS,
            'days' => $days,
            'period_label' => self::PERIODS[$days] ?? "Last {$days} days",
            'kpi' => $kpi,
            'low_count' => count(array_filter($myRows, fn ($r) => $r['status'] !== 'OK')),
            'chart' => $production['chart'],
            'model' => $production['model'],
            'inv_chart' => $this->inventoryChart($myRows, $branchId === null),
            'inventory_rows' => $inventory['rows'],
            'inv_compare' => $invCompare,
            'comp' => $comparison,
            'has_costs' => (bool) Inventory::costs(),
            'anomalies' => $production['anomalies'],
            'eod_rows' => $eod['rows'],
            'missing' => $missing,
            'plans' => array_values($plans),
            'commissary' => $commissary,
            'recs' => $this->recommendations($myRows, $kpi, $production['anomalies'], $comparison, $plans, $eod['rows'], $missing, $commissary),
        ];
    }

    private function sumOrNull(array $vals): ?float
    {
        $vals = array_filter($vals, fn ($v) => $v !== null);

        return $vals ? round(array_sum($vals), 2) : null;
    }

    // ---------------- Production: descriptive + predictive ----------------

    private function production(?int $branchId, ?string $from): array
    {
        $chart = ['labels' => [], 'qty' => [], 'ma7' => [], 'anom' => [], 'fc_labels' => [], 'fc' => [], 'fc_lower' => [], 'fc_upper' => []];
        $kpi = ['total' => 0, 'avg' => 0, 'change' => null, 'forecast7' => 0, 'anomalies' => 0];
        $model = null;
        $anomalies = [];

        // Period totals (descriptive)
        $period = Production::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($from, fn ($q) => $q->where('production_date', '>=', $from))
            ->selectRaw('COUNT(DISTINCT production_date) AS days, COALESCE(SUM(actual_quantity), 0) AS qty')
            ->first();
        $kpi['total'] = (int) $period->qty;
        $kpi['avg'] = $period->days ? round($period->qty / $period->days, 1) : 0;

        // Last 60 days of history (chart, anomalies, forecast)
        $since = Carbon::today()->subDays(self::HISTORY_DAYS)->toDateString();
        $rows = Production::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('production_date', '>=', $since)
            ->selectRaw('production_date AS d, SUM(actual_quantity) AS qty')
            ->groupBy('production_date')
            ->orderBy('production_date')
            ->get();

        if ($rows->isEmpty()) {
            return compact('chart', 'kpi', 'anomalies', 'model');
        }

        $byDate = $rows->mapWithKeys(fn ($r) => [Carbon::parse($r->d)->toDateString() => (float) $r->qty])->all();
        $filled = Forecaster::fillGaps($byDate, $rows->first()->d, $rows->last()->d);
        $dates = $filled['dates'];
        $vals = $filled['values'];                                     // gaps estimated, for the forecast
        $actual = array_map(fn ($d) => $byDate[$d] ?? null, $dates);   // what was really recorded
        $n = count($vals);

        // Anomalies are judged only on days that were really recorded
        $recorded = array_filter($actual, fn ($v) => $v !== null);
        $flagsRecorded = $this->anomalyFlags(array_values($recorded));
        $flags = array_fill(0, $n, false);
        $k = 0;
        foreach ($actual as $i => $v) {
            if ($v !== null) {
                $flags[$i] = $flagsRecorded[$k++];
                if ($flags[$i]) {
                    $anomalies[] = ['date' => Carbon::parse($dates[$i])->format('M d'), 'qty' => (int) $v];
                }
            }
        }

        // Predictive: Holt-Winters forecast + backtest against the old moving-average method
        $fc = $this->forecaster->forecast($vals, self::FORECAST_DAYS);
        $model = [
            'method' => $fc['method'],
            'params' => $fc['params'],
            'rmse' => $fc['rmse'],
            'backtest' => $this->forecaster->backtest($vals),
            'days' => $n,
            'estimated' => $filled['filled'],
        ];

        $lastDay = Carbon::parse($dates[$n - 1]);
        $fcLabels = [];
        for ($i = 1; $i <= self::FORECAST_DAYS; $i++) {
            $fcLabels[] = $lastDay->copy()->addDays($i)->format('D M d');
        }

        $chart = [
            'labels' => array_map(fn ($d) => Carbon::parse($d)->format('D M d'), $dates),
            'qty' => array_map(fn ($v) => $v === null ? null : (int) $v, $actual),
            'ma7' => $this->movingAverage($vals),
            'anom' => $flags,
            'fc_labels' => $fcLabels,
            'fc' => $fc['forecast'],
            'fc_lower' => $fc['lower'],
            'fc_upper' => $fc['upper'],
        ];

        // Week-over-week change: the last 7 full days (today is not finished yet) vs the 7 before
        $last7 = $prev7 = 0.0;
        $today = Carbon::today();
        foreach ($byDate as $d => $q) {
            $age = (int) round(Carbon::parse($d)->diffInDays($today));
            if ($age >= 1 && $age <= 7) {
                $last7 += $q;
            } elseif ($age >= 8 && $age <= 14) {
                $prev7 += $q;
            }
        }

        $kpi['change'] = $prev7 > 0 ? round(($last7 - $prev7) / $prev7 * 100, 1) : null;
        $kpi['forecast7'] = (int) round(array_sum($fc['forecast']));
        $kpi['anomalies'] = count($anomalies);

        return compact('chart', 'kpi', 'anomalies', 'model');
    }

    private function movingAverage(array $vals, int $window = 7): array
    {
        $out = [];
        foreach ($vals as $i => $_) {
            $slice = array_slice($vals, max(0, $i - $window + 1), min($window, $i + 1));
            $out[] = round(array_sum($slice) / count($slice), 1);
        }

        return $out;
    }

    /** True for days more than ANOMALY_Z standard deviations from the mean. */
    private function anomalyFlags(array $vals): array
    {
        $n = count($vals);
        $flags = array_fill(0, $n, false);
        if ($n < 7) {
            return $flags;
        }

        $mean = array_sum($vals) / $n;
        $std = sqrt(array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $vals)) / ($n - 1));
        if ($std <= 0) {
            return $flags;
        }

        foreach ($vals as $i => $v) {
            $flags[$i] = abs(($v - $mean) / $std) > self::ANOMALY_Z;
        }

        return $flags;
    }

    // ---------------- Inventory: diagnostic + predictive ----------------

    /** Health of every item in every branch (the table filters by branch on the page). */
    private function inventory(array $names): array
    {
        $items = Inventory::orderBy('branch_id')->orderBy('item_name')->get();
        $usage = $this->dailyUsage();
        $today = Carbon::today();
        $rows = [];

        foreach ($items as $item) {
            $stock = (int) $item->stock_qty;
            $reorder = (int) ($item->reorder_level ?? self::DEFAULT_REORDER);
            $daily = $usage[$item->branch_id . '|' . $item->item_name] ?? null;
            $cover = ($daily && $daily > 0) ? round($stock / $daily, 1) : null;

            $rows[] = [
                'branch_id' => (int) $item->branch_id,
                'branch' => $names[$item->branch_id] ?? "Branch {$item->branch_id}",
                'item' => $item->item_name,
                'stock' => $stock,
                'reorder' => $reorder,
                'daily' => $daily ? round($daily, 1) : null,
                'cover' => $cover,
                'runs_out' => $cover !== null ? $today->copy()->addDays((int) floor($cover))->format('M d') : null,
                'status' => $this->stockStatus($stock, $reorder, $cover),
                'suggest' => $daily ? max(0, (int) round($daily * self::COVER_DAYS_TARGET - $stock)) : 0,
                'updated' => (string) $item->update_date,
            ];
        }

        return ['rows' => $rows];
    }

    /** Average units used per day over the last 14 days, keyed "branch|item" (uses the app's Manila date). */
    private function dailyUsage(): array
    {
        $usage = [];
        InventoryLog::query()
            ->where('log_date', '>', Carbon::today()->subDays(14)->toDateString())
            ->selectRaw('branch_id, item_name, SUM(qty_used) / 14.0 AS daily')
            ->groupBy('branch_id', 'item_name')
            ->get()
            ->each(function ($r) use (&$usage) {
                $usage[$r->branch_id . '|' . $r->item_name] = (float) $r->daily;
            });

        return $usage;
    }

    private function stockStatus(int $stock, int $reorder, ?float $cover): string
    {
        if ($stock <= $reorder || ($cover !== null && $cover <= 3)) {
            return 'Critical';
        }
        if ($cover !== null && $cover <= 7) {
            return 'Low';
        }

        return 'OK';
    }

    /** Branch-by-branch inventory health: counts, score, and an item x branch matrix. */
    private function inventoryComparison(array $rows, array $names): array
    {
        $pending = InventoryRequest::where('status', 'pending')
            ->selectRaw('branch_id, COUNT(*) AS n')->groupBy('branch_id')->pluck('n', 'branch_id')->all();

        $branches = [];
        foreach ($names as $id => $name) {
            $mine = array_filter($rows, fn ($r) => $r['branch_id'] === (int) $id);
            $count = fn ($s) => count(array_filter($mine, fn ($r) => $r['status'] === $s));
            $total = count($mine);
            $ok = $count('OK');
            $covers = array_filter(array_column($mine, 'cover'), fn ($c) => $c !== null);
            $worst = collect($mine)->sortBy(fn ($r) => [$r['status'] === 'Critical' ? 0 : ($r['status'] === 'Low' ? 1 : 2), $r['cover'] ?? 999])->first();

            $branches[] = [
                'id' => (int) $id,
                'branch' => $name,
                'items' => $total,
                'ok' => $ok,
                'low' => $count('Low'),
                'critical' => $count('Critical'),
                'score' => $total ? (int) round($ok / $total * 100) : null,
                'avg_cover' => $covers ? round(array_sum($covers) / count($covers), 1) : null,
                'worst' => $worst && $worst['status'] !== 'OK' ? $worst['item'] : null,
                'pending' => (int) ($pending[$id] ?? 0),
            ];
        }

        $items = array_values(array_unique(array_column($rows, 'item')));
        sort($items);
        $matrix = [];
        foreach ($items as $item) {
            foreach ($names as $id => $_) {
                $matrix[$item][$id] = null;
            }
        }
        foreach ($rows as $r) {
            $matrix[$r['item']][$r['branch_id']] = ['stock' => $r['stock'], 'status' => $r['status'], 'cover' => $r['cover']];
        }

        return ['branches' => $branches, 'matrix' => $matrix, 'names' => $names];
    }

    private function inventoryChart(array $rows, bool $multi): array
    {
        $colors = ['Critical' => '#C23A22', 'Low' => '#E0A526', 'OK' => '#2BA84A'];

        return [
            'labels' => array_map(fn ($x) => $multi ? "{$x['item']} ({$x['branch']})" : $x['item'], $rows),
            'stock' => array_column($rows, 'stock'),
            'reorder' => array_column($rows, 'reorder'),
            'colors' => array_map(fn ($x) => $colors[$x['status']], $rows),
        ];
    }

    // ---------------- End of day: sales + cash reconciliation ----------------

    private function endOfDay(?int $branchId, array $names, ?string $from): array
    {
        $eods = EodReport::query()
            ->when($from, fn ($q) => $q->where('report_date', '>=', $from))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get()->keyBy(fn ($e) => $e->branch_id . '|' . $e->report_date->toDateString());

        $cash = CashReport::query()
            ->when($from, fn ($q) => $q->where('report_date', '>=', $from))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get()->keyBy(fn ($c) => $c->branch_id . '|' . $c->report_date->toDateString());

        $produced = Production::query()
            ->when($from, fn ($q) => $q->where('production_date', '>=', $from))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('branch_id, production_date, SUM(actual_quantity) AS qty')
            ->groupBy('branch_id', 'production_date')->get()
            ->mapWithKeys(fn ($p) => [$p->branch_id . '|' . Carbon::parse($p->production_date)->toDateString() => (int) $p->qty]);

        $keys = $eods->keys()->merge($cash->keys())->unique()
            ->sortByDesc(fn ($k) => explode('|', $k)[1] . '|' . str_pad(explode('|', $k)[0], 4, '0', STR_PAD_LEFT));

        $rows = [];
        $total = 0.0;

        foreach ($keys as $key) {
            [$bid, $date] = explode('|', $key);
            $e = $eods->get($key);
            $c = $cash->get($key);
            $made = $produced->get($key) ?? 0;
            $variance = CashReport::variance($e, $c);
            if ($variance !== null) {
                $total += $variance;
            }

            $rows[] = [
                'date' => Carbon::parse($date)->format('D M d'),
                'iso' => $date,
                'branch_id' => (int) $bid,
                'branch' => $names[$bid] ?? "Branch $bid",
                'whole' => $e?->whole_sold,
                'half' => $e?->half_sold,
                'chickens' => $e?->chickensSold(),
                'produced' => $made,
                'carried_in' => $e?->carried_in,
                'wasted' => $e?->wasted,
                'leftover' => $e ? $e->leftover($made) : null,
                'expected' => $e?->expected_sales,
                'discounts' => $c?->discounts,
                'ewallet' => $c?->ewallet_sales,
                'cash' => $c?->cash_on_hand,
                'opening' => $c?->opening_cash,
                'expenses' => $c?->expenses,
                'variance' => $variance,
            ];
        }

        return ['rows' => $rows, 'variance_total' => round($total, 2)];
    }

    /** Days in the last week (before today) that have no end-of-day or no cash count. */
    public function missingReports(?int $branchId, array $names): array
    {
        $missing = [];
        $today = Carbon::today();
        foreach ($names as $id => $name) {
            if ($branchId && (int) $id !== $branchId) {
                continue;
            }
            $firstEod = EodReport::where('branch_id', $id)->min('report_date');
            if (!$firstEod) {
                continue; // this branch has not started end-of-day reports yet
            }
            $eodDays = EodReport::where('branch_id', $id)->where('report_date', '>=', $today->copy()->subDays(7)->toDateString())
                ->pluck('report_date')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();
            $cashDays = CashReport::where('branch_id', $id)->where('report_date', '>=', $today->copy()->subDays(7)->toDateString())
                ->pluck('report_date')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();

            for ($i = 7; $i >= 1; $i--) {
                $d = $today->copy()->subDays($i);
                if ($d->toDateString() < Carbon::parse($firstEod)->toDateString()) {
                    continue;
                }
                $noEod = !in_array($d->toDateString(), $eodDays, true);
                $noCash = !in_array($d->toDateString(), $cashDays, true);
                if ($noEod || $noCash) {
                    $missing[] = [
                        'branch_id' => (int) $id,
                        'branch' => $name,
                        'date' => $d->toDateString(),
                        'label' => $d->format('D M d'),
                        'what' => $noEod && $noCash ? 'end-of-day and cash count' : ($noEod ? 'end-of-day count' : 'cash count'),
                    ];
                }
            }
        }

        return $missing;
    }

    // ---------------- Branch comparison (performance + profit) ----------------

    private function comparison(array $names, ?string $from): array
    {
        $costs = Inventory::costs();
        $out = [];

        foreach ($names as $id => $name) {
            $id = (int) $id;
            $eods = EodReport::where('branch_id', $id)->when($from, fn ($q) => $q->where('report_date', '>=', $from))->get();
            $eodDates = $eods->map(fn ($e) => $e->report_date->toDateString())->all();

            $producedAll = (int) Production::where('branch_id', $id)
                ->when($from, fn ($q) => $q->where('production_date', '>=', $from))->sum('actual_quantity');
            // Sell-through only on days that have both production and an end-of-day count,
            // so days before EOD existed (or days with a missing report) do not pull it down.
            $producedMatched = $eodDates
                ? (int) Production::where('branch_id', $id)->whereIn('production_date', $eodDates)->sum('actual_quantity')
                : 0;
            $carried = (float) $eods->sum('carried_in');
            $sold = (float) $eods->sum(fn ($e) => $e->chickensSold());
            $wasted = (float) $eods->sum('wasted');

            $revenue = (float) Sale::where('branch_id', $id)->when($from, fn ($q) => $q->where('sale_date', '>=', $from))->sum('total_amount');
            $cash = CashReport::where('branch_id', $id)->when($from, fn ($q) => $q->where('report_date', '>=', $from))->get();
            $discounts = (float) $cash->sum('discounts');
            $expenses = (float) $cash->sum('expenses');

            // Cost of what the branch used (production + supplies + spoiled), at the commissary's average cost
            $cogs = null;
            if ($costs) {
                $cogs = 0.0;
                InventoryLog::where('branch_id', $id)->when($from, fn ($q) => $q->where('log_date', '>=', $from))
                    // marinating and sending to a branch only move stock; they are not used up
                    ->where(fn ($q) => $q->whereNull('reason')->orWhereNotIn('reason', InventoryLog::TRANSFER_REASONS))
                    ->selectRaw('item_name, SUM(qty_used) AS q')->groupBy('item_name')->get()
                    ->each(function ($r) use (&$cogs, $costs) {
                        $cogs += (float) $r->q * ($costs[$r->item_name] ?? 0);
                    });
            }
            $variance = 0.0;
            $hasVariance = false;
            foreach ($eods as $e) {
                $v = CashReport::variance($e, $cash->first(fn ($c) => $c->report_date->toDateString() === $e->report_date->toDateString()));
                if ($v !== null) {
                    $variance += $v;
                    $hasVariance = true;
                }
            }

            $available = $producedMatched + $carried;
            $out[] = [
                'branch' => $name,
                'id' => $id,
                'produced' => $producedAll,
                'sold' => round($sold, 1),
                'wasted' => round($wasted, 1),
                'revenue' => round($revenue - $discounts, 2),
                'sell_through' => ($available > 0 && $sold > 0) ? round($sold / $available * 100, 1) : null,
                'cogs' => $cogs !== null ? round($cogs, 2) : null,
                'expenses' => round($expenses, 2),
                'profit' => $cogs !== null ? round($revenue - $discounts - $cogs - $expenses, 2) : null,
                'variance' => $hasVariance ? round($variance, 2) : null,
            ];
        }

        usort($out, fn ($a, $b) => $b['revenue'] <=> $a['revenue'] ?: $b['produced'] <=> $a['produced']);

        return $out;
    }

    // ---------------- Prescriptive recommendations ----------------

    private function recommendations(array $rows, array $kpi, array $anomalies, array $comp, array $plans, array $eodRows, array $missing, array $commissary): array
    {
        $recs = [];

        foreach ($plans as $p) {
            if ($p['is_commissary']) {
                continue; // the commissary's advice is the supplier purchase below
            }
            if ($p['level'] === 'danger') {
                $recs[] = $this->rec('danger', "Marinated chicken at {$p['branch']}: {$p['advice']} About {$p['recommended']} pcs needed"
                    . ($p['runs_out'] ? ', runs out ' . $p['runs_out']->format('D M d') . '.' : '.'));
            } elseif ($p['next'] && $p['recommended'] > 0) {
                $recs[] = $this->rec('info', "Deliver about {$p['recommended']} marinated chickens to {$p['branch']} on "
                    . $p['next']->format('D M d') . ($p['time'] ? " ({$p['time']})" : '') . '.');
            } elseif (!$p['schedule']) {
                $recs[] = $this->rec('warning', "{$p['branch']} has no marinated chicken delivery schedule. Set one in Deliveries.");
            }
        }

        if (!empty($commissary['id'])) {
            if ($commissary['buy'] > 0) {
                $recs[] = $this->rec($commissary['level'] === 'danger' ? 'danger' : 'warning',
                    "Buy about {$commissary['buy']} fresh chickens from the supplier"
                    . ($commissary['next'] ? ' for ' . $commissary['next']->format('D M d') : ' now')
                    . ": all branches need about {$commissary['needed']} until the supplier delivery after that"
                    . ($commissary['cost'] > 0 ? ' (≈ ₱' . number_format($commissary['cost'], 0) . ').' : '.'));
            } elseif (!$commissary['schedule']) {
                $recs[] = $this->rec('warning', "Set the supplier delivery days for {$commissary['branch']} (the commissary) in Deliveries.");
            }
            if ($commissary['marinate'] > 0) {
                $recs[] = $this->rec('info', "Marinate about {$commissary['marinate']} chickens at {$commissary['branch']} for today's and tomorrow's grilling and deliveries.");
            }
        }

        if ($missing) {
            $byBranch = collect($missing)->countBy('branch')->map(fn ($n, $b) => "{$b} ({$n})")->implode(', ');
            $recs[] = $this->rec('warning', count($missing) . " missing end-of-day / cash report(s) in the last 7 days: {$byBranch}. "
                . 'Ask the staff to submit them, or enter them yourself on the branch page. Missing days are estimated in the forecast.');
        }

        foreach ($rows as $x) {
            if ($x['status'] !== 'Critical' || in_array($x['item'], [InventoryService::RAW_CHICKEN, InventoryService::MARINATED_CHICKEN], true)) {
                continue;
            }
            $extra = $x['suggest'] ? " Order about {$x['suggest']} units (14-day supply)." : '';
            $when = $x['cover'] !== null
                ? "{$x['cover']} days of cover left."
                : "Stock ({$x['stock']}) is at/below reorder level ({$x['reorder']}).";
            $recs[] = $this->rec('danger', "Restock {$x['item']} at {$x['branch']}: {$when}{$extra}");
        }

        if ($kpi['pending'] > 0) {
            $recs[] = $this->rec('warning', "{$kpi['pending']} staff inventory entr" . ($kpi['pending'] === 1 ? 'y is' : 'ies are') . ' waiting for your verification.');
        }

        $short = array_filter($eodRows, fn ($r) => $r['variance'] !== null && $r['variance'] < -self::CASH_TOLERANCE);
        if ($short) {
            $worst = collect($short)->sortBy('variance')->first();
            $recs[] = $this->rec('danger', count($short) . ' cash shortage(s) in this period. Largest: ₱'
                . number_format(abs($worst['variance']), 2) . " at {$worst['branch']} on {$worst['date']}. Check the EOD count and cash.");
        }

        $wasteful = array_filter($eodRows, fn ($r) => $r['wasted'] !== null && $r['produced'] && $r['wasted'] / $r['produced'] > 0.10);
        if (count($wasteful) >= 2) {
            $b = collect($wasteful)->countBy('branch')->sortDesc()->keys()->first();
            $recs[] = $this->rec('warning', count($wasteful) . " days with over 10% of grilled chickens thrown away (mostly {$b}). Use the suggested production as the daily target.");
        }

        if ($kpi['change'] !== null && $kpi['change'] <= -15) {
            $recs[] = $this->rec('warning', 'Production fell ' . abs($kpi['change']) . '% vs the previous 7 days. Check chicken, marinade and staffing for the same dates.');
        }
        if ($kpi['change'] !== null && $kpi['change'] >= 15) {
            $recs[] = $this->rec('success', "Production is up {$kpi['change']}% vs the previous 7 days. Make sure marinade and packaging stock can keep up.");
        }
        if ($anomalies) {
            $a = end($anomalies);
            $recs[] = $this->rec('warning', "Unusual production on {$a['date']} ({$a['qty']} pcs). Verify the entry or find out what happened that day.");
        }
        if ($kpi['forecast7']) {
            $recs[] = $this->rec('info', "Forecast for the next 7 days is about {$kpi['forecast7']} chickens. Prepare marinade and packaging accordingly.");
        }

        foreach ($comp as $c) {
            if ($c['sell_through'] !== null && $c['sell_through'] < 80) {
                $recs[] = $this->rec('warning', "{$c['branch']} sold only {$c['sell_through']}% of the chickens it had on reported days. Consider lowering the daily production target.");
            }
            if ($c['profit'] !== null && $c['profit'] < 0) {
                $recs[] = $this->rec('danger', "{$c['branch']} lost about ₱" . number_format(abs($c['profit']), 0) . ' in this period (sales minus estimated costs). Review its prices, waste and expenses.');
            }
        }

        return $recs ?: [$this->rec('success', 'No issues detected. Keep logging daily production and inventory usage so insights stay accurate.')];
    }

    private function rec(string $level, string $text): array
    {
        return ['level' => $level, 'text' => $text];
    }
}
