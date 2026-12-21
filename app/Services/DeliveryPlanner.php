<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CommissaryPurchase;
use App\Models\Delivery;
use App\Models\DeliverySchedule;
use App\Models\EodReport;
use App\Models\Inventory;
use App\Models\Production;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Answers "when do we deliver marinated chicken, how many, and how many raw chickens do we buy?"
 *
 * Calauan Plaza is the commissary: it buys Fresh Chicken and Marinade from the supplier (on its
 * schedule = supplier delivery days), marinates them, grills its own, and delivers Marinated Chicken
 * to the other branches (on their schedules).
 *
 * Branch plan (Dayap, San Pablo):
 * 1. Forecast daily demand with Holt-Winters (sold + thrown away from end-of-day reports when there are
 *    at least 7, otherwise production). Missing report days are estimated, not counted as zero.
 * 2. Walk the forecast against the marinated chicken on hand + on the way to find the day it runs out.
 * 3. Next scheduled delivery and the one after it.
 * 4. Recommended = demand between those two deliveries + safety stock (1.65 x forecast error x sqrt(days),
 *    about 95% service level) - what will still be left when the next delivery arrives.
 *
 * Commissary plan (Calauan): the same steps, but for ALL branches together (Calauan's own grilling +
 * what Dayap and San Pablo will use), against all chicken in the system (fresh + marinated at the
 * commissary + what the branches hold), between supplier deliveries. Recommended = how many Fresh
 * Chicken to buy from the supplier.
 */
class DeliveryPlanner
{
    private const HISTORY_DAYS = 60;
    private const PLAN_DAYS = 21;
    private const Z_95 = 1.65;

    public function __construct(private Forecaster $forecaster)
    {
    }

    /** @return array<int, array> keyed by branch_id, in branch order */
    public function plan(): array
    {
        $today = Carbon::today();
        $branches = Branch::orderBy('branch_id')->get();

        $plans = [];
        foreach ($branches->where('is_commissary', false) as $b) {
            $plans[$b->branch_id] = $this->branchPlan($b, $today);
        }
        foreach ($branches->where('is_commissary', true) as $c) {
            $plans[$c->branch_id] = $this->commissaryPlan($c, $today, $plans);
        }
        ksort($plans);

        return $plans;
    }

    public function planBranch(Branch $branch, Carbon $today): array
    {
        if (!$branch->is_commissary) {
            return $this->branchPlan($branch, $today);
        }
        $others = [];
        foreach (Branch::where('is_commissary', false)->orderBy('branch_id')->get() as $b) {
            $others[$b->branch_id] = $this->branchPlan($b, $today);
        }

        return $this->commissaryPlan($branch, $today, $others);
    }

    /** Dayap / San Pablo: marinated chicken deliveries from the commissary. */
    private function branchPlan(Branch $branch, Carbon $today): array
    {
        $id = (int) $branch->branch_id;
        [$demand, $basis, $rmse, $estimated, $todayForecast] = $this->demandFromToday($id, $today);

        $onHand = $this->stockOf($id, InventoryService::MARINATED_CHICKEN);
        $inTransit = (int) Delivery::where('deliveries.branch_id', $id)
            ->where('status', 'in_transit')
            ->join('delivery_items', 'delivery_items.delivery_id', '=', 'deliveries.delivery_id')
            ->where('delivery_items.item_name', InventoryService::MARINATED_CHICKEN)
            ->sum('delivery_items.qty_sent');

        [$days, $time] = $this->schedule($id);
        // Dates that already have a delivery sent don't need another one
        $alreadySent = Delivery::where('branch_id', $id)
            ->where('status', '!=', 'cancelled')
            ->where('delivery_date', '>=', $today->toDateString())
            ->pluck('delivery_date')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();

        $calc = $this->cycle($demand, $onHand + $inTransit, $rmse, $days, $today, $alreadySent);

        if ($calc['runs_out'] && (!$calc['next'] || $calc['runs_out']->lt($calc['next']))) {
            [$level, $advice] = ['danger', $calc['next']
                ? 'Runs out before the next delivery. Send an extra delivery now.'
                : 'Runs out soon and no delivery day is set. Set a schedule and send a delivery.'];
        } elseif (!$calc['next']) {
            [$level, $advice] = ['warning', 'No delivery schedule set for this branch.'];
        } elseif ($calc['projected'] < $calc['safety']) {
            [$level, $advice] = ['warning', 'Will be close to empty when the delivery arrives. Do not delay it.'];
        } else {
            [$level, $advice] = ['success', 'Enough marinated chicken until the next delivery.'];
        }

        return array_merge($calc, [
            'id' => $id,
            'branch' => $branch->branch_name,
            'is_commissary' => false,
            'schedule' => $days ? implode(', ', array_map(fn ($d) => __(DeliverySchedule::DAYS[$d]), $days)) : null,
            'time' => $time ? Carbon::parse($time)->format('g:i A') : null,
            'days' => $days,
            'on_hand' => $onHand,
            'in_transit' => $inTransit,
            'today_fc' => $todayForecast,
            'basis' => $basis,
            'estimated_days' => $estimated,
            'rmse' => $rmse,
            'demand' => $demand,
            'level' => $level,
            'advice' => $advice,
        ]);
    }

