<?php

namespace Tests\Unit;

use App\Services\Forecaster;
use PHPUnit\Framework\TestCase;

class ForecasterTest extends TestCase
{
    /** 8 weeks with a busy weekend pattern and slow growth. */
    private function weeklySeries(): array
    {
        $pattern = [1.3, 0.85, 0.9, 0.95, 1.0, 1.15, 1.35];
        $vals = [];
        for ($i = 0; $i < 56; $i++) {
            $vals[] = round((40 + $i * 0.15) * $pattern[$i % 7] + (($i * 7) % 5) - 2);
        }

        return $vals;
    }

    public function test_uses_holt_winters_with_two_weeks_or_more(): void
    {
        $fc = (new Forecaster())->forecast($this->weeklySeries(), 7);

        $this->assertStringStartsWith('Holt-Winters', $fc['method']);
        $this->assertCount(7, $fc['forecast']);
        $this->assertArrayHasKey('gamma', $fc['params']);
    }

    public function test_learns_the_weekday_pattern(): void
    {
        // History ends on index 55 (pattern day 6), so forecast[0] is pattern day 0 (busy) and forecast[1] is day 1 (slow)
        $fc = (new Forecaster())->forecast($this->weeklySeries(), 7)['forecast'];

        $this->assertGreaterThan($fc[1] * 1.3, $fc[0]);
    }

    public function test_beats_the_plain_moving_average_in_the_backtest(): void
    {
        $bt = (new Forecaster())->backtest($this->weeklySeries());

        $this->assertNotNull($bt);
        $this->assertLessThan($bt['baseline_mape'], $bt['mape']);
    }

    public function test_short_histories_fall_back_to_simpler_models(): void
    {
        $f = new Forecaster();

        $this->assertSame("Holt's linear trend", $f->forecast([20, 22, 25, 24, 26], 3)['method']);
        $this->assertSame('Simple average', $f->forecast([10, 12], 3)['method']);
        $this->assertSame([0.0, 0.0], $f->forecast([], 2)['forecast']);
        $this->assertNull($f->backtest([1, 2, 3]));
    }

    public function test_never_forecasts_negative_chickens(): void
    {
        $fc = (new Forecaster())->forecast([30, 25, 20, 15, 10, 5, 2, 1, 0, 0], 14)['forecast'];

        foreach ($fc as $v) {
            $this->assertGreaterThanOrEqual(0, $v);
        }
    }

    public function test_missing_days_are_estimated_not_counted_as_zero(): void
    {
        // Two weeks of 40/day except Saturdays (60). Two days were never reported; one day was closed (recorded 0).
        $byDate = [];
        for ($t = strtotime('2026-11-01'); $t <= strtotime('2026-11-14'); $t = strtotime('+1 day', $t)) {
            $byDate[date('Y-m-d', $t)] = date('w', $t) === '6' ? 60.0 : 40.0;
        }
        unset($byDate['2026-11-07'], $byDate['2026-11-10']);   // Saturday and Tuesday missing
        $byDate['2026-11-11'] = 0.0;                              // closed

        $out = Forecaster::fillGaps($byDate, '2026-11-01', '2026-11-14');

        $this->assertSame(2, $out['filled']);
        $this->assertCount(14, $out['values']);
        $this->assertEquals(60.0, $out['values'][6]);   // missing Saturday -> other Saturdays
        $this->assertEquals(40.0, $out['values'][9]);   // missing Tuesday -> other Tuesdays
        $this->assertEquals(0.0, $out['values'][10]);   // a recorded 0 stays 0
    }
}
