<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\MeetRoom;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Services\Selling\ProductReports;
use App\Services\Selling\Products;
use App\Support\MeetTime;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Products › Reports (App\Services\Selling\ProductReports): clicks on the products' buttons and codes typed
 * in a chat or a comment, with charts, and who did it when Meetly knows them.
 *
 *   index   GET  /products/reports        ?range=7|30|90|all, product, room, page (the people list)
 *   export  GET  /products/reports.csv    the people list as a spreadsheet, the same filters
 *
 * A product's link goes to a shop elsewhere, so whether somebody bought is not something Meetly can know;
 * these are the numbers it can. Readable after a plan ends, like the products themselves.
 */
class ProductReportsController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $filters = ProductReports::filters($request, $user);
        $people = ProductReports::people($user, $filters);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $rooms = ProductEvent::where('user_id', $user->id)->whereNotNull('room_id')->select('room_id')->distinct();

        return view('app.product-reports', [
            'paid' => Products::allowed($user),
            'filters' => $filters,
            'report' => ProductReports::for($user, $filters),
            'people' => new LengthAwarePaginator($people->forPage($page, ProductReports::PEOPLE_PER_PAGE)->values(), $people->count(), ProductReports::PEOPLE_PER_PAGE, $page, [
                'path' => $request->url(),
                'query' => array_filter($request->only(['range', 'product', 'room'])),
            ]),
            'productChoices' => Product::withTrashed()->where('user_id', $user->id)
                ->where(fn ($q) => $q->whereNull('deleted_at')->orWhereIn('id', ProductEvent::where('user_id', $user->id)->select('product_id')->distinct()))
                ->orderBy('name')->get(['id', 'name', 'code', 'deleted_at']),
            'roomChoices' => MeetRoom::where('usersId', $user->id)->whereIn('id', $rooms)->orderByDesc('id')->limit(200)->get(['id', 'title']),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $user = $request->user();
        $people = ProductReports::people($user, ProductReports::filters($request, $user));
        $name = 'meetly-product-clicks-'.now(MeetTime::HOME)->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($people) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names with ñ and é right
            fputcsv($out, ['Name', 'E-mail', 'Product', 'Code', 'Clicks', 'Typed the code', 'Where', 'Meeting', 'First (PH time)', 'Last (PH time)']);
            foreach ($people as $row) {
                fputcsv($out, array_map([$this, 'cell'], [
                    $row['name'], $row['email'], $row['product']['name'] ?? 'A deleted product', $row['product']['code'] ?? '',
                    $row['clicks'], $row['codes'], implode(', ', $row['where']), $row['room'],
                    $row['first']?->format('Y-m-d H:i'), $row['last']?->format('Y-m-d H:i'),
                ]));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }

    /** A spreadsheet cell that never starts a formula. */
    public function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
