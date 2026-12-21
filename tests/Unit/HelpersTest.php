<?php

namespace Tests\Unit;

use App\Models\CashReport;
use App\Models\EodReport;
use App\Models\LoginActivity;
use App\Services\Forecaster;
use App\Services\InventoryService;
use App\Support\Csv;
use PHPUnit\Framework\TestCase;

/** Small building blocks used all over the system: CSV safety, item names, devices, cash and leftovers, forecast ranges. */
class HelpersTest extends TestCase
{
    private function eod(array $a): EodReport
    {
        return (new EodReport())->forceFill($a + ['whole_sold' => 0, 'half_sold' => 0, 'carried_in' => 0, 'wasted' => 0, 'expected_sales' => 0]);
    }

    private function cash(array $a): CashReport
    {
        return (new CashReport())->forceFill($a + ['cash_on_hand' => 0, 'opening_cash' => 0, 'expenses' => 0, 'ewallet_sales' => 0, 'discounts' => 0]);
    }

    // ---------------- CSV export safety ----------------

    public function test_csv_neutralises_a_formula(): void
    {
        $this->assertSame("'=SUM(A1:A9)", Csv::safe('=SUM(A1:A9)'));
    }

    public function test_csv_neutralises_plus_at_and_tab_starts(): void
    {
        $this->assertSame("'+639171234567x", Csv::safe('+639171234567x'));
        $this->assertSame("'@cmd", Csv::safe('@cmd'));
        $this->assertSame("'\tx", Csv::safe("\tx"));
    }

    public function test_csv_keeps_numbers_including_negative_ones(): void
    {
        $this->assertSame('-500', Csv::safe('-500'));
        $this->assertSame(1250.5, Csv::safe(1250.5));
    }

    public function test_csv_keeps_ordinary_text(): void
    {
        $this->assertSame('Calauan Plaza', Csv::safe('Calauan Plaza'));
        $this->assertSame('', Csv::safe(''));
    }

    // ---------------- Item names ----------------

    public function test_item_names_are_trimmed_and_capitalised_the_same_way(): void
    {
        $this->assertSame('Marinated Chicken', InventoryService::normalize('  marinated    CHICKEN '));
        $this->assertSame(InventoryService::normalize('large plastic'), InventoryService::normalize('Large  Plastic'));
    }

    // ---------------- Access log devices ----------------

    public function test_device_names_for_common_browsers(): void
    {
        $this->assertSame('Chrome on Windows', LoginActivity::device('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'));
        $this->assertSame('Edge on Windows', LoginActivity::device('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/131.0 Safari/537.36 Edg/131.0'));
    }

    public function test_device_names_for_phones(): void
    {
        $this->assertSame('Chrome on Android', LoginActivity::device('Mozilla/5.0 (Linux; Android 14; SM-A155F) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'));
        $this->assertSame('Safari on iPhone', LoginActivity::device('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Version/18.1 Mobile/15E148 Safari/604.1'));
    }

    public function test_unknown_device_is_left_empty(): void
    {
        $this->assertNull(LoginActivity::device(''));
    }

    // ---------------- Cash count ----------------

    public function test_cash_variance_needs_both_reports(): void
    {
        $this->assertNull(CashReport::variance(null, $this->cash(['cash_on_hand' => 1500])));
        $this->assertNull(CashReport::variance($this->eod(['expected_sales' => 1000]), null));
    }

    public function test_cash_that_matches_sales_has_no_variance(): void
    {
        // 500 change fund + 1,000 sales in the drawer
        $this->assertEquals(0.0, CashReport::variance($this->eod(['expected_sales' => 1000]), $this->cash(['cash_on_hand' => 1500, 'opening_cash' => 500])));
    }

    public function test_gcash_and_cash_paid_out_count_as_collected(): void
    {
        // 600 in the drawer + 300 GCash + 100 paid for ice = 1,000 collected
        $v = CashReport::variance($this->eod(['expected_sales' => 1000]), $this->cash(['cash_on_hand' => 600, 'ewallet_sales' => 300, 'expenses' => 100]));
        $this->assertEquals(0.0, $v);
    }

    public function test_discounts_lower_what_should_be_collected_and_shortages_show(): void
    {
        $eod = $this->eod(['expected_sales' => 1000]);
        $this->assertEquals(0.0, CashReport::variance($eod, $this->cash(['cash_on_hand' => 940, 'discounts' => 60])));
        $this->assertEquals(-200.0, CashReport::variance($eod, $this->cash(['cash_on_hand' => 800])));
    }

    // ---------------- Leftovers ----------------

    public function test_leftover_is_produced_plus_carried_minus_sold_and_wasted(): void
    {
        // 40 grilled + 3 from yesterday - (30 whole + 6 halves = 33) - 1.5 wasted = 8.5
        $this->assertEquals(8.5, $this->eod(['whole_sold' => 30, 'half_sold' => 6, 'carried_in' => 3, 'wasted' => 1.5])->leftover(40));
        $this->assertEquals(0.0, $this->eod(['whole_sold' => 50])->leftover(40)); // never negative
    }

    // ---------------- Forecast range ----------------

    public function test_forecast_range_surrounds_the_forecast_and_is_never_negative(): void
    {
        $history = [];
        for ($i = 0; $i < 28; $i++) {
            $history[] = 30 + ($i % 7 === 5 ? 15 : 0) + ($i % 3);
        }
        $r = (new Forecaster())->forecast($history, 7);

        $this->assertCount(7, $r['forecast']);
        foreach ($r['forecast'] as $k => $f) {
            $this->assertLessThanOrEqual($f, $r['lower'][$k]);
            $this->assertGreaterThanOrEqual($f, $r['upper'][$k]);
            $this->assertGreaterThanOrEqual(0, $r['lower'][$k]);
        }
    }
}
