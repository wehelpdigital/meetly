<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetRoom;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Selling\Orders;
use App\Services\Selling\Products;
use App\Support\MeetTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Products › Orders (App\Services\Selling\Orders): everyone who typed a product's code in a meeting's chat
 * or in a Facebook or YouTube comment, one row per person, product and run of the meeting.
 *
 *   index   GET  /products/orders              the list: ?room, product, status, source, q (name or e-mail)
 *   export  GET  /products/orders.csv          the same list as a spreadsheet (every row the filters keep)
 *   update  PUT  /products/orders/{order}      {status?, quantity?, note?}: paid takes from the product's stock
 *   bulk    POST /products/orders/bulk         {ids: [...], status}: several at once
 *
 * Orders come in only on paid plans (codes do nothing on Free); the list stays readable and workable after
 * a plan ends, so nobody loses their buyers.
 */
class OrdersController extends Controller
{
    use JsonEnvelope;

    public function __construct(private Orders $orders) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $filters = $this->filters($request);
        $page = Orders::query($user, $filters)->with(['product', 'room:id,title'])->paginate(Orders::PER_PAGE)->withQueryString();
        $all = Order::where('user_id', $user->id);

        return view('app.orders', [
            'paid' => Products::allowed($user),
            'filters' => $filters,
            'page' => $page,
            'rows' => collect($page->items())->map(fn (Order $o) => Orders::toClient($o))->values()->all(),
            'counts' => (clone $all)->selectRaw('status, count(*) as n, sum(quantity) as q')->groupBy('status')->get()->keyBy('status')
                ->map(fn ($r) => ['n' => (int) $r->n, 'q' => (int) $r->q])->all(),
            'paidAmount' => $this->paidAmount($user),
            'rooms' => MeetRoom::whereIn('id', (clone $all)->select('room_id')->distinct())->orderByDesc('id')->limit(200)->get(['id', 'title']),
            'products' => Product::withTrashed()->whereIn('id', (clone $all)->select('product_id')->distinct())->orderBy('name')->get(['id', 'name', 'code', 'deleted_at']),
        ]);
    }

    public function update(Request $request, int $order): JsonResponse
    {
        $row = Order::where('user_id', $request->user()->id)->find($order);
        if (! $row) {
            return $this->fail('That order was not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'status' => ['nullable', Rule::in(Order::STATUSES)],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.Orders::MAX_QUANTITY],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'quantity.*' => 'How many is a whole number from 1 to '.Orders::MAX_QUANTITY.'.',
            'note.max' => 'A note can be up to 500 characters.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if ($request->filled('quantity')) {
            $row = $this->orders->setQuantity($row, (int) $request->input('quantity'));
        }
        if ($request->filled('status')) {
            $row = $this->orders->setStatus($row, (string) $request->input('status'));
        }
        if ($request->exists('note')) {
            $row->forceFill(['note' => trim(strip_tags((string) $request->input('note'))) ?: null])->save();
        }
        $row->load(['product', 'room:id,title']);

        return $this->ok(Orders::toClient($row), 'Saved.');
    }

    public function bulk(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'ids' => ['required', 'array', 'min:1', 'max:'.Orders::PER_PAGE],
            'ids.*' => ['integer'],
            'status' => ['required', Rule::in(Order::STATUSES)],
        ], ['ids.required' => 'Tick the orders first.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $rows = Order::where('user_id', $request->user()->id)->whereIn('id', $request->input('ids'))->get();
        $out = $rows->map(fn (Order $o) => $this->orders->setStatus($o, (string) $request->input('status')))
            ->each(fn (Order $o) => $o->load(['product', 'room:id,title']))
            ->map(fn (Order $o) => Orders::toClient($o))->values()->all();

        return $this->ok($out, count($out) === 1 ? '1 order saved.' : count($out).' orders saved.');
    }

    public function export(Request $request): StreamedResponse
    {
        $user = $request->user();
        $query = Orders::query($user, $this->filters($request))->with(['product', 'room:id,title']);
        $name = 'meetly-orders-'.now(MeetTime::HOME)->format('Y-m-d').'.csv';
        $status = ['new' => 'New', 'paid' => 'Paid', 'shipped' => 'Shipped', 'cancelled' => 'Cancelled'];
        $sources = ['chat' => 'Meetly chat', 'facebook' => 'Facebook', 'youtube' => 'YouTube'];

        return response()->streamDownload(function () use ($query, $status, $sources) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names with ñ and é right
            fputcsv($out, ['Name', 'E-mail', 'Profile', 'From', 'Product', 'Code', 'Price', 'How many', 'Times typed', 'Status', 'Note', 'What they wrote', 'Meeting', 'First (PH time)', 'Last (PH time)']);
            $query->chunk(500, function ($orders) use ($out, $status, $sources) {
                foreach ($orders as $o) {
                    $row = Orders::toClient($o);
                    fputcsv($out, array_map([$this, 'cell'], [
                        $row['name'], $row['email'], $row['profile'], $sources[$row['source']] ?? $row['source'],
                        $row['product']['name'] ?? '', $row['product']['code'] ?? '', $row['product']['price'] ?? '',
                        $row['quantity'], $row['times'], $status[$row['status']] ?? $row['status'], $row['note'], $row['message'],
                        $row['room']['title'] ?? '', $o->first_at?->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i'), $o->last_at?->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i'),
                    ]));
                }
            });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }

    /** A spreadsheet cell that never starts a formula. */
    public function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /** @return array{room: ?int, product: ?int, status: ?string, source: ?string, q: ?string} */
    private function filters(Request $request): array
    {
        $int = fn (string $key) => ctype_digit((string) $request->query($key)) ? (int) $request->query($key) : null;
        $pick = fn (string $key, array $allowed) => in_array($request->query($key), $allowed, true) ? (string) $request->query($key) : null;

        return [
            'room' => $int('room'),
            'product' => $int('product'),
            'status' => $pick('status', Order::STATUSES),
            'source' => $pick('source', Order::SOURCES),
            'q' => mb_substr(trim((string) $request->query('q')), 0, 80) ?: null,
        ];
    }

    /** Paid and shipped orders in pesos, when every product's price reads as a number; null otherwise. */
    private function paidAmount(User $user): ?float
    {
        $sum = 0.0;
        foreach (Order::where('user_id', $user->id)->whereIn('status', ['paid', 'shipped'])->with('product:id,price')->get(['id', 'product_id', 'quantity']) as $o) {
            $amount = Orders::amountOf($o->product?->price);
            if ($amount === null) {
                return null;
            }
            $sum += $amount * $o->quantity;
        }

        return $sum;
    }
}