    /** Calauan: supplier deliveries of Fresh Chicken, for all branches together. */
    private function commissaryPlan(Branch $branch, Carbon $today, array $others): array
    {
        $id = (int) $branch->branch_id;
        [$own, $basis, $ownRmse, $estimated, $todayForecast] = $this->demandFromToday($id, $today);

        // Everyone's demand, day by day
        $total = $own;
        $rmse2 = $ownRmse ** 2;
        foreach ($others as $p) {
            foreach ($p['demand'] as $d => $q) {
                $total[$d] = ($total[$d] ?? 0) + $q;
            }
            $rmse2 += $p['rmse'] ** 2;
        }
        ksort($total);

        $fresh = $this->stockOf($id, InventoryService::RAW_CHICKEN);
        $marinated = $this->stockOf($id, InventoryService::MARINATED_CHICKEN);
        $atBranches = (int) array_sum(array_map(fn ($p) => $p['on_hand'] + $p['in_transit'], $others));

        [$days, $time] = $this->schedule($id);
        // A supplier purchase of Fresh Chicken already recorded for a date means that delivery came
        $bought = CommissaryPurchase::where('item_name', InventoryService::RAW_CHICKEN)
            ->where('purchase_date', '>=', $today->toDateString())
            ->pluck('purchase_date')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();

        $calc = $this->cycle($total, $fresh + $marinated + $atBranches, sqrt($rmse2), $days, $today, $bought);

        // Marinate today: what goes out on deliveries due today or tomorrow + Calauan's own grilling today and tomorrow
        $soon = $today->copy()->addDay();
        $outgoing = (int) array_sum(array_map(fn ($p) => ($p['next'] && $p['next']->lte($soon)) ? $p['recommended'] : 0, $others));
        $ownSoon = (int) round(($own[$today->toDateString()] ?? 0) + ($own[$soon->toDateString()] ?? 0));
        $marinateNow = max(0, $outgoing + $ownSoon - $marinated);
        $unit = (float) (Inventory::where('branch_id', $id)->where('item_name', InventoryService::RAW_CHICKEN)->value('avg_unit_cost') ?? 0);

        if ($calc['runs_out'] && (!$calc['next'] || $calc['runs_out']->lt($calc['next']))) {
            [$level, $advice] = ['danger', $calc['next']
                ? 'Chicken runs out before the next supplier delivery. Buy more now.'
                : 'Chicken runs out soon and no supplier delivery day is set.'];
        } elseif (!$calc['next']) {
            [$level, $advice] = ['warning', 'No supplier delivery days set for the commissary.'];
        } elseif ($calc['projected'] < $calc['safety']) {
            [$level, $advice] = ['warning', 'Chicken will be close to empty when the supplier delivers. Do not delay the order.'];
        } else {
            [$level, $advice] = ['success', 'Enough chicken until the next supplier delivery.'];
        }

        $ownNext7 = array_slice($own, 0, 7);

        return array_merge($calc, [
            'id' => $id,
            'branch' => $branch->branch_name,
            'is_commissary' => true,
            'schedule' => $days ? implode(', ', array_map(fn ($d) => __(DeliverySchedule::DAYS[$d]), $days)) : null,
            'time' => $time ? Carbon::parse($time)->format('g:i A') : null,
            'days' => $days,
            'on_hand' => $fresh + $marinated,
            'fresh' => $fresh,
            'marinated' => $marinated,
            'at_branches' => $atBranches,
            'in_transit' => 0,
            'daily' => $ownNext7 ? round(array_sum($ownNext7) / count($ownNext7), 1) : 0.0,   // Calauan's own grilling
            'total_daily' => $calc['daily'],                                                   // all branches
            'tomorrow' => isset($own[$soon->toDateString()]) ? (int) round($own[$soon->toDateString()]) : null,
            'today_fc' => $todayForecast,
            'marinate_now' => $marinateNow,
            'unit_cost' => $unit,
            'buy_cost' => round($calc['recommended'] * $unit, 2),
            'basis' => $basis,
            'estimated_days' => $estimated,
            'rmse' => $ownRmse,
            'demand' => $own,
            'level' => $level,
            'advice' => $advice,
        ]);
    }

