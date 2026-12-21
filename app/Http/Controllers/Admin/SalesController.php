<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Mother\MotherAdmin;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin > Sales report: paid DS AXIS checkouts in a date range, by day or by
 * month, by item (plans, webinar time, storage) and by method (GCash, PayPal), with
 * rejections; the same lines as CSV. DS AXIS computes it (GET /admin/sales).
 */
class SalesController extends Controller
{
    public function __construct(private MotherAdmin $mother) {}

    public function index(Request $request): View
    {
        $range = $this->range($request);
        $answer = $this->mother->sales($range['from'], $range['to'], $range['group']);

        return view('admin.sales', [
            'range' => $range,
            'report' => $answer['ok'] ? $answer['data'] : null,
            'axisMessage' => $answer['ok'] ? null : $answer['message'],
        ]);
    }

    public function export(Request $request): StreamedResponse|RedirectResponse
    {
        $range = $this->range($request);
        $answer = $this->mother->sales($range['from'], $range['to'], $range['group']);
        if (! $answer['ok']) {
            return redirect()->route('admin.sales', $range)->with('error', $answer['message'] ?: 'DS AXIS could not make the report.');
        }

        $lines = (array) ($answer['data']['lines'] ?? []);
        $filename = 'meetly-sales-'.$range['from'].'-to-'.$range['to'].'.csv';

        return response()->streamDownload(function () use ($lines) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_values(self::CSV_COLUMNS));
            foreach ($lines as $line) {
                fputcsv($out, array_map(fn (string $key) => self::cell($line[$key] ?? ''), array_keys(self::CSV_COLUMNS)));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** CSV columns: line key => heading. */
    public const CSV_COLUMNS = [
        'date' => 'Date',
        'status' => 'Status',
        'itemType' => 'Item',
        'title' => 'Title',
        'ref' => 'Client ref',
        'name' => 'Name',
        'email' => 'Email',
        'method' => 'Method',
        'reference' => 'Reference',
        'amount' => 'Amount',
        'currency' => 'Currency',
    ];

    /** A spreadsheet never runs a cell as a formula. */
    public static function cell(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        return preg_match('/^[=+\-@\t\r]/', $text) && ! is_numeric($text) ? "'".$text : $text;
    }

    /** @return array{from: string, to: string, group: string} */
    private function range(Request $request): array
    {
        $date = fn (mixed $value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
        $from = $date($request->query('from')) ?? CarbonImmutable::now()->startOfMonth()->toDateString();
        $to = $date($request->query('to')) ?? CarbonImmutable::now()->toDateString();
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        return ['from' => $from, 'to' => $to, 'group' => $request->query('group') === 'month' ? 'month' : 'day'];
    }
}
