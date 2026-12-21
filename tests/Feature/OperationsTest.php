<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashReport;
use App\Models\Marination;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\EodReport;
use App\Models\Inventory;
use App\Models\InventoryLog;
use App\Models\InventoryRequest;
use App\Models\LoginActivity;
use App\Models\Product;
use App\Models\Production;
use App\Models\Sale;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Services\SummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The panel's recommendations and the review fixes, tested end to end through the web routes. */
class OperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $staff;
    private User $staff2;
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

    private function commissaryQty(string $item): ?int
    {
        return $this->stock($this->b1, $item);
    }

    private function marinate(int $chickens, int $marinade = 1): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->staff)->post('/marinate', ['branch_id' => $this->b1->branch_id, 'chickens' => $chickens, 'marinade_used' => $marinade]);
    }

    private function stock(Branch $b, string $item): ?int
    {
        return Inventory::where('branch_id', $b->branch_id)->where('item_name', $item)->value('stock_qty');
    }

    private function grill(int $qty, ?Branch $b = null): void
    {
        $this->actingAs($this->staff)->post('/add-production', ['branch_id' => ($b ?? $this->b1)->branch_id, 'chicken_qty' => $qty]);
    }

    private function buyForCommissary(string $item, int $qty, float $cost = 180): void
    {
        $this->actingAs($this->owner)->post('/owner/commissary/purchase', [
            'purchase_date' => now()->toDateString(), 'item_name' => $item, 'qty' => $qty, 'unit_cost' => $cost,
        ])->assertRedirect('/owner/commissary');
    }

    // ---------------- Accounts ----------------

    public function test_only_the_owner_creates_staff_accounts(): void
    {
        $this->actingAs($this->staff)->get('/owner/staff')->assertForbidden();
        $this->actingAs($this->staff)->post('/owner/staff', ['name' => 'X'])->assertForbidden();

        $this->actingAs($this->owner)->post('/owner/staff', [
            'name' => 'Juan Dela Cruz', 'username' => 'juan', 'branch_id' => $this->b2->branch_id,
            'password' => 'firstpass1', 'password_confirmation' => 'firstpass1',
        ])->assertRedirect('/owner/staff');

        $juan = User::where('username', 'juan')->firstOrFail();
        $this->assertSame('staff', $juan->role);
        $this->assertSame($this->b2->branch_id, $juan->branch_id);

        auth()->logout();
        $this->post('/login', ['username' => 'juan', 'password' => 'firstpass1'])->assertRedirect("/branch/{$this->b2->branch_id}");
        $this->get("/branch/{$this->b1->branch_id}")->assertForbidden();
    }

    public function test_switched_off_account_cannot_log_in_or_keep_working(): void
    {
        $this->actingAs($this->owner)->post("/owner/staff/{$this->staff->id}", [
            'name' => 'Staff', 'branch_id' => $this->b1->branch_id, 'is_active' => 0,
        ])->assertRedirect('/owner/staff');

        $this->actingAs($this->staff->fresh())->get("/branch/{$this->b1->branch_id}")->assertRedirect('/login');

        auth()->logout();
        $this->post('/login', ['username' => 'staff', 'password' => 'secret123'])->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    public function test_owner_resets_a_password_and_staff_change_their_own(): void
    {
        $this->actingAs($this->owner)->post("/owner/staff/{$this->staff->id}/password", ['password' => 'resetpass1'])->assertRedirect();

        $this->actingAs($this->staff->fresh())->post('/account/password', [
            'current_password' => 'wrongpass', 'password' => 'mynewpass1', 'password_confirmation' => 'mynewpass1',
        ])->assertSessionHasErrors('current_password');

        $this->actingAs($this->staff->fresh())->post('/account/password', [
            'current_password' => 'resetpass1', 'password' => 'mynewpass1', 'password_confirmation' => 'mynewpass1',
        ])->assertSessionHasNoErrors();

        auth()->logout();
        $this->post('/login', ['username' => 'staff', 'password' => 'mynewpass1'])->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_staff_without_a_branch_cannot_open_any_branch(): void
    {
        $nobranch = User::create(['name' => 'Old', 'username' => 'oldstaff', 'password' => 'secret123', 'role' => 'staff']);

        $this->actingAs($nobranch)->get("/branch/{$this->b1->branch_id}")->assertForbidden();
        $this->actingAs($nobranch)->get('/')->assertOk()->assertSee('no branch yet');
    }

    public function test_owner_adds_a_branch(): void
    {
        $this->actingAs($this->owner)->post('/owner/branches', ['branch_name' => 'Bay Laguna', 'location' => 'Bay'])->assertRedirect();
        $this->assertDatabaseHas('branches', ['branch_name' => 'Bay Laguna']);
    }

    // ---------------- Staff inputs inventory, owner verifies ----------------

    public function test_staff_inventory_waits_for_owner_verification(): void
    {
        $this->actingAs($this->staff)->post('/add-inventory', [
            'branch_id' => $this->b1->branch_id, 'item_name' => 'Pouch', 'stock_qty' => 50,
        ])->assertRedirect();

        $this->assertNull($this->stock($this->b1, 'Pouch'), 'stock must not change before approval');
        $req = InventoryRequest::firstOrFail();
        $this->assertSame('pending', $req->status);

        $this->actingAs($this->owner)->post("/owner/verify/{$req->request_id}/approve")->assertRedirect();
        $this->assertSame(50, $this->stock($this->b1, 'Pouch'));

        // Approving twice must not add the stock twice
        $this->actingAs($this->owner)->post("/owner/verify/{$req->request_id}/approve");
        $this->assertSame(50, $this->stock($this->b1, 'Pouch'));
    }

    public function test_rejected_entry_does_not_change_stock(): void
    {
        $this->actingAs($this->staff)->post('/add-inventory', [
            'branch_id' => $this->b1->branch_id, 'item_name' => 'Marinade', 'stock_qty' => 5,
        ]);
        $req = InventoryRequest::firstOrFail();

        $this->actingAs($this->owner)->post("/owner/verify/{$req->request_id}/reject", ['review_note' => 'No receipt']);

        $this->assertNull($this->stock($this->b1, 'Marinade'));
        $this->assertSame('rejected', $req->fresh()->status);
    }

    public function test_owner_inventory_is_added_right_away(): void
    {
        $this->actingAs($this->owner)->post('/add-inventory', [
            'branch_id' => $this->b1->branch_id, 'item_name' => 'charcoal', 'stock_qty' => 8,
        ]);

        $this->assertSame(8, $this->stock($this->b1, 'Charcoal'));
    }

    public function test_using_stock_needs_a_reason_and_records_who(): void
    {
        Inventory::create(['branch_id' => $this->b1->branch_id, 'item_name' => 'Pouch', 'stock_qty' => 20, 'update_date' => now()]);

        $this->actingAs($this->staff)->post('/use-inventory', ['branch_id' => $this->b1->branch_id, 'item_name' => 'Pouch', 'qty_used' => 5])
            ->assertSessionHasErrors('reason');

        $this->actingAs($this->staff)->post('/use-inventory', [
            'branch_id' => $this->b1->branch_id, 'item_name' => 'Pouch', 'qty_used' => 5, 'reason' => 'Damaged',
        ])->assertSessionHasNoErrors();

        $log = InventoryLog::firstOrFail();
        $this->assertSame($this->staff->id, $log->used_by);
        $this->assertSame('Damaged', $log->reason);
        $this->actingAs($this->owner)->get('/owner/verify')->assertSee('Damaged');
    }

    public function test_owner_corrects_stock_after_a_count_and_sets_reorder_level(): void
    {
        Inventory::create(['branch_id' => $this->b1->branch_id, 'item_name' => 'Pouch', 'stock_qty' => 20, 'update_date' => now()]);

        $this->actingAs($this->staff)->post('/inventory/adjust', ['branch_id' => $this->b1->branch_id, 'item_name' => 'Pouch', 'counted' => 1, 'reorder_level' => 1, 'reason' => 'x'])
            ->assertForbidden();

        $this->actingAs($this->owner)->post('/inventory/adjust', [
            'branch_id' => $this->b1->branch_id, 'item_name' => 'Pouch', 'counted' => 17, 'reorder_level' => 60, 'reason' => 'Physical count',
        ])->assertRedirect();

        $row = Inventory::firstOrFail();
        $this->assertSame(17, $row->stock_qty);
        $this->assertSame(60, $row->reorder_level);
        $this->assertSame(20, StockAdjustment::firstOrFail()->old_qty);
    }

    // ---------------- Staff receives production and inventory stock ----------------

    public function test_production_uses_up_marinated_chicken_and_owner_can_undo_it(): void
    {
        Inventory::create(['branch_id' => $this->b1->branch_id, 'item_name' => 'Marinated Chicken', 'stock_qty' => 30, 'update_date' => now()]);

        $this->grill(25);
        $this->assertSame(5, $this->stock($this->b1, 'Marinated Chicken'));
        $this->assertSame($this->staff->id, Production::firstOrFail()->recorded_by);

        // Not enough raw chicken: production is refused and nothing changes
        $this->actingAs($this->staff)->post('/add-production', ['branch_id' => $this->b1->branch_id, 'chicken_qty' => 6])
            ->assertSessionHasErrors('chicken_qty');
        $this->assertSame(5, $this->stock($this->b1, 'Marinated Chicken'));
        $this->assertSame(1, Production::count());

        // Only the owner can remove an entry; the raw chicken goes back
        $p = Production::firstOrFail();
        $this->actingAs($this->staff)->post("/production/{$p->production_id}/delete")->assertForbidden();
        $this->actingAs($this->owner)->post("/production/{$p->production_id}/delete")->assertRedirect();
        $this->assertSame(30, $this->stock($this->b1, 'Marinated Chicken'));
        $this->assertSame(0, InventoryLog::count());
    }

    public function test_commissary_marinates_fresh_chicken_with_marinade(): void
    {
        $this->marinate(10)->assertSessionHasErrors('chickens');          // nothing bought yet

        $this->buyForCommissary('Fresh Chicken', 50, 180);
        $this->buyForCommissary('Marinade', 6, 90);
        $this->marinate(45, 5)->assertRedirect();

        $this->assertSame(5, $this->commissaryQty('Fresh Chicken'));
        $this->assertSame(1, $this->commissaryQty('Marinade'));
        $this->assertSame(45, $this->commissaryQty('Marinated Chicken'));
        $this->assertEquals(190.0, Inventory::where('branch_id', $this->b1->branch_id)->where('item_name', 'Marinated Chicken')->value('avg_unit_cost'));
        $this->assertSame(45, Marination::firstOrFail()->chickens);

        // Not more than is in stock, and only at the commissary
        $this->marinate(6)->assertSessionHasErrors('chickens');
        $this->actingAs($this->staff2)->post('/marinate', ['branch_id' => $this->b2->branch_id, 'chickens' => 1, 'marinade_used' => 0])->assertForbidden();
        $this->actingAs($this->staff)->post('/marinate', ['branch_id' => $this->b2->branch_id, 'chickens' => 1, 'marinade_used' => 0])->assertForbidden();

        // The commissary grills from its own marinated stock
        $this->grill(20);
        $this->assertSame(25, $this->commissaryQty('Marinated Chicken'));

        // Marinating and sending are transfers, not cost of goods: only the 20 grilled count
        $cogs = collect(app(SummaryService::class)->build(null, 7)['comp'])->firstWhere('id', $this->b1->branch_id)['cogs'] ?? null;
        if ($cogs !== null) {
            $this->assertEquals(20 * 190.0, $cogs);
        }
    }

    public function test_delivery_sends_marinated_chicken_and_staff_confirm_what_arrived(): void
    {
        // Nothing marinated yet: refused
        $this->actingAs($this->owner)->post('/owner/deliveries/dispatch', [
            'branch_id' => $this->b2->branch_id, 'delivery_date' => now()->toDateString(), 'raw_qty' => 40,
        ])->assertSessionHasErrors('raw_qty');
        $this->assertSame(0, Delivery::count());

        $this->buyForCommissary('Fresh Chicken', 100, 185);
        $this->buyForCommissary('Marinade', 12, 90);
        $this->buyForCommissary('Pouch', 50, 3);
        $this->marinate(100, 11);

        // The commissary does not deliver to itself
        $this->actingAs($this->owner)->post('/owner/deliveries/dispatch', [
            'branch_id' => $this->b1->branch_id, 'delivery_date' => now()->toDateString(), 'raw_qty' => 10,
        ])->assertSessionHasErrors('branch_id');

        $this->actingAs($this->owner)->post('/owner/deliveries/dispatch', [
            'branch_id' => $this->b2->branch_id, 'delivery_date' => now()->toDateString(), 'raw_qty' => 40,
            'extra' => [['item' => 'pouch', 'qty' => 20], ['item' => '', 'qty' => null]],
        ])->assertRedirect('/owner/deliveries');

        $this->assertSame(60, $this->commissaryQty('Marinated Chicken'));
        $this->assertSame(30, $this->commissaryQty('Pouch'));

        $delivery = Delivery::firstOrFail();
        $chk = DeliveryItem::where('item_name', 'Marinated Chicken')->firstOrFail();
        $pouch = DeliveryItem::where('item_name', 'Pouch')->firstOrFail();
        $this->assertNull($this->stock($this->b2, 'Marinated Chicken'));

        // Two chickens short on arrival
        $this->actingAs($this->staff2)->post("/deliveries/{$delivery->delivery_id}/receive", [
            'received' => [$chk->delivery_item_id => 38, $pouch->delivery_item_id => 20],
        ])->assertRedirect();

        $this->assertSame(38, $this->stock($this->b2, 'Marinated Chicken'));
        $this->assertSame(20, $this->stock($this->b2, 'Pouch'));
        $this->assertSame('received', $delivery->fresh()->status);

        // Receiving again does nothing; the branch grills from what it received
        $this->actingAs($this->staff2)->post("/deliveries/{$delivery->delivery_id}/receive", ['received' => [$chk->delivery_item_id => 38]]);
        $this->assertSame(38, $this->stock($this->b2, 'Marinated Chicken'));
        $this->actingAs($this->staff2)->post('/add-production', ['branch_id' => $this->b2->branch_id, 'chicken_qty' => 30]);
        $this->assertSame(8, $this->stock($this->b2, 'Marinated Chicken'));
    }

    public function test_cancelled_delivery_returns_to_the_commissary(): void
    {
        $this->buyForCommissary('Fresh Chicken', 50);
        $this->buyForCommissary('Marinade', 6);
        $this->marinate(50, 6);
        $this->actingAs($this->owner)->post('/owner/deliveries/dispatch', [
            'branch_id' => $this->b2->branch_id, 'delivery_date' => now()->toDateString(), 'raw_qty' => 30,
        ]);
        $d = Delivery::firstOrFail();
        $this->assertSame(20, $this->commissaryQty('Marinated Chicken'));

        $this->actingAs($this->owner)->post("/owner/deliveries/{$d->delivery_id}/cancel")->assertRedirect();

        $this->assertSame('cancelled', $d->fresh()->status);
        $this->assertSame(50, $this->commissaryQty('Marinated Chicken'));
        $this->assertSame(0, InventoryLog::where('reason', 'Sent to branch')->count());
        $this->actingAs($this->staff2)->post("/deliveries/{$d->delivery_id}/receive", ['received' => [1 => 30]]);
        $this->assertNull($this->stock($this->b2, 'Marinated Chicken'));
    }

    public function test_commissary_purchase_keeps_a_weighted_average_cost(): void
    {
        $this->buyForCommissary('Fresh Chicken', 100, 180);
        $this->buyForCommissary('Fresh Chicken', 100, 200);

        $row = Inventory::where('branch_id', $this->b1->branch_id)->where('item_name', 'Fresh Chicken')->firstOrFail();
        $this->assertSame(200, $row->stock_qty);
        $this->assertEquals(190.0, $row->avg_unit_cost);

        // Marinated chicken can't be bought; it is made by marinating
        $this->actingAs($this->owner)->post('/owner/commissary/purchase', [
            'purchase_date' => now()->toDateString(), 'item_name' => 'Marinated Chicken', 'qty' => 5, 'unit_cost' => 1,
        ])->assertSessionHasErrors('item_name');
    }

    public function test_which_items_each_branch_staff_can_add(): void
    {
        $add = fn (User $u, Branch $b, string $item) => $this->actingAs($u)->post('/add-inventory', [
            'branch_id' => $b->branch_id, 'item_name' => $item, 'stock_qty' => 5, 'note' => 'test',
        ]);

        // Commissary staff: fresh chicken and marinade yes, marinated chicken no
        $add($this->staff, $this->b1, 'Fresh Chicken')->assertSessionHasNoErrors();
        $add($this->staff, $this->b1, 'Marinade')->assertSessionHasNoErrors();
        $add($this->staff, $this->b1, 'Marinated Chicken')->assertSessionHasErrors('item_name');

        // Other branches: none of the chicken or marinade (those come by delivery)
        foreach (['Fresh Chicken', 'Marinade', 'Marinated Chicken'] as $item) {
            $add($this->staff2, $this->b2, $item)->assertSessionHasErrors('item_name');
        }
        $add($this->staff2, $this->b2, 'Pouch')->assertSessionHasNoErrors();

        $this->actingAs($this->staff2)->get("/branch/{$this->b2->branch_id}")->assertOk()->assertDontSee('<option value="Marinade"', false);
        $this->actingAs($this->staff)->get("/branch/{$this->b1->branch_id}")->assertOk()->assertSee('Marinate chicken');
    }

    // ---------------- EOD and cash ----------------

    public function test_end_of_day_uses_current_prices_and_can_be_corrected(): void
    {
        $this->grill(15);

        // Migration seeds Whole 350 / Half 180
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 10, 'half_sold' => 4])
            ->assertSessionHasNoErrors();
        $this->assertEquals(10 * 350 + 4 * 180, Sale::sum('total_amount'));

        // Re-submitting the same day replaces the sales instead of adding to them
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 9, 'half_sold' => 2]);
        $this->assertEquals(9 * 350 + 2 * 180, Sale::sum('total_amount'));
        $this->assertSame(1, EodReport::count());
    }

    public function test_end_of_day_cannot_sell_more_than_was_available(): void
    {
        $this->grill(10);

        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 900, 'half_sold' => 0])
            ->assertSessionHasErrors('whole_sold');
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 8, 'half_sold' => 0, 'wasted' => 3])
            ->assertSessionHasErrors('whole_sold');
        $this->assertSame(0, EodReport::count());

        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 8, 'half_sold' => 2, 'wasted' => 1])
            ->assertSessionHasNoErrors();
    }

    public function test_leftovers_carry_over_to_the_next_day(): void
    {
        $yesterday = now()->subDay()->toDateString();
        Production::create(['branch_id' => $this->b1->branch_id, 'production_date' => $yesterday, 'actual_quantity' => 20]);
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'report_date' => $yesterday,
            'whole_sold' => 15, 'half_sold' => 0, 'wasted' => 1])->assertSessionHasNoErrors();

        // 4 left over from yesterday + 10 grilled today = 14 available
        $this->grill(10);
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 14, 'half_sold' => 0])
            ->assertSessionHasNoErrors();
        $this->assertEquals(4.0, EodReport::whereDate('report_date', now())->value('carried_in'));
    }

    public function test_staff_can_only_backdate_one_day_but_the_owner_can_fill_older_gaps(): void
    {
        $old = now()->subDays(5)->toDateString();
        Production::create(['branch_id' => $this->b1->branch_id, 'production_date' => $old, 'actual_quantity' => 20]);

        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'report_date' => $old, 'whole_sold' => 5, 'half_sold' => 0])
            ->assertSessionHasErrors('report_date');

        $this->actingAs($this->owner)->post('/eod', ['branch_id' => $this->b1->branch_id, 'report_date' => $old, 'whole_sold' => 5, 'half_sold' => 0])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, EodReport::whereDate('report_date', $old)->count());
    }

    public function test_cash_count_includes_change_fund_gcash_and_discounts(): void
    {
        $this->grill(5);
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 4, 'half_sold' => 0]); // 1400

        // 1400 expected - 70 senior discount = 1330 due. Drawer: 500 change fund + 830 cash; 400 via GCash; 100 paid out.
        $this->actingAs($this->staff)->post('/cash', [
            'branch_id' => $this->b1->branch_id, 'cash_on_hand' => 1330, 'opening_cash' => 500,
            'ewallet_sales' => 400, 'discounts' => 70, 'expenses' => 100,
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'Cash matches'));

        $this->actingAs($this->staff)->post('/cash', [
            'branch_id' => $this->b1->branch_id, 'cash_on_hand' => 1230, 'opening_cash' => 500,
            'ewallet_sales' => 400, 'discounts' => 70, 'expenses' => 100,
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'Short by ₱100.00'));
        $this->assertSame(1, CashReport::count());
    }

    // ---------------- Pricing, access, summary ----------------

    public function test_owner_sets_whole_and_half_prices_with_history(): void
    {
        $this->actingAs($this->owner)->post('/owner/pricing', ['price' => ['whole' => 380, 'half' => 195]])->assertRedirect();

        $this->assertSame(['whole' => 380.0, 'half' => 195.0], Product::prices());
        $this->assertSame(2, \App\Models\PriceHistory::count());

        $this->actingAs($this->owner)->post('/owner/pricing', ['price' => ['whole' => 300, 'half' => 320]])
            ->assertSessionHasErrors('price.half');
    }

    public function test_staff_are_limited_to_their_branch_and_cannot_open_owner_pages(): void
    {
        $this->actingAs($this->staff)->get("/branch/{$this->b1->branch_id}")->assertOk();
        $this->actingAs($this->staff)->get("/branch/{$this->b2->branch_id}")->assertForbidden();
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b2->branch_id, 'whole_sold' => 1, 'half_sold' => 0])->assertForbidden();

        foreach (['/summary', '/summary/export', '/owner/verify', '/owner/pricing', '/owner/deliveries', '/owner/commissary', '/owner/staff'] as $url) {
            $this->actingAs($this->staff)->get($url)->assertForbidden();
        }
    }

    public function test_sell_through_ignores_days_without_an_end_of_day_count(): void
    {
        // 30 days of production before EOD existed, then one day with production and EOD
        for ($i = 40; $i > 10; $i--) {
            Production::create(['branch_id' => $this->b1->branch_id, 'production_date' => now()->subDays($i)->toDateString(), 'actual_quantity' => 40]);
        }
        $this->grill(20);
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 18, 'half_sold' => 0]);

        $comp = collect(app(SummaryService::class)->build(null, 60)['comp'])->firstWhere('id', $this->b1->branch_id);
        $this->assertEquals(90.0, $comp['sell_through']);
    }

    public function test_owner_pages_render_and_export(): void
    {
        $this->actingAs($this->owner)->post('/owner/deliveries/schedule', [
            'branch_id' => $this->b1->branch_id, 'days' => [1, 3, 5], 'delivery_time' => '06:00',
        ]);
        $this->grill(5);
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 3, 'half_sold' => 1]);
        $this->buyForCommissary('Fresh Chicken', 20);

        foreach (['/summary', '/summary?branch=' . $this->b1->branch_id . '&days=7', '/summary?days=0', '/owner/verify', '/owner/pricing',
                  '/owner/deliveries', '/owner/commissary', '/owner/staff', '/account/password', "/branch/{$this->b1->branch_id}",
                  "/branch/{$this->b1->branch_id}?date=" . now()->subDays(3)->toDateString()] as $url) {
            $this->actingAs($this->owner)->get($url)->assertOk();
        }
        $this->actingAs($this->owner)->get('/owner/deliveries')->assertSee('Mon, Wed, Fri');

        $csv = $this->actingAs($this->owner)->get('/summary/export?type=eod&days=30');
        $csv->assertOk();
        $this->assertStringContainsString('Expected sales', $csv->streamedContent());
    }

    // ---------------- Deleting accounts, access log, clock ----------------

    public function test_account_with_no_records_is_removed_completely(): void
    {
        $this->actingAs($this->owner)->post('/owner/staff', [
            'name' => 'Mistake', 'username' => 'mistake', 'branch_id' => $this->b1->branch_id,
            'password' => 'firstpass1', 'password_confirmation' => 'firstpass1',
        ]);
        $u = User::where('username', 'mistake')->firstOrFail();

        // The username must be typed to confirm
        $this->actingAs($this->owner)->post("/owner/staff/{$u->id}/delete", ['confirm_username' => 'wrong'])
            ->assertSessionHasErrors('confirm_username');
        $this->assertNotNull(User::find($u->id));

        $this->actingAs($this->owner)->post("/owner/staff/{$u->id}/delete", ['confirm_username' => 'mistake'])->assertRedirect('/owner/staff');

        $this->assertNull(User::withTrashed()->find($u->id));
        $this->assertTrue(LoginActivity::where('username', 'mistake')->where('event', 'deleted')->exists(), 'the log keeps the username');
    }

    public function test_deleted_account_with_records_keeps_its_name_on_records_and_cannot_log_in(): void
    {
        $this->grill(5);
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 3, 'half_sold' => 0]);

        $this->actingAs($this->owner)->post("/owner/staff/{$this->staff->id}/delete", ['confirm_username' => 'staff'])->assertRedirect();

        $this->assertSoftDeleted('users', ['id' => $this->staff->id]);
        $this->assertSame('Staff', EodReport::firstOrFail()->submitter?->name, 'records still show who made them');
        $this->assertSame('Staff', Production::firstOrFail()->recorder?->name);

        auth()->logout();
        $this->post('/login', ['username' => 'staff', 'password' => 'secret123'])->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->assertSame('Account is deleted', LoginActivity::where('event', 'blocked')->latest('activity_id')->value('detail'));

        // Restore brings it back switched off
        $this->actingAs($this->owner)->post("/owner/staff/{$this->staff->id}/restore")->assertRedirect();
        $back = User::findOrFail($this->staff->id);
        $this->assertFalse($back->is_active);
    }

    public function test_owner_accounts_cannot_be_deleted_and_staff_cannot_delete(): void
    {
        $this->actingAs($this->owner)->post("/owner/staff/{$this->owner->id}/delete", ['confirm_username' => 'owner'])->assertForbidden();
        $this->actingAs($this->staff)->post("/owner/staff/{$this->staff->id}/delete", ['confirm_username' => 'staff'])->assertForbidden();
        $this->assertNotNull(User::find($this->owner->id));
        $this->assertNotNull(User::find($this->staff->id));
    }

    public function test_access_log_records_logins_failures_and_logouts(): void
    {
        $this->post('/login', ['username' => 'staff', 'password' => 'nope'])->assertSessionHasErrors();
        $this->post('/login', ['username' => 'ghost', 'password' => 'nope']);
        $this->post('/login', ['username' => 'staff', 'password' => 'secret123'])->assertRedirect();
        $this->post('/logout')->assertRedirect('/login');

        $this->assertSame(['failed', 'failed', 'login', 'logout'], LoginActivity::orderBy('activity_id')->pluck('event')->all());
        $this->assertNull(LoginActivity::where('username', 'ghost')->value('user_id'));
        $this->assertNotNull($this->staff->fresh()->last_login_at);

        // Switched-off account with the right password is logged as blocked
        $this->staff->update(['is_active' => false]);
        $this->post('/login', ['username' => 'staff', 'password' => 'secret123']);
        $this->assertSame('blocked', LoginActivity::latest('activity_id')->value('event'));

        // Only the owner sees the log
        $this->actingAs($this->owner)->get('/owner/staff?user=' . $this->staff->id . '&days=7')->assertOk()->assertSee('Failed log-in')->assertSee('Logged in');
        $this->actingAs($this->staff->fresh())->get('/owner/staff')->assertRedirect('/login'); // switched off: logged out
    }

    public function test_clock_shows_on_every_page(): void
    {
        $this->get('/login')->assertSee('live-clock', false)->assertSee('data-server-ms', false);
        foreach (['/', "/branch/{$this->b1->branch_id}", '/account/password'] as $url) {
            $this->actingAs($this->staff)->get($url)->assertSee('live-clock', false);
        }
        foreach (['/summary', '/owner/staff', '/owner/verify'] as $url) {
            $this->actingAs($this->owner)->get($url)->assertSee('live-clock', false);
        }
    }

    public function test_mark_as_reviewed_clears_the_access_log_badge_but_keeps_the_entries(): void
    {
        $this->post('/login', ['username' => 'nobody', 'password' => 'x']);
        $this->post('/login', ['username' => 'staff', 'password' => 'wrong']);

        $this->actingAs($this->owner)->get('/owner/staff')->assertSee('Mark as reviewed (2)');

        $this->actingAs($this->owner)->post('/owner/staff/access/reviewed')->assertRedirect('/owner/staff#access');
        $this->actingAs($this->owner)->get('/owner/staff')->assertDontSee('Mark as reviewed')->assertSee('No new failed or blocked log-ins');
        $this->assertSame(2, LoginActivity::where('event', 'failed')->count(), 'entries are kept');

        // A new failed attempt brings the badge back
        auth()->logout();
        $this->travel(1)->minutes();
        $this->post('/login', ['username' => 'staff', 'password' => 'wrong-again']);
        $this->actingAs($this->owner)->get('/owner/staff')->assertSee('Mark as reviewed (1)');
    }

    public function test_owner_clears_the_access_log_with_confirmation(): void
    {
        LoginActivity::create(['username' => 'old', 'event' => 'login', 'created_at' => now()->subDays(40)]);
        LoginActivity::create(['username' => 'new', 'event' => 'login', 'created_at' => now()->subDay()]);

        $this->actingAs($this->owner)->post('/owner/staff/access/clear', ['older_than' => 30, 'confirm' => 'clear'])
            ->assertSessionHasErrors('confirm');
        $this->assertSame(2, LoginActivity::count());

        $this->actingAs($this->owner)->post('/owner/staff/access/clear', ['older_than' => 30, 'confirm' => 'CLEAR'])->assertRedirect();
        $this->assertFalse(LoginActivity::where('username', 'old')->exists());
        $this->assertTrue(LoginActivity::where('username', 'new')->exists());
        $this->assertSame('Deleted 1 entry (older than 30 days) by Owner', LoginActivity::where('event', 'cleared')->value('detail'));

        $this->actingAs($this->owner)->post('/owner/staff/access/clear', ['older_than' => 0, 'confirm' => 'CLEAR']);
        $this->assertSame(['cleared', 'cleared'], LoginActivity::orderBy('activity_id')->pluck('event')->all(), 'only the "log cleared" notes are left, both of them');

        $this->actingAs($this->staff)->post('/owner/staff/access/clear', ['older_than' => 0, 'confirm' => 'CLEAR'])->assertForbidden();
    }

    public function test_access_log_can_be_exported_and_printed(): void
    {
        $this->post('/login', ['username' => 'staff', 'password' => 'secret123']);
        $this->post('/logout');

        $csv = $this->actingAs($this->owner)->get('/owner/staff/access/export?user=' . $this->staff->id . '&days=7');
        $csv->assertOk();
        $body = $csv->streamedContent();
        $this->assertStringContainsString('What happened', $body);
        $this->assertStringContainsString('Logged in', $body);
        $this->assertStringContainsString('Logged out', $body);

        $this->actingAs($this->owner)->get('/owner/staff/access/print?event=login')->assertOk()
            ->assertSee('Access log')->assertSee('Logged in')->assertDontSee('Logged out');

        $this->actingAs($this->staff)->get('/owner/staff/access/export')->assertForbidden();
        $this->actingAs($this->staff)->get('/owner/staff/access/print')->assertForbidden();
    }

    public function test_dark_mode_switch_is_on_every_page(): void
    {
        $this->get('/login')->assertSee('theme-switch', false)->assertSee('lm-theme', false);
        $this->actingAs($this->staff)->get("/branch/{$this->b1->branch_id}")->assertSee('data-theme-set="dark"', false);
        $this->actingAs($this->owner)->get('/summary')->assertSee('data-theme-set="light"', false);
    }

    public function test_owner_clears_a_date_range_with_or_without_times(): void
    {
        $at = fn (string $dt) => LoginActivity::create(['username' => 'u', 'event' => 'login', 'created_at' => \Carbon\Carbon::parse($dt)]);
        $at('2026-12-10 08:00'); $at('2026-12-15 06:00'); $at('2026-12-15 18:00'); $at('2026-12-15 23:30');
        $at('2026-12-16 09:00'); $at('2026-12-18 12:00');

        // Without times: the whole days Dec 15 to Dec 16 (4 entries)
        $this->actingAs($this->owner)->getJson('/owner/staff/access/clear-preview?mode=range&from_date=2026-12-15&to_date=2026-12-16')
            ->assertOk()->assertJson(['count' => 4]);
        $this->actingAs($this->owner)->post('/owner/staff/access/clear', [
            'mode' => 'range', 'from_date' => '2026-12-15', 'to_date' => '2026-12-16', 'confirm' => 'CLEAR',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-10 08:00', '2026-12-18 12:00'],
            LoginActivity::where('event', 'login')->orderBy('created_at')->get()->map(fn ($l) => $l->created_at->format('Y-m-d H:i'))->all());
        $this->assertStringContainsString('Deleted 4 entries (from Dec 15, 2026 12:00 AM to Dec 16, 2026 11:59 PM)',
            LoginActivity::where('event', 'cleared')->value('detail'));
    }

    public function test_clearing_with_times_deletes_only_up_to_that_time(): void
    {
        $at = fn (string $dt) => LoginActivity::create(['username' => 'u', 'event' => 'login', 'created_at' => \Carbon\Carbon::parse($dt)]);
        $at('2026-12-20 05:59'); $at('2026-12-20 06:00'); $at('2026-12-20 12:30'); $at('2026-12-20 12:31'); $at('2026-12-20 20:00');

        // 6:00 AM up to 12:30 PM (the whole 12:30 minute is included)
        $this->actingAs($this->owner)->post('/owner/staff/access/clear', [
            'mode' => 'range', 'from_date' => '2026-12-20', 'from_time' => '06:00', 'to_date' => '2026-12-20', 'to_time' => '12:30', 'confirm' => 'CLEAR',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['05:59', '12:31', '20:00'],
            LoginActivity::where('event', 'login')->orderBy('created_at')->get()->map(fn ($l) => $l->created_at->format('H:i'))->all());

        // Only a "to" time: from the start of the first day up to that time
        $this->actingAs($this->owner)->post('/owner/staff/access/clear', [
            'mode' => 'range', 'from_date' => '2026-12-20', 'to_date' => '2026-12-20', 'to_time' => '13:00', 'confirm' => 'CLEAR',
        ]);
        $this->assertSame(['20:00'], LoginActivity::where('event', 'login')->get()->map(fn ($l) => $l->created_at->format('H:i'))->all());

        // End before start is refused
        $this->actingAs($this->owner)->post('/owner/staff/access/clear', [
            'mode' => 'range', 'from_date' => '2026-12-20', 'from_time' => '21:00', 'to_date' => '2026-12-20', 'to_time' => '08:00', 'confirm' => 'CLEAR',
        ])->assertSessionHasErrors('to_time');
        $this->actingAs($this->owner)->post('/owner/staff/access/clear', [
            'mode' => 'range', 'from_date' => '2026-12-20', 'to_date' => '2026-12-19', 'confirm' => 'CLEAR',
        ])->assertSessionHasErrors('to_date');
    }

    public function test_log_cleared_notes_can_never_be_deleted(): void
    {
        LoginActivity::create(['username' => 'u', 'event' => 'login', 'created_at' => now()->subDays(100)]);
        $this->actingAs($this->owner)->post('/owner/staff/access/clear', ['mode' => 'age', 'older_than' => 90, 'confirm' => 'CLEAR']);
        $this->actingAs($this->owner)->post('/owner/staff/access/clear', ['mode' => 'age', 'older_than' => 0, 'confirm' => 'CLEAR']);
        $this->actingAs($this->owner)->post('/owner/staff/access/clear', [
            'mode' => 'range', 'from_date' => now()->subYear()->toDateString(), 'to_date' => now()->toDateString(), 'confirm' => 'CLEAR',
        ]);

        $this->assertSame(3, LoginActivity::where('event', 'cleared')->count(), 'every clear stays visible');
        $this->assertSame(0, LoginActivity::where('event', '!=', 'cleared')->count());
        $this->actingAs($this->owner)->get('/owner/staff')->assertSee('Log cleared');
    }

    public function test_only_wrong_passwords_count_towards_the_login_limit(): void
    {
        // Many correct log-ins in a row (e.g. a shared counter computer) are never blocked
        for ($i = 0; $i < 8; $i++) {
            $this->post('/login', ['username' => 'staff', 'password' => 'secret123'])->assertRedirect("/branch/{$this->b1->branch_id}");
            $this->post('/logout');
        }

        // 5 wrong passwords, then that username must wait
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['username' => 'staff', 'password' => 'nope']);
        }
        $this->post('/login', ['username' => 'staff', 'password' => 'secret123'])
            ->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->assertStringContainsString('Too many wrong passwords', LoginActivity::latest('activity_id')->value('detail'));

        // Other usernames are not affected
        $this->post('/login', ['username' => 'owner', 'password' => 'secret123'])->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_receiving_more_than_was_sent_is_refused(): void
    {
        $this->buyForCommissary('Fresh Chicken', 50);
        $this->buyForCommissary('Marinade', 6);
        $this->marinate(50, 6);
        $this->actingAs($this->owner)->post('/owner/deliveries/dispatch', [
            'branch_id' => $this->b2->branch_id, 'delivery_date' => now()->toDateString(), 'raw_qty' => 20,
        ]);
        $d = Delivery::firstOrFail();
        $item = DeliveryItem::firstOrFail();

        $this->actingAs($this->staff2)->post("/deliveries/{$d->delivery_id}/receive", ['received' => [$item->delivery_item_id => 500]])
            ->assertSessionHasErrors('received');
        $this->assertSame('in_transit', $d->fresh()->status);
        $this->assertNull($this->stock($this->b2, 'Marinated Chicken'));
    }

    public function test_production_cannot_be_removed_if_the_end_of_day_count_needs_it(): void
    {
        $this->grill(10);
        $this->actingAs($this->staff)->post('/eod', ['branch_id' => $this->b1->branch_id, 'whole_sold' => 8, 'half_sold' => 0]);
        $p = Production::firstOrFail();

        $this->actingAs($this->owner)->post("/production/{$p->production_id}/delete")->assertSessionHasErrors('chicken_qty');
        $this->assertNotNull(Production::find($p->production_id));
    }

    public function test_csv_exports_neutralise_excel_formulas(): void
    {
        $this->post('/login', ['username' => '=HYPERLINK("http://evil.example","x")', 'password' => 'x']);
        $csv = $this->actingAs($this->owner)->get('/owner/staff/access/export?days=0')->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv); // the cell starts with an apostrophe, so Excel shows text
        $this->assertDoesNotMatchRegularExpression('/(^|,)"?=HYPERLINK/m', $csv);
    }

}
