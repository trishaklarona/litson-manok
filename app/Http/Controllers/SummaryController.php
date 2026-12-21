<?php

namespace App\Http\Controllers;

use App\Services\SummaryService;
use App\Support\Csv;
use Illuminate\Http\Request;

class SummaryController extends Controller
{
    /** Owner BI dashboard. ?branch=all|{id}  &days=7|30|60|90|0 (0 = all time) */
    public function index(Request $request, SummaryService $summary)
    {
        [$selected, $branchId, $days] = $this->filters($request);

        return view('summary', ['selected' => $selected] + $summary->build($branchId, $days));
    }

    /** Download a table from the summary as CSV (opens in Excel). ?type=eod|branches|inventory */
    public function export(Request $request, SummaryService $summary)
    {
        [, $branchId, $days] = $this->filters($request);
        $type = $request->query('type', 'eod');
        abort_unless(in_array($type, ['eod', 'branches', 'inventory'], true), 404);

        $data = $summary->build($branchId, $days);

        [$head, $rows] = match ($type) {
            'eod' => [
                ['Date', 'Branch', 'Whole sold', 'Half sold', 'Chickens sold', 'Grilled', 'Carried in', 'Thrown away', 'Left over',
                 'Expected sales', 'Discounts', 'GCash/Maya', 'Cash in drawer', 'Change fund', 'Paid out', 'Difference'],
                array_map(fn ($e) => [$e['iso'], $e['branch'], $e['whole'], $e['half'], $e['chickens'], $e['produced'], $e['carried_in'],
                    $e['wasted'], $e['leftover'], $e['expected'], $e['discounts'], $e['ewallet'], $e['cash'], $e['opening'], $e['expenses'], $e['variance']],
                    $data['eod_rows']),
            ],
            'branches' => [
                ['Branch', 'Grilled', 'Sold', 'Thrown away', 'Sell-through %', 'Net sales', 'Est. cost of goods', 'Paid out', 'Est. gross profit', 'Cash difference'],
                array_map(fn ($c) => [$c['branch'], $c['produced'], $c['sold'], $c['wasted'], $c['sell_through'], $c['revenue'],
                    $c['cogs'], $c['expenses'], $c['profit'], $c['variance']], $data['comp']),
            ],
            'inventory' => [
                ['Branch', 'Item', 'Stock', 'Reorder level', 'Used per day', 'Days of cover', 'Runs out', 'Suggested order', 'Status'],
                array_map(fn ($x) => [$x['branch'], $x['item'], $x['stock'], $x['reorder'], $x['daily'], $x['cover'], $x['runs_out'], $x['suggest'], $x['status']],
                    $branchId ? array_values(array_filter($data['inventory_rows'], fn ($x) => $x['branch_id'] === $branchId)) : $data['inventory_rows']),
            ],
        };

        $file = "litson-{$type}-" . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($head, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 mark so Excel shows ₱ and ñ correctly
            Csv::row($out, $head);
            foreach ($rows as $row) {
                Csv::row($out, $row);
            }
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filters(Request $request): array
    {
        $selected = $request->query('branch', 'all');
        $branchId = ctype_digit((string) $selected) ? (int) $selected : null;
        $days = (int) $request->query('days', 30);
        if (!array_key_exists($days, SummaryService::PERIODS)) {
            $days = 30;
        }

        return [$selected, $branchId, $days];
    }
}
