<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CommissaryPurchase;
use App\Models\Delivery;
use App\Models\DeliverySchedule;
use App\Models\Inventory;
use App\Models\InventoryLog;
use App\Models\Marination;
use App\Models\Production;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Services\DeliveryPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Calauan Plaza as the commissary (buy, marinate, send), the delivery rules,
 * item rules per branch, and the remaining checks on accounts, branches and reports.
 */
class CommissaryRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $staff;   // Calauan Plaza (commissary)
    private User $staff2;  // Dayap Palengke
    private Branch $b1;
    private Branch $b2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b1 = Branch::create(['branch_name' => 'Calauan Plaza', 'is_commissary' => true]);
        $this->b2 = Branch::create(['branch_name' => 'Dayap Palengke']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role' => 'owner']);
        $this->staff = User::create(['name' => 'Staff', 'username' => 'staff', 'password' => 'secret123', 'role' => 'staff', 'branch_id' => $this->b1->branch_id]);
        $this->staff2 = User::create(['name' => 'Staff 2', 'username' => 'staff2', 'password' => 'secret123', 'role' => 'staff', 'branch_id' => $this->b2->branch_id]);
    }

    private function stock(Branch $b, string $item): ?int
    {
        return Inventory::where('branch_id', $b->branch_id)->where('item_name', $item)->value('stock_qty');
    }

    private function buy(string $item, int $qty, float $cost = 180): void
    {
        $this->actingAs($this->owner)->post('/owner/commissary/purchase', [
            'purchase_date' => now()->toDateString(), 'item_name' => $item, 'qty' => $qty, 'unit_cost' => $cost,
        ])->assertRedirect('/owner/commissary');
    }

    private function marinate(int $chickens, int $marinade = 1, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->staff)->post('/marinate', [
            'branch_id' => $this->b1->branch_id, 'chickens' => $chickens, 'marinade_used' => $marinade,
        ]);
    }

    /** Buy and marinate so the commissary has marinated chicken ready to send. */
    private function ready(int $chickens = 50): void
    {
        $this->buy('Fresh Chicken', $chickens);
        $this->buy('Marinade', 10, 90);
        $this->marinate($chickens, 5);
    }

    private function send(int $qty, array $extra = [], ?string $date = null)
    {
        return $this->actingAs($this->owner)->post('/owner/deliveries/dispatch', [
            'branch_id' => $this->b2->branch_id, 'delivery_date' => $date ?? now()->toDateString(), 'raw_qty' => $qty, 'extra' => $extra,
        ]);
    }

    // ---------------- Marinating ----------------

    public function test_marinating_needs_enough_marinade(): void
    {
        $this->buy('Fresh Chicken', 20);
        $this->buy('Marinade', 1, 90);
        $this->marinate(18, 2)->assertSessionHasErrors('chickens');
        $this->assertSame(20, $this->stock($this->b1, 'Fresh Chicken'));
        $this->assertNull($this->stock($this->b1, 'Marinated Chicken'));
    }

    public function test_marinating_zero_chickens_is_refused(): void
    {
        $this->marinate(0)->assertSessionHasErrors('chickens');
        $this->assertSame(0, Marination::count());
    }

    public function test_the_owner_can_also_record_a_marinated_batch(): void
    {
        $this->buy('Fresh Chicken', 10);
        $this->buy('Marinade', 2, 90);
        $this->marinate(10, 1, $this->owner)->assertRedirect();
        $this->assertSame(10, $this->stock($this->b1, 'Marinated Chicken'));
    }

    public function test_a_marinated_batch_is_logged_as_a_transfer_with_who_did_it(): void
    {
        $this->ready(30);
        $this->assertSame(2, InventoryLog::where('reason', 'Marinated')->count());   // fresh chicken + marinade
        $this->assertSame($this->staff->id, Marination::firstOrFail()->recorded_by);
    }

    public function test_owner_sees_the_marinated_batches_on_the_commissary_page(): void
    {
        $this->ready(30);
        $this->actingAs($this->owner)->get('/owner/commissary')->assertOk()
            ->assertSee('Marinated batches')->assertSee('Staff');
    }

    // ---------------- Commissary page and purchases ----------------

    public function test_staff_cannot_open_the_commissary_page_or_buy(): void
    {
        $this->actingAs($this->staff)->get('/owner/commissary')->assertForbidden();
        $this->actingAs($this->staff)->post('/owner/commissary/purchase', [
            'purchase_date' => now()->toDateString(), 'item_name' => 'Fresh Chicken', 'qty' => 5, 'unit_cost' => 1,
        ])->assertForbidden();
        $this->assertSame(0, CommissaryPurchase::count());
    }

    public function test_a_purchase_cannot_be_dated_in_the_future(): void
    {
        $this->actingAs($this->owner)->post('/owner/commissary/purchase', [
            'purchase_date' => now()->addDay()->toDateString(), 'item_name' => 'Fresh Chicken', 'qty' => 5, 'unit_cost' => 180,
        ])->assertSessionHasErrors('purchase_date');
    }

    public function test_a_purchase_saves_the_supplier_and_total_cost(): void
    {
        $this->actingAs($this->owner)->post('/owner/commissary/purchase', [
            'purchase_date' => now()->toDateString(), 'supplier' => 'Bounty Fresh', 'item_name' => 'fresh chicken', 'qty' => 40, 'unit_cost' => 185.5,
        ]);
        $p = CommissaryPurchase::firstOrFail();
        $this->assertSame('Bounty Fresh', $p->supplier);
        $this->assertSame('Fresh Chicken', $p->item_name);
        $this->assertEquals(7420.0, $p->total_cost);
        $this->assertSame(40, $this->stock($this->b1, 'Fresh Chicken'));
    }

    public function test_owner_corrects_a_commissary_count_with_a_reason(): void
    {
        $this->buy('Fresh Chicken', 40);
        $row = Inventory::where('branch_id', $this->b1->branch_id)->where('item_name', 'Fresh Chicken')->firstOrFail();

        $this->actingAs($this->owner)->post("/owner/commissary/{$row->inventory_id}/adjust", ['counted' => 37, 'reorder_level' => 60])
            ->assertSessionHasErrors('reason');
        $this->actingAs($this->owner)->post("/owner/commissary/{$row->inventory_id}/adjust", ['counted' => 37, 'reorder_level' => 60, 'reason' => '3 spoiled in the freezer'])
            ->assertRedirect('/owner/commissary');

        $this->assertSame(37, $this->stock($this->b1, 'Fresh Chicken'));
        $this->assertSame(60, $row->fresh()->reorder_level);
        $this->assertSame($this->b1->branch_id, StockAdjustment::firstOrFail()->branch_id);
    }

    public function test_the_commissary_page_cannot_edit_another_branchs_stock(): void
    {
        $row = Inventory::create(['branch_id' => $this->b2->branch_id, 'item_name' => 'Pouch', 'stock_qty' => 10, 'update_date' => now()]);
        $this->actingAs($this->owner)->post("/owner/commissary/{$row->inventory_id}/adjust", ['counted' => 0, 'reorder_level' => 0, 'reason' => 'x'])
            ->assertNotFound();
        $this->assertSame(10, $row->fresh()->stock_qty);
    }

    // ---------------- Sending deliveries ----------------

    public function test_a_delivery_with_nothing_in_it_is_refused(): void
    {
        $this->ready();
        $this->send(0)->assertSessionHasErrors('raw_qty');
        $this->assertSame(0, Delivery::count());
    }

    public function test_sending_more_than_the_commissary_has_changes_nothing(): void
    {
        $this->ready(20);
        $this->send(25)->assertSessionHasErrors('raw_qty');
        $this->assertSame(0, Delivery::count());
        $this->assertSame(20, $this->stock($this->b1, 'Marinated Chicken'));
    }

    public function test_a_delivery_can_have_at_most_five_other_items(): void
    {
        $this->ready();
        $extra = array_fill(0, 6, ['item' => 'Pouch', 'qty' => 1]);
        $this->send(5, $extra)->assertSessionHasErrors('extra');
        $this->assertSame(0, Delivery::count());
    }

    public function test_a_delivery_cannot_be_dated_in_the_past(): void
    {
        $this->ready();
        $this->send(5, [], now()->subDay()->toDateString())->assertSessionHasErrors('delivery_date');
    }

    public function test_what_left_the_commissary_is_logged_with_the_delivery(): void
    {
        $this->ready();
        $this->send(12)->assertRedirect('/owner/deliveries');
        $log = InventoryLog::where('reason', 'Sent to branch')->firstOrFail();
        $this->assertSame(12, (int) $log->qty_used);
        $this->assertSame(Delivery::firstOrFail()->delivery_id, $log->delivery_id);
        $this->assertSame($this->b1->branch_id, $log->branch_id);
    }

    public function test_a_received_delivery_cannot_be_cancelled(): void
    {
        $this->ready();
        $this->send(10);
        $d = Delivery::with('items')->firstOrFail();
        $this->actingAs($this->staff2)->post("/deliveries/{$d->delivery_id}/receive", ['received' => [$d->items[0]->delivery_item_id => 10]]);

        $this->actingAs($this->owner)->post("/owner/deliveries/{$d->delivery_id}/cancel");
        $this->assertSame('received', $d->fresh()->status);
        $this->assertSame(40, $this->stock($this->b1, 'Marinated Chicken'));
        $this->assertSame(10, $this->stock($this->b2, 'Marinated Chicken'));
    }

    public function test_only_the_receiving_branch_can_confirm_a_delivery(): void
    {
        $this->ready();
        $this->send(10);
        $d = Delivery::with('items')->firstOrFail();
        $this->actingAs($this->staff)->post("/deliveries/{$d->delivery_id}/receive", ['received' => [$d->items[0]->delivery_item_id => 10]])
            ->assertForbidden();
        $this->assertSame('in_transit', $d->fresh()->status);
    }

    // ---------------- Schedules and the Deliveries page ----------------

    public function test_the_deliveries_page_shows_two_separate_schedules(): void
    {
        $this->actingAs($this->owner)->get('/owner/deliveries')->assertOk()
            ->assertSee('Supplier deliveries to the commissary')
            ->assertSee('Marinated chicken deliveries to the branches')
            ->assertSee('Commissary: Calauan Plaza');
    }

    public function test_the_commissary_is_not_in_the_send_to_list(): void
    {
        $html = $this->actingAs($this->owner)->get('/owner/deliveries')->getContent();
        preg_match('/<select name="branch_id" id="d_branch".*?<\/select>/s', $html, $m);
        $this->assertStringContainsString('Dayap Palengke', $m[0]);
        $this->assertStringNotContainsString('Calauan Plaza', $m[0]);
    }

    public function test_a_schedule_needs_a_valid_time(): void
    {
        $this->actingAs($this->owner)->post('/owner/deliveries/schedule', [
            'branch_id' => $this->b2->branch_id, 'days' => [1], 'delivery_time' => '25:99',
        ])->assertSessionHasErrors('delivery_time');
        $this->assertSame(0, DeliverySchedule::count());
    }

    public function test_unticking_every_day_clears_a_schedule(): void
    {
        $post = fn (array $days) => $this->actingAs($this->owner)->post('/owner/deliveries/schedule', [
            'branch_id' => $this->b2->branch_id, 'days' => $days, 'delivery_time' => '06:30',
        ]);
        $post([2, 4, 6]);
        $this->assertSame(3, DeliverySchedule::count());
        $post([]);
        $this->assertSame(0, DeliverySchedule::count());
    }

    public function test_saving_the_commissary_schedule_saves_supplier_days(): void
    {
        $this->actingAs($this->owner)->post('/owner/deliveries/schedule', [
            'branch_id' => $this->b1->branch_id, 'days' => [1, 4], 'delivery_time' => '06:00',
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'Supplier delivery days'));
    }

    public function test_the_plan_treats_the_commissary_and_the_branches_differently(): void
    {
        $plans = collect(app(DeliveryPlanner::class)->plan());
        $comm = $plans->firstWhere('is_commissary', true);
        $branch = $plans->firstWhere('is_commissary', false);

        $this->assertSame($this->b1->branch_id, $comm['id']);
        $this->assertArrayHasKey('fresh', $comm);
        $this->assertArrayHasKey('marinate_now', $comm);
        $this->assertSame($this->b2->branch_id, $branch['id']);
    }

    // ---------------- Items per branch ----------------

    public function test_the_owner_adds_marinated_chicken_anywhere_right_away(): void
    {
        $this->actingAs($this->owner)->post('/add-inventory', [
            'branch_id' => $this->b2->branch_id, 'item_name' => 'Marinated Chicken', 'stock_qty' => 15, 'note' => 'Opening count',
        ])->assertSessionHasNoErrors();
        $this->assertSame(15, $this->stock($this->b2, 'Marinated Chicken'));
    }

    public function test_branch_staff_cannot_mark_marinated_chicken_as_used_in_cooking(): void
    {
        Inventory::create(['branch_id' => $this->b2->branch_id, 'item_name' => 'Marinated Chicken', 'stock_qty' => 10, 'update_date' => now()]);
        $this->actingAs($this->staff2)->post('/use-inventory', [
            'branch_id' => $this->b2->branch_id, 'item_name' => 'Marinated Chicken', 'qty_used' => 2, 'reason' => 'Used in cooking',
        ])->assertSessionHasErrors('item_name');
        $this->assertSame(10, $this->stock($this->b2, 'Marinated Chicken'));
    }

    public function test_commissary_staff_cannot_mark_fresh_chicken_as_used_in_cooking(): void
    {
        $this->buy('Fresh Chicken', 10);
        $this->actingAs($this->staff)->post('/use-inventory', [
            'branch_id' => $this->b1->branch_id, 'item_name' => 'Fresh Chicken', 'qty_used' => 2, 'reason' => 'Used in cooking',
        ])->assertSessionHasErrors('item_name');
        $this->assertSame(10, $this->stock($this->b1, 'Fresh Chicken'));
    }

    public function test_spoiled_marinated_chicken_can_be_recorded(): void
    {
        Inventory::create(['branch_id' => $this->b2->branch_id, 'item_name' => 'Marinated Chicken', 'stock_qty' => 10, 'update_date' => now()]);
        $this->actingAs($this->staff2)->post('/use-inventory', [
            'branch_id' => $this->b2->branch_id, 'item_name' => 'Marinated Chicken', 'qty_used' => 2, 'reason' => 'Spoiled',
        ])->assertSessionHasNoErrors();
        $this->assertSame(8, $this->stock($this->b2, 'Marinated Chicken'));
        $this->assertSame($this->staff2->id, InventoryLog::where('reason', 'Spoiled')->value('used_by'));
    }

    public function test_a_branch_that_does_not_track_chicken_can_still_record_production(): void
    {
        $this->actingAs($this->staff2)->post('/add-production', ['branch_id' => $this->b2->branch_id, 'chicken_qty' => 12])
            ->assertSessionHasNoErrors();
        $this->assertSame(12, (int) Production::firstOrFail()->actual_quantity);
        $this->assertSame(0, InventoryLog::count());
    }

    // ---------------- Costs, reports and the dashboard ----------------

    public function test_marinated_cost_is_estimated_before_the_first_batch(): void
    {
        $this->buy('Fresh Chicken', 10, 180);
        $this->buy('Marinade', 3, 90);
        $this->assertEquals(190.0, Inventory::costs()['Marinated Chicken']);   // 180 + 90 / 9
    }

    public function test_the_summary_shows_the_commissary_line(): void
    {
        $this->actingAs($this->owner)->get('/summary')->assertOk()->assertSee('Commissary (Calauan Plaza)');
    }

    public function test_the_dashboard_labels_the_supplier_delivery(): void
    {
        $this->actingAs($this->owner)->post('/owner/deliveries/schedule', [
            'branch_id' => $this->b1->branch_id, 'days' => [0, 1, 2, 3, 4, 5, 6], 'delivery_time' => '06:00',
        ]);
        $this->actingAs($this->owner)->get('/')->assertOk()->assertSee('Next supplier delivery to Calauan Plaza');
    }

    public function test_without_a_commissary_there_is_nothing_to_cost(): void
    {
        $this->b1->update(['is_commissary' => false]);
        $this->assertNull(Branch::commissary());
        $this->assertNull(Branch::commissaryId());
        $this->assertSame([], Inventory::costs());
        $this->actingAs($this->owner)->get('/owner/deliveries')->assertOk()->assertSee('No branch is set as the commissary');
    }

    // ---------------- Accounts, branches, end of day ----------------

    public function test_usernames_must_be_simple_and_at_least_four_characters(): void
    {
        foreach (['abc', 'juan dela cruz', 'juan@shop'] as $bad) {
            $this->actingAs($this->owner)->post('/owner/staff', [
                'name' => 'Juan', 'username' => $bad, 'branch_id' => $this->b2->branch_id,
                'password' => 'firstpass1', 'password_confirmation' => 'firstpass1',
            ])->assertSessionHasErrors('username');
        }
        $this->assertSame(3, User::count());
    }

    public function test_two_branches_cannot_have_the_same_name(): void
    {
        $this->actingAs($this->owner)->post('/owner/branches', ['branch_name' => 'Dayap Palengke'])->assertSessionHasErrors('branch_name');
        $this->assertSame(2, Branch::count());
    }

    public function test_the_owner_renames_a_branch(): void
    {
        $this->actingAs($this->owner)->post("/owner/branches/{$this->b2->branch_id}", ['branch_name' => 'Dayap Public Market', 'location' => 'Dayap, Calauan'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Dayap Public Market', $this->b2->fresh()->branch_name);
    }

    public function test_a_new_password_must_differ_from_the_current_one(): void
    {
        $this->actingAs($this->staff)->post('/account/password', [
            'current_password' => 'secret123', 'password' => 'secret123', 'password_confirmation' => 'secret123',
        ])->assertSessionHasErrors('password');
    }

    public function test_wasted_chickens_are_counted_in_halves(): void
    {
        $this->actingAs($this->staff2)->post('/eod', ['branch_id' => $this->b2->branch_id, 'whole_sold' => 0, 'half_sold' => 0, 'wasted' => 0.3])
            ->assertSessionHasErrors('wasted');
    }

    // ---------------- EN | TL language switch ----------------

    public function test_the_login_page_switches_to_tagalog_and_remembers_it(): void
    {
        $this->get('/login')->assertSee('Log in')->assertSee('/lang/fil', false);
        $this->from('/login')->get('/lang/fil')->assertRedirect('/login')->assertCookie('lm-lang', 'fil', false);
        $this->get('/login')->assertSee('Mag-log in')->assertSee('Bagong staff? Magpagawa ng account sa may-ari.');
        $this->withCookie('lm-lang', 'fil')->get('/login')->assertSee('Mag-log in');   // still Tagalog on a later visit
    }

    public function test_staff_screens_and_messages_are_in_tagalog(): void
    {
        Inventory::create(['branch_id' => $this->b2->branch_id, 'item_name' => 'Marinated Chicken', 'stock_qty' => 10, 'update_date' => now()]);
        $this->actingAs($this->staff2)->get('/lang/fil');

        $this->get("/branch/{$this->b2->branch_id}")->assertOk()
            ->assertSee('Itala ang naluto')->assertSee('Bilang ng pera')->assertSee('Ginamit sa pagluluto');
        $this->post('/add-production', ['branch_id' => $this->b2->branch_id, 'chicken_qty' => 4])
            ->assertSessionHas('success', 'Na-save ang naluto. Nabawas ang 4 marinated sa stock.');
        $this->post('/add-production', ['branch_id' => $this->b2->branch_id, 'chicken_qty' => ''])
            ->assertSessionHasErrors(['chicken_qty' => 'Kailangang lagyan ang bilang ng naluto.']);
    }

    public function test_english_stays_the_default(): void
    {
        $this->actingAs($this->staff2)->get("/branch/{$this->b2->branch_id}")->assertOk()
            ->assertSee('Record production')->assertDontSee('Itala ang naluto');
        $this->get('/lang/fil');
        $this->get('/lang/en');
        $this->get("/branch/{$this->b2->branch_id}")->assertSee('Record production');
    }

    public function test_only_english_and_tagalog_can_be_chosen(): void
    {
        $this->get('/lang/xx')->assertNotFound();
        $this->get('/lang/../../etc')->assertNotFound();
    }
}