    /** next / follow date, run-out date, safety stock and recommended quantity for one supply cycle. */
    private function cycle(array $demand, int $available, float $rmse, array $days, Carbon $today, array $skip): array
    {
        $next = $this->nextScheduled($days, $today, $skip);
        $follow = $next ? $this->nextScheduled($days, $next->copy()->addDay(), []) : null;

        $sumDemand = function (Carbon $from, Carbon $to) use ($demand) {
            $total = 0.0;
            for ($d = $from->copy(); $d->lt($to); $d->addDay()) {
                $total += $demand[$d->toDateString()] ?? 0.0;
            }

            return $total;
        };

        $runsOut = null;
        $left = $available;
        foreach ($demand as $date => $qty) {
            $left -= $qty;
            if ($left < 0) {
                $runsOut = Carbon::parse($date);
                break;
            }
        }

        if ($next) {
            $projected = $available - $sumDemand($today, $next);
            $cycleEnd = $follow ?? $next->copy()->addDays(7);
            $cycleDays = max(1, (int) round($next->diffInDays($cycleEnd)));
            $cycleDemand = $sumDemand($next, $cycleEnd);
        } else {
            // No schedule yet: plan a 3-day supply starting today
            $projected = $available;
            $cycleDays = 3;
            $cycleDemand = $sumDemand($today, $today->copy()->addDays(3));
        }

        $safety = (int) ceil(self::Z_95 * $rmse * sqrt($cycleDays));
        $next7 = array_slice($demand, 0, 7);
        $tomorrow = $demand[$today->copy()->addDay()->toDateString()] ?? null;

        return [
            'next' => $next,
            'follow' => $follow,
            'runs_out' => $runsOut,
            'projected' => $projected,
            'safety' => $safety,
            'needed' => (int) ceil($cycleDemand + $safety),
            'recommended' => (int) max(0, ceil($cycleDemand + $safety - max(0, $projected))),
            'daily' => $next7 ? round(array_sum($next7) / count($next7), 1) : 0.0,
            'tomorrow' => $tomorrow !== null ? (int) round($tomorrow) : null,
        ];
    }

    /** Forecast from today, without today's demand once today's production has used its chicken. */
    private function demandFromToday(int $id, Carbon $today): array
    {
        [$demand, $basis, $rmse, $estimated] = $this->demandByDate($id, $today);
        $todayKey = $today->toDateString();
        $todayForecast = isset($demand[$todayKey]) ? (int) round($demand[$todayKey]) : null;
        if (Production::where('branch_id', $id)->whereDate('production_date', $todayKey)->exists()) {
            unset($demand[$todayKey]);
        }

        return [$demand, $basis, $rmse, $estimated, $todayForecast];
    }

    private function stockOf(int $branchId, string $item): int
    {
        return (int) (Inventory::where('branch_id', $branchId)->where('item_name', $item)->value('stock_qty') ?? 0);
    }

    /** [weekdays, time] of a branch's schedule. */
    private function schedule(int $branchId): array
    {
        $schedule = DeliverySchedule::where('branch_id', $branchId)->orderBy('day_of_week')->get();

        return [$schedule->pluck('day_of_week')->map(fn ($d) => (int) $d)->all(), $schedule->first()?->delivery_time];
    }

