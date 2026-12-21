<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * DEMO DATA for the defense. Simulates 8 weeks of operations for the three branches:
 * commissary purchases, deliveries, production, inventory usage, end-of-day sales (with
 * leftovers and waste) and cash counts (with change fund, GCash/Maya and discounts).
 *
 *   php artisan db:seed --class=DemoDataSeeder
 *
 * WARNING: it deletes ALL existing production, sales, inventory, commissary, delivery, EOD and cash data first.
 * Never run it on the real business database.
 */
class DemoDataSeeder extends Seeder
{
    private const DAYS = 56;
    private const PATTERN = [1.30, 0.85, 0.90, 0.95, 1.00, 1.15, 1.35]; // Sun..Sat demand
    private const CHANGE_FUND = 500;

    /** Supplier prices used for the commissary purchases (per piece). */
    private const COSTS = ['Fresh Chicken' => 185.00, 'Pouch' => 3.50, 'Marinade' => 95.00, 'Large Plastic' => 2.00];

    /**
     * base demand, growth per day, delivery weekdays, delivery time.
     * Calauan Plaza is the commissary: its days are the supplier's delivery days (fresh chicken + marinade);
     * it marinates and sends Marinated Chicken to the other two on their days.
     */
    private const BRANCHES = [
        'Dayap Palengke' => ['base' => 30, 'growth' => 0.002, 'days' => [2, 4, 6],    'time' => '06:30'],
        'San Pablo City' => ['base' => 22, 'growth' => 0.006, 'days' => [1, 4],       'time' => '07:00'],
        'Calauan Plaza'  => ['base' => 44, 'growth' => 0.004, 'days' => [1, 3, 5, 6], 'time' => '06:00'],
    ];

    private const MARINATED = 'Marinated Chicken';

    /** Marinade units per this many chickens. */
    private const MARINADE_PER = 9;

    /** delivery_id => [item => qty] for deliveries that left the commissary */
    private array $deliveries = [];

    /** Everything that left the commissary, per item and date: [item][date] => qty */
    private array $sent = [];

    public function run(): void
    {
        if (env('DEMO_SEED_CONFIRM') !== 'yes'
            && !$this->command->confirm('This DELETES all production, sales, inventory, commissary, delivery, EOD and cash data. Continue?', false)) {
            $this->command->warn('Cancelled. Nothing was changed.');

            return;
        }

        $this->call(DatabaseSeeder::class);
        mt_srand(2026);

        DB::transaction(function () {
            foreach (['sales', 'cash_reports', 'eod_reports', 'delivery_items', 'deliveries', 'delivery_schedules',
                      'inventory_requests', 'inventory_log', 'stock_adjustments', 'production', 'inventory',
                      'commissary_purchases', 'marinations', 'login_activity'] as $t) {
                DB::table($t)->delete();
            }

            $owner = User::where('username', 'owner')->value('id');
            $prices = DB::table('products')->pluck('price', 'code')->map(fn ($p) => (float) $p);
            $names = DB::table('products')->pluck('product_name', 'code');

            foreach (self::BRANCHES as $name => $cfg) {
                $branch = Branch::where('branch_name', $name)->firstOrFail();
                $staff = $this->staffFor($branch);
                $this->simulate($branch, $name, $cfg, $owner, $staff, $prices, $names);
            }

            $this->commissary($owner, Branch::where('is_commissary', true)->firstOrFail());
            $this->accessLog();
        });

        $this->command->info('Demo data created. Logins: owner/owner123, staff/staff123 (Calauan), staff2/staff123 (Dayap), staff3/staff123 (San Pablo).');
    }

    private function staffFor(Branch $branch): int
    {
        $map = ['Calauan Plaza' => 'staff', 'Dayap Palengke' => 'staff2', 'San Pablo City' => 'staff3'];
        $username = $map[$branch->branch_name];

        $user = User::firstOrCreate(['username' => $username], [
            'name' => "Staff - {$branch->branch_name}", 'password' => 'staff123', 'role' => 'staff',
        ]);
        $user->update(['branch_id' => $branch->branch_id, 'is_active' => true]);

        return $user->id;
    }

