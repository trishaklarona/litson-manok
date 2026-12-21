<?php

namespace App\Services;

/**
 * Predictive algorithm: Holt-Winters exponential smoothing (additive, damped trend,
 * weekly seasonality).
 *
 *   level_t  = a (y_t - season_{t-m}) + (1 - a)(level_{t-1} + phi * trend_{t-1})
 *   trend_t  = b (level_t - level_{t-1}) + (1 - b) phi * trend_{t-1}
 *   season_t = g (y_t - level_t) + (1 - g) season_{t-m}
 *   forecast_{t+k} = level_t + (phi + phi^2 + ... + phi^k) trend_t + season_{t+k-m}
 *
 * a (alpha), b (beta) and g (gamma) are picked automatically by grid search: the
 * combination with the smallest one-step-ahead squared error on the history wins.
 *
 * Which model is used depends on how much history there is:
 *   14+ days -> Holt-Winters (level + trend + day-of-week pattern)
 *    4-13    -> Holt (level + trend)
 *    1-3     -> simple average
 */
class Forecaster
{
    public const SEASON = 7;
    private const PHI = 0.9; // trend damping, keeps long forecasts from running away

    private const ALPHAS = [0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.7, 0.8];
    private const BETAS = [0.01, 0.05, 0.1, 0.2, 0.3];
    private const GAMMAS = [0.05, 0.1, 0.2, 0.3, 0.5];

    /**
     * @param  float[] $vals    daily history, oldest first, no gaps
     * @param  int     $horizon days to forecast
     * @return array{method:string, params:array, forecast:float[], lower:float[], upper:float[], rmse:float}
     */
    public function forecast(array $vals, int $horizon): array
    {
        $vals = array_values(array_map('floatval', $vals));
        $n = count($vals);

        if ($n === 0) {
            return $this->result('No data', [], array_fill(0, $horizon, 0.0), 0.0);
        }

        if ($n < 4) {
            $mean = array_sum($vals) / $n;
            $rmse = $n > 1 ? $this->std($vals) : 0.0;

            return $this->result('Simple average', [], array_fill(0, $horizon, $mean), $rmse);
        }

        $seasonal = $n >= 2 * self::SEASON;
        $best = null;

        foreach (self::ALPHAS as $a) {
            foreach (self::BETAS as $b) {
                foreach ($seasonal ? self::GAMMAS : [0.0] as $g) {
                    $fit = $this->run($vals, $a, $b, $g, $seasonal, $horizon);
                    if ($best === null || $fit['sse'] < $best['sse']) {
                        $best = $fit + ['a' => $a, 'b' => $b, 'g' => $g];
                    }
                }
            }
        }

        $params = ['alpha' => $best['a'], 'beta' => $best['b']];
        if ($seasonal) {
            $params['gamma'] = $best['g'];
        }

        return $this->result(
            $seasonal ? 'Holt-Winters (weekly seasonality)' : "Holt's linear trend",
            $params,
            $best['forecast'],
            $best['rmse']
        );
    }

    /**
     * Turns recorded values into one value per calendar day, oldest first.
     * A day with no record (e.g. staff forgot the end-of-day count) is NOT treated as zero sales:
     * it gets the average of the same weekday on recorded days (or the overall average).
     * A recorded 0 (store closed) stays 0.
     *
     * @param  array<string,float> $byDate 'Y-m-d' => value, only days that were recorded
     * @return array{values: float[], dates: string[], filled: int}
     */
    public static function fillGaps(array $byDate, string $first, string $last): array
    {
        if (!$byDate) {
            return ['values' => [], 'dates' => [], 'filled' => 0];
        }

        $sum = array_fill(0, 7, 0.0);
        $cnt = array_fill(0, 7, 0);
        foreach ($byDate as $date => $v) {
            $dow = (int) date('w', strtotime($date));
            $sum[$dow] += $v;
            $cnt[$dow]++;
        }
        $overall = array_sum($byDate) / count($byDate);

        $values = $dates = [];
        $filled = 0;
        for ($t = strtotime($first); $t <= strtotime($last); $t = strtotime('+1 day', $t)) {
            $d = date('Y-m-d', $t);
            $dates[] = $d;
            if (array_key_exists($d, $byDate)) {
                $values[] = (float) $byDate[$d];
            } else {
                $dow = (int) date('w', $t);
                $values[] = $cnt[$dow] ? $sum[$dow] / $cnt[$dow] : $overall;
                $filled++;
            }
        }

        return ['values' => $values, 'dates' => $dates, 'filled' => $filled];
    }