    /**
     * Forecast chicken demand from today for PLAN_DAYS days, keyed by date.
     * Demand = chickens sold + chickens thrown away (both used up chicken).
     * Days with no end-of-day report are estimated, not counted as zero (Forecaster::fillGaps).
     * @return array{0: array<string,float>, 1: string, 2: float, 3: int}
     */
    private function demandByDate(int $branchId, Carbon $today): array
    {
        $since = $today->copy()->subDays(self::HISTORY_DAYS)->toDateString();

        $eod = EodReport::where('branch_id', $branchId)->where('report_date', '>=', $since)
            ->where('report_date', '<', $today->toDateString())   // today's count may not be final yet
            ->selectRaw('report_date AS d, whole_sold + half_sold * 0.5 + wasted AS qty')
            ->orderBy('report_date')->get();

        if ($eod->count() >= 7) {
            $rows = $eod;
            $basis = 'end-of-day sales';
        } else {
            $rows = Production::where('branch_id', $branchId)->where('production_date', '>=', $since)
                ->selectRaw('production_date AS d, SUM(actual_quantity) AS qty')
                ->groupBy('production_date')->orderBy('production_date')->get();
            $basis = 'production';
        }

        if ($rows->isEmpty()) {
            return [[], 'no data yet', 0.0, 0];
        }

        $byDate = $rows->mapWithKeys(fn ($r) => [Carbon::parse($r->d)->toDateString() => (float) $r->qty])->all();
        $first = Carbon::parse($rows->first()->d);
        $last = Carbon::parse($rows->last()->d);
        $filled = Forecaster::fillGaps($byDate, $first->toDateString(), $last->toDateString());
        $series = $filled['values'];

        // Forecast far enough that it covers today + PLAN_DAYS even if data stopped a while ago.
        // Forecast day k is the date last + k, so weekdays stay lined up.
        $start = $last->gte($today) ? $last->copy()->addDay() : $today->copy();
        $horizon = min(120, (int) round($last->diffInDays($start->copy()->addDays(self::PLAN_DAYS))));
        $fc = $this->forecaster->forecast($series, max(1, $horizon));

        $demand = [];
        foreach ($fc['forecast'] as $k => $qty) {
            $date = $last->copy()->addDays($k + 1);
            if ($date->gte($start)) {
                $demand[$date->toDateString()] = $qty;
            }
        }

        return [array_slice($demand, 0, self::PLAN_DAYS, true), $basis, (float) $fc['rmse'], $filled['filled']];
    }

    /**
     * The commissary's numbers for the Deliveries, Commissary and Summary pages.
     * @return array{on_hand:int, fresh:int, marinated:int, needed:int, buy:int, cost:float, unit_cost:float, next:?Carbon, marinate:int, level:string, advice:string}
     */
    public function commissaryNeed(array $plans): array
    {
        $c = collect($plans)->firstWhere('is_commissary', true);
        if (!$c) {
            return ['on_hand' => 0, 'fresh' => 0, 'marinated' => 0, 'needed' => 0, 'buy' => 0, 'cost' => 0.0, 'unit_cost' => 0.0,
                    'next' => null, 'time' => null, 'schedule' => null, 'marinate' => 0, 'level' => 'warning', 'advice' => 'No branch is set as the commissary.'];
        }

        return [
            'on_hand' => $c['on_hand'], 'fresh' => $c['fresh'], 'marinated' => $c['marinated'],
            'needed' => $c['needed'], 'buy' => $c['recommended'], 'cost' => $c['buy_cost'], 'unit_cost' => $c['unit_cost'],
            'next' => $c['next'], 'time' => $c['time'], 'schedule' => $c['schedule'], 'marinate' => $c['marinate_now'],
            'level' => $c['level'], 'advice' => $c['advice'], 'branch' => $c['branch'], 'id' => $c['id'],
        ];
    }

    /** First date on or after $from whose weekday is in $days and not already served. */
    private function nextScheduled(array $days, Carbon $from, array $skip): ?Carbon
    {
        if (!$days) {
            return null;
        }
        for ($i = 0; $i < 21; $i++) {
            $d = $from->copy()->addDays($i);
            if (in_array($d->dayOfWeek, $days, true) && !in_array($d->toDateString(), $skip, true)) {
                return $d;
            }
        }

        return null;
    }
}