    private function send(string $item, string $date, int $qty): void
    {
        $this->sent[$item][$date] = ($this->sent[$item][$date] ?? 0) + $qty;
    }

    private function simulate(Branch $branch, string $name, array $cfg, int $owner, int $staff, $prices, $names): void
    {
        $bid = $branch->branch_id;
        $isCommissary = (bool) $branch->is_commissary;
        $today = Carbon::today();
        $start = $today->copy()->subDays(self::DAYS);

        foreach ($cfg['days'] as $dow) {
            DB::table('delivery_schedules')->insert(['branch_id' => $bid, 'day_of_week' => $dow, 'delivery_time' => $cfg['time']]);
        }

        $raw = (int) round($cfg['base'] * 2);
        $b = $cfg['base'];
        $supplies = ['Pouch' => $b * 5, 'Large Plastic' => $b * 3];
        $weekly = ['Pouch' => $b * 10, 'Large Plastic' => (int) ceil($b * 3)];
        foreach ([self::MARINATED => $raw] + $supplies as $item => $q) {
            $this->send($item, $start->toDateString(), $q); // opening stock also came from the commissary
        }

        $carry = 0.0; // grilled chickens left over from yesterday
        // Dayap forgets two end-of-day reports in the last week, so "missing reports" has something to show
        $skipEod = $name === 'Dayap Palengke' ? [self::DAYS - 3, self::DAYS - 5] : [];

        for ($i = 0; $i < self::DAYS; $i++) {
            $d = $start->copy()->addDays($i);
            $date = $d->toDateString();
            $demand = $cfg['base'] * self::PATTERN[$d->dayOfWeek] * (1 + $cfg['growth'] * $i) + mt_rand(-30, 30) / 10;
            $demand = max(0, (int) round($demand));

            // Delivery days: the commissary sends marinated chicken for the cycle (+ supplies on the first delivery of the week).
            // At the commissary itself this is the batch it marinates for its own grilling (no delivery).
            if (in_array($d->dayOfWeek, $cfg['days'], true)) {
                $cycle = $this->cycleDays($cfg['days'], $d->dayOfWeek);
                $level = $cfg['base'] * (1 + $cfg['growth'] * $i);
                $sendQty = (int) round($level * $cycle * 1.25) - max(0, $raw - 5);
                $sendQty = max(10, (int) (ceil($sendQty / 5) * 5));
                $items = [['item_name' => self::MARINATED, 'qty_sent' => $sendQty, 'qty_received' => $sendQty]];
                if ($d->dayOfWeek === $cfg['days'][0]) {
                    foreach ($weekly as $item => $q) {
                        $items[] = ['item_name' => $item, 'qty_sent' => $q, 'qty_received' => $q];
                        $supplies[$item] += $q;
                    }
                }
                // Once in a while the count at the branch is short
                if (!$isCommissary && mt_rand(1, 12) === 1) {
                    $items[0]['qty_received'] = $sendQty - mt_rand(1, 3);
                }
                $raw += $items[0]['qty_received'];

                if ($isCommissary) {
                    foreach ($items as $it) {
                        $this->send($it['item_name'], $date, $it['qty_sent']);
                    }
                    goto produce;
                }
                $did = DB::table('deliveries')->insertGetId([
                    'branch_id' => $bid, 'delivery_date' => $date, 'status' => 'received',
                    'dispatched_by' => $owner, 'dispatched_at' => $d->copy()->setTime(4, 30),
                    'received_by' => $staff, 'received_at' => $d->copy()->setTime(6, 15),
                ], 'delivery_id');
                foreach ($items as $it) {
                    DB::table('delivery_items')->insert($it + ['delivery_id' => $did]);
                    $this->send($it['item_name'], $date, $it['qty_sent']);
                    $this->deliveries[$did][$it['item_name']] = $it['qty_sent'];
                }
            }

            produce:
            // Production: grill about what is expected to sell, minus yesterday's leftovers, limited by raw chicken
            $target = max(0, $demand - (int) floor($carry));
            $produced = min($raw, (int) round($target * mt_rand(100, 115) / 100));
            if ($i === 41) {
                $produced = (int) round($produced * 0.35); // a bad day (LPG ran out) for the anomaly detector
            }
            $raw -= $produced;
            $pid = DB::table('production')->insertGetId([
                'branch_id' => $bid, 'production_date' => $date, 'product' => 'Litson Manok',
                'planned_quantity' => (int) round($demand * 1.05), 'actual_quantity' => $produced,
                'recorded_by' => $staff, 'recorded_at' => $d->copy()->setTime(9, 30), 'raw_used' => $produced,
            ], 'production_id');
            if ($produced > 0) {
                DB::table('inventory_log')->insert(['branch_id' => $bid, 'item_name' => self::MARINATED, 'qty_used' => $produced,
                    'log_date' => $date, 'used_by' => $staff, 'reason' => 'Production', 'production_id' => $pid]);
            }

            // End of day: sold (whole + half), leftovers carried to tomorrow, the rest thrown away
            $available = $produced + $carry;
            $sold = min($available, $demand);
            $half = 2 * (int) round($sold * mt_rand(10, 22) / 100);
            $whole = max(0, (int) floor($sold - $half / 2));
            $soldEq = $whole + $half / 2;
            $left = max(0.0, $available - $soldEq);
            $wasted = $left > 3 ? floor($left * 0.4 * 2) / 2 : 0.0;   // in halves
            $expected = $whole * $prices['whole'] + $half * $prices['half'];

            $skip = in_array($i, $skipEod, true);
            if (!$skip) {
                $eod = DB::table('eod_reports')->insertGetId([
                    'branch_id' => $bid, 'report_date' => $date, 'whole_sold' => $whole, 'half_sold' => $half,
                    'wasted' => $wasted, 'carried_in' => round($carry, 1),
                    'whole_price' => $prices['whole'], 'half_price' => $prices['half'], 'expected_sales' => $expected,
                    'submitted_by' => $staff, 'submitted_at' => $d->copy()->setTime(20, 30),
                ], 'eod_id');
                foreach (['whole' => $whole, 'half' => $half] as $code => $q) {
                    if ($q > 0) {
                        DB::table('sales')->insert([
                            'branch_id' => $bid, 'sale_date' => $date, 'product' => $names[$code],
                            'quantity' => $q, 'total_amount' => $q * $prices[$code], 'eod_id' => $eod,
                        ]);
                    }
                }

                // Cash count: change fund, GCash/Maya, senior/PWD discounts, cash paid out; now and then a shortage
                $expenses = $sold > 0 ? mt_rand(1, 4) * 100 : 0;
                $ewallet = round($expected * mt_rand(8, 20) / 100, -1);
                $discounts = mt_rand(1, 3) === 1 ? mt_rand(1, 3) * round($prices['whole'] * 0.2, 2) : 0;
                $error = mt_rand(1, 14) === 1 ? -mt_rand(2, 6) * 100 : (mt_rand(1, 5) === 1 ? mt_rand(-2, 2) * 10 : 0);
                DB::table('cash_reports')->insert([
                    'branch_id' => $bid, 'report_date' => $date,
                    'cash_on_hand' => max(0, self::CHANGE_FUND + $expected - $discounts - $ewallet - $expenses + $error),
                    'opening_cash' => self::CHANGE_FUND, 'ewallet_sales' => $ewallet, 'discounts' => $discounts,
                    'expenses' => $expenses, 'notes' => $expenses >= 300 ? 'LPG refill' : 'Ice and charcoal',
                    'submitted_by' => $staff, 'submitted_at' => $d->copy()->setTime(20, 45),
                ]);
            }
            $carry = $left - $wasted;

            // Supplies used
            $use = ['Pouch' => ['Used for packaging', $whole + $half], 'Large Plastic' => ['Used for packaging', (int) ceil($sold / 3)]];
            foreach ($use as $item => [$reason, $q]) {
                $q = min($q, $supplies[$item]);
                if ($q > 0) {
                    $supplies[$item] -= $q;
                    DB::table('inventory_log')->insert(['branch_id' => $bid, 'item_name' => $item, 'qty_used' => $q,
                        'log_date' => $date, 'used_by' => $staff, 'reason' => $reason]);
                }
            }
            // A few spoiled marinated chickens once in a while (shows up on the owner's Verify page)
            if ($i >= self::DAYS - 5 && mt_rand(1, 3) === 1 && $raw > 2) {
                $raw -= 2;
                DB::table('inventory_log')->insert(['branch_id' => $bid, 'item_name' => self::MARINATED, 'qty_used' => 2,
                    'log_date' => $date, 'used_by' => $staff, 'reason' => 'Spoiled']);
            }
        }

        // San Pablo runs low on marinated chicken so the delivery planner has something to warn about
        if ($name === 'San Pablo City') {
            $raw = min($raw, 9);
            $supplies['Pouch'] = 40;
        }

        $last = $today->copy()->subDay()->toDateString();
        foreach ([self::MARINATED => $raw] + $supplies as $item => $qty) {
            DB::table('inventory')->insert([
                'branch_id' => $bid, 'item_name' => $item, 'stock_qty' => max(0, $qty),
                'update_date' => $last, 'reorder_level' => $item === self::MARINATED ? 15 : 50,
            ]);
        }

        // Things for the owner and staff to act on today
        if (!$isCommissary && in_array($today->dayOfWeek, $cfg['days'], true)) {
            $qty = (int) (ceil($cfg['base'] * $this->cycleDays($cfg['days'], $today->dayOfWeek) / 5) * 5);
            $did = DB::table('deliveries')->insertGetId([
                'branch_id' => $bid, 'delivery_date' => $today->toDateString(), 'status' => 'in_transit',
                'dispatched_by' => $owner, 'dispatched_at' => $today->copy()->setTime(4, 30),
            ], 'delivery_id');
            DB::table('delivery_items')->insert(['delivery_id' => $did, 'item_name' => self::MARINATED, 'qty_sent' => $qty]);
            $this->send(self::MARINATED, $today->toDateString(), $qty);
            $this->deliveries[$did][self::MARINATED] = $qty;
        }
        DB::table('inventory_requests')->insert([
            'branch_id' => $bid, 'item_name' => 'Pouch', 'qty' => 100, 'note' => 'Bought from supplier in town',
            'status' => 'pending', 'requested_by' => $staff, 'requested_at' => now()->subHours(3),
        ]);
    }