    /**
     * Backtest: hide the last $holdout days, forecast them from the rest, and compare.
     * Also scores the old method (flat average of the last 7 days) as a baseline.
     *
     * @return array{mape:?float, mae:float, baseline_mape:?float, baseline_mae:float, days:int}|null
     */
    public function backtest(array $vals, int $holdout = 7): ?array
    {
        $vals = array_values(array_map('floatval', $vals));
        if (count($vals) < $holdout + 14) {
            return null; // not enough history for a fair test
        }

        $train = array_slice($vals, 0, -$holdout);
        $test = array_slice($vals, -$holdout);

        $model = $this->forecast($train, $holdout)['forecast'];
        $base = array_sum(array_slice($train, -7)) / 7;
        $baseline = array_fill(0, $holdout, $base);

        return [
            'mape' => $this->mape($test, $model),
            'mae' => round($this->mae($test, $model), 1),
            'baseline_mape' => $this->mape($test, $baseline),
            'baseline_mae' => round($this->mae($test, $baseline), 1),
            'days' => $holdout,
        ];
    }

    /** One pass of the smoothing equations for one set of parameters. */
    private function run(array $y, float $a, float $b, float $g, bool $seasonal, int $horizon): array
    {
        $n = count($y);
        $m = self::SEASON;
        $phi = self::PHI;

        if ($seasonal) {
            $first = array_sum(array_slice($y, 0, $m)) / $m;
            $second = array_sum(array_slice($y, $m, $m)) / $m;
            $level = $first;
            $trend = ($second - $first) / $m;
            $season = array_map(fn ($v) => $v - $first, array_slice($y, 0, $m));
            $start = $m; // the first week only sets up the starting values
        } else {
            $level = $y[1];
            $trend = $y[1] - $y[0];
            $season = array_fill(0, $m, 0.0);
            $start = 2; // the first two days only set up the starting values
        }

        $sse = 0.0;
        $count = 0;

        for ($t = $start; $t < $n; $t++) {
            $s = $season[$t % $m];
            $predicted = $level + $phi * $trend + $s;
            $err = $y[$t] - $predicted;
            $sse += $err * $err;
            $count++;

            $newLevel = $a * ($y[$t] - $s) + (1 - $a) * ($level + $phi * $trend);
            $trend = $b * ($newLevel - $level) + (1 - $b) * $phi * $trend;
            $level = $newLevel;
            if ($seasonal) {
                $season[$t % $m] = $g * ($y[$t] - $level) + (1 - $g) * $s;
            }
        }

        $forecast = [];
        $damp = 0.0;
        for ($k = 1; $k <= $horizon; $k++) {
            $damp += $phi ** $k;
            $forecast[] = max(0.0, $level + $damp * $trend + $season[($n + $k - 1) % $m]);
        }

        return ['sse' => $sse, 'rmse' => $count ? sqrt($sse / $count) : 0.0, 'forecast' => $forecast];
    }

    private function result(string $method, array $params, array $forecast, float $rmse): array
    {
        // Approximate 95% range; it widens a little further into the future
        $lower = $upper = [];
        foreach ($forecast as $k => $f) {
            $spread = 1.96 * $rmse * sqrt(1 + $k * 0.15);
            $lower[] = round(max(0.0, $f - $spread), 1);
            $upper[] = round($f + $spread, 1);
        }

        return [
            'method' => $method,
            'params' => $params,
            'forecast' => array_map(fn ($f) => round($f, 1), $forecast),
            'lower' => $lower,
            'upper' => $upper,
            'rmse' => round($rmse, 2),
        ];
    }

    /** Mean absolute percentage error, skipping days with 0 actual. */
    private function mape(array $actual, array $pred): ?float
    {
        $sum = 0.0;
        $count = 0;
        foreach ($actual as $i => $act) {
            if ($act > 0) {
                $sum += abs($act - $pred[$i]) / $act;
                $count++;
            }
        }

        return $count ? round($sum / $count * 100, 1) : null;
    }

    private function mae(array $actual, array $pred): float
    {
        $sum = 0.0;
        foreach ($actual as $i => $act) {
            $sum += abs($act - $pred[$i]);
        }

        return $sum / max(1, count($actual));
    }

    private function std(array $vals): float
    {
        $n = count($vals);
        $mean = array_sum($vals) / $n;

        return sqrt(array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $vals)) / ($n - 1));
    }
}