    /**
     * The commissary (Calauan Plaza):
     *   - the supplier brings fresh chicken on the commissary's schedule days (enough until the next one, + a few);
     *   - every day it marinates what is grilled there and sent to the branches (Fresh + Marinade -> Marinated);
     *   - marinade and packaging are bought weekly on Mondays.
     * Its stock today = bought - marinated / sent. Fresh chicken is kept low so "Buy about N" shows.
     */
    private function commissary(int $owner, Branch $comm): void
    {
        $cid = $comm->branch_id;
        $staff = User::where('username', 'staff')->value('id') ?? $owner;
        $start = Carbon::today()->subDays(self::DAYS);
        $days = self::BRANCHES[$comm->branch_name]['days'] ?? [1, 3, 5, 6];
        $suppliers = ['Fresh Chicken' => 'Bounty Fresh - San Pablo', 'Pouch' => 'Calauan Packaging', 'Marinade' => 'Own recipe (ingredients)', 'Large Plastic' => 'Calauan Packaging'];

        $buy = function (string $item, string $date, int $qty) use ($suppliers, $owner, &$bought, &$spent) {
            $unit = round((self::COSTS[$item] ?? 10.0) * (1 + mt_rand(-3, 3) / 100), 2); // prices move a little
            DB::table('commissary_purchases')->insert([
                'purchase_date' => $date, 'supplier' => $suppliers[$item] ?? null, 'item_name' => $item,
                'qty' => $qty, 'unit_cost' => $unit, 'total_cost' => round($qty * $unit, 2),
                'recorded_by' => $owner, 'recorded_at' => Carbon::parse($date)->setTime(5, 0),
            ]);
            $bought[$item] = ($bought[$item] ?? 0) + $qty;
            $spent[$item] = ($spent[$item] ?? 0) + $qty * $unit;
        };
        $bought = [];
        $spent = [];

        // Marinated chicken needed per date (own grilling + deliveries)
        $need = $this->sent[self::MARINATED] ?? [];
        $todayStr = Carbon::today()->toDateString();
        $need[$todayStr] = ($need[$todayStr] ?? 0) + 14;   // this morning's batch for the commissary's own grill
        $fresh = 0;
        $marinade = 0;
        $marinadeUsed = 0;
        for ($i = 0; $i <= self::DAYS; $i++) {
            $d = $start->copy()->addDays($i);
            $date = $d->toDateString();

            // Supplier day: bring fresh chicken until the next supplier day
            if ($i === 0 || in_array($d->dayOfWeek, $days, true)) {
                $until = $d->copy()->addDays($this->cycleDays($days, $d->dayOfWeek));
                $want = 0;
                foreach ($need as $nd => $q) {
                    if ($nd >= $date && $nd < $until->toDateString()) {
                        $want += $q;
                    }
                }
                $qty = max(0, $want + 8 - $fresh);
                if ($i === self::DAYS) {
                    $qty = (int) round($qty * 0.4);   // the last delivery was small: "buy more" shows today
                }
                if ($qty > 0) {
                    $buy('Fresh Chicken', $date, $qty);
                    $fresh += $qty;
                }
            }
            if ($i === 0 || $d->dayOfWeek === Carbon::MONDAY) {
                $weekNeed = (int) ceil(array_sum(array_filter($need, fn ($q, $nd) => $nd >= $date && $nd < $d->copy()->addDays(7)->toDateString(), ARRAY_FILTER_USE_BOTH)) / self::MARINADE_PER) + 4;
                $q = max(0, $weekNeed - $marinade);
                if ($q > 0) {
                    $buy('Marinade', $date, $q);
                    $marinade += $q;
                }
                foreach (['Pouch', 'Large Plastic'] as $item) {
                    $week = array_sum(array_filter($this->sent[$item] ?? [], fn ($q, $nd) => $nd >= $date && $nd < $d->copy()->addDays(7)->toDateString(), ARRAY_FILTER_USE_BOTH));
                    if ($week > 0) {
                        $buy($item, $date, (int) ceil($week * 1.1));
                    }
                }
            }

            // Marinate today's need
            $q = min($fresh, $need[$date] ?? 0);
            if ($q > 0) {
                $m = min($marinade, (int) ceil($q / self::MARINADE_PER));
                $fresh -= $q;
                $marinade -= $m;
                $marinadeUsed += $m;
                $at = $d->copy()->setTime(4, 0);
                DB::table('marinations')->insert([
                    'branch_id' => $cid, 'marination_date' => $date, 'chickens' => $q, 'marinade_used' => $m,
                    'unit_cost' => round(self::COSTS['Fresh Chicken'] + $m * self::COSTS['Marinade'] / $q, 2),
                    'recorded_by' => $staff, 'recorded_at' => $at,
                ]);
                DB::table('inventory_log')->insert(['branch_id' => $cid, 'item_name' => 'Fresh Chicken', 'qty_used' => $q,
                    'log_date' => $date, 'used_by' => $staff, 'reason' => 'Marinated']);
                if ($m > 0) {
                    DB::table('inventory_log')->insert(['branch_id' => $cid, 'item_name' => 'Marinade', 'qty_used' => $m,
                        'log_date' => $date, 'used_by' => $staff, 'reason' => 'Marinated']);
                }
            }
        }

        // What left the commissary in each delivery
        foreach ($this->deliveries as $did => $items) {
            $date = DB::table('deliveries')->where('delivery_id', $did)->value('delivery_date');
            foreach ($items as $item => $q) {
                DB::table('inventory_log')->insert(['branch_id' => $cid, 'item_name' => $item, 'qty_used' => $q,
                    'log_date' => $date, 'used_by' => $owner, 'reason' => 'Sent to branch', 'delivery_id' => $did]);
            }
        }

        // Commissary stock = Calauan's inventory rows (one stock)
        $avg = fn ($item) => isset($bought[$item]) ? round($spent[$item] / max(1, $bought[$item]), 2) : 0;
        $marinatedCost = round($avg('Fresh Chicken') + $avg('Marinade') / self::MARINADE_PER, 2);
        $sentOut = fn ($item) => array_sum(array_map(fn ($it) => $it[$item] ?? 0, $this->deliveries));
        $rows = [
            'Fresh Chicken' => [$fresh, 60, $avg('Fresh Chicken')],
            'Marinade' => [$marinade, 10, $avg('Marinade')],
        ];
        foreach ($rows as $item => [$qty, $reorder, $cost]) {
            DB::table('inventory')->insert([
                'branch_id' => $cid, 'item_name' => $item, 'stock_qty' => max(0, $qty), 'reorder_level' => $reorder,
                'avg_unit_cost' => $cost, 'update_date' => Carbon::today()->toDateString(),
            ]);
        }
        DB::table('inventory')->where('branch_id', $cid)->where('item_name', self::MARINATED)
            ->update(['avg_unit_cost' => $marinatedCost, 'stock_qty' => DB::raw('stock_qty + 14')]);
        foreach (['Pouch', 'Large Plastic'] as $item) {
            // packaging bought for the branches but not sent yet stays at the commissary
            $extra = max(0, ($bought[$item] ?? 0) - array_sum($this->sent[$item] ?? []));
            DB::table('inventory')->where('branch_id', $cid)->where('item_name', $item)
                ->update(['stock_qty' => DB::raw('stock_qty + ' . (int) $extra), 'avg_unit_cost' => $avg($item)]);
        }
    }

    private function accessLog(): void
    {
        $devices = ['owner' => 'Chrome on Windows', 'staff' => 'Chrome on Android', 'staff2' => 'Samsung Internet on Android', 'staff3' => 'Safari on iPhone'];
        $ips = ['owner' => '192.168.1.10', 'staff' => '192.168.1.21', 'staff2' => '192.168.1.22', 'staff3' => '192.168.1.23'];
        $rows = [];

        foreach (User::whereIn('username', array_keys($devices))->get() as $u) {
            $last = null;
            for ($i = 14; $i >= 0; $i--) {
                $day = Carbon::today()->subDays($i);
                if ($u->username === 'staff2' && in_array($i, [3, 5], true)) {
                    continue; // the days Dayap forgot the end-of-day report
                }
                $in = $u->isOwner() ? $day->copy()->setTime(5, mt_rand(0, 40)) : $day->copy()->setTime(6, mt_rand(0, 50));
                if ($in->isFuture()) {
                    continue;
                }
                if (mt_rand(1, 10) === 1) { // mistyped password first
                    $rows[] = ['user_id' => $u->id, 'username' => $u->username, 'event' => 'failed', 'detail' => 'Wrong password',
                               'ip' => $ips[$u->username], 'device' => $devices[$u->username], 'created_at' => $in->copy()->subMinute()];
                }
                $rows[] = ['user_id' => $u->id, 'username' => $u->username, 'event' => 'login', 'detail' => null,
                           'ip' => $ips[$u->username], 'device' => $devices[$u->username], 'created_at' => $in];
                $out = $day->copy()->setTime(20, mt_rand(40, 59));
                if (!$out->isFuture()) {
                    $rows[] = ['user_id' => $u->id, 'username' => $u->username, 'event' => 'logout', 'detail' => null,
                               'ip' => $ips[$u->username], 'device' => $devices[$u->username], 'created_at' => $out];
                }
                $last = $in;
            }
            $u->forceFill(['last_login_at' => $last, 'last_seen_at' => $last?->copy()->addHours(2)])->save();
        }

        // Someone guessing usernames
        foreach (['admin', 'manager', 'admin1'] as $k => $guess) {
            $rows[] = ['user_id' => null, 'username' => $guess, 'event' => 'failed', 'detail' => 'No account with this username',
                       'ip' => '203.177.42.8', 'device' => 'Chrome on Windows', 'created_at' => Carbon::today()->subDays(2)->setTime(23, 10 + $k)];
        }

        usort($rows, fn ($a, $b) => $a['created_at'] <=> $b['created_at']);
        DB::table('login_activity')->insert($rows);
    }

    /** Days until the next delivery weekday. */
    private function cycleDays(array $days, int $dow): int
    {
        for ($k = 1; $k <= 7; $k++) {
            if (in_array(($dow + $k) % 7, $days, true)) {
                return $k;
            }
        }

        return 7;
    }
}
