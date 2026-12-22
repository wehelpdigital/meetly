<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Selling\Products;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Products to show in meetings, webinars and live videos (paid plans; App\Services\Selling\Products).
 *
 *   index    GET    /products                 the page: add, change, delete; clicks and codes so far
 *   list     GET    /products/list            {paid, products: [...]} for the meeting's Studio and lobby
 *   store    POST   /products                 {name, price?, oldPrice? (before a discount: higher than price), showPercent? (the "−20%"
 *                                             badge), description?, link, button? (its words; blank: "Buy now"), code?,
 *                                             stock? (blank: not counted), image? (data: URL)}
 *   update   PUT    /products/{id}            the same, plus removeImage
 *   stock    PUT    /products/{id}/stock      {stock} or {change: -1 | +1 ...}: the Studio's quick "sold one" (null stock: not counted)
 *   destroy  DELETE /products/{id}            its code is freed; its clicks stay in the reports
 *   go       GET    /go/{token}               (no login) counts the click, then on to the shop
 *
 * The JSON calls answer {success, message, data} (JsonEnvelope), the way the meeting page expects.
 */
class ProductsController extends Controller
{
    use JsonEnvelope;

    /** A product's picture, as the browser sends it (already made small: 800 px at most). */
    private const IMAGE_BYTES = 1_500_000;

    public function __construct(private Products $products) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        return view('app.products', [
            'paid' => Products::allowed($user),
            'products' => $this->listFor($user),
            'newOrders' => Order::where('user_id', $user->id)->where('status', 'new')->count(),
        ]);
    }

    public function list(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->ok(['paid' => Products::allowed($user), 'products' => $this->listFor($user), 'max' => Product::MAX_PER_ACCOUNT]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! Products::allowed($user)) {
            return $this->fail('Showing products is on the Starter plan. Upgrade in Billing to use it.', 402);
        }
        if (Product::where('user_id', $user->id)->count() >= Product::MAX_PER_ACCOUNT) {
            return $this->fail('You can keep '.Product::MAX_PER_ACCOUNT.' products. Delete one first.', 409);
        }

        return $this->save($request, new Product(['user_id' => $user->id, 'token' => Product::newToken(), 'position' => (int) Product::where('user_id', $user->id)->max('position') + 1]));
    }

    public function update(Request $request, int $product): JsonResponse
    {
        $user = $request->user();
        if (! Products::allowed($user)) {
            return $this->fail('Showing products is on the Starter plan. Upgrade in Billing to use it.', 402);
        }
        $row = Product::where('user_id', $user->id)->find($product);

        return $row ? $this->save($request, $row) : $this->fail('That product was not found.', 404);
    }

    /** How many are left, set or changed by a few (the Studio's buttons while it is on the screen). */
    public function stock(Request $request, int $product): JsonResponse
    {
        $user = $request->user();
        if (! Products::allowed($user)) {
            return $this->fail('Showing products is on the Starter plan. Upgrade in Billing to use it.', 402);
        }
        $v = Validator::make($request->all(), [
            'stock' => ['nullable', 'integer', 'min:0', 'max:'.Product::MAX_STOCK],
            'change' => ['nullable', 'integer', 'between:-1000,1000'],
        ], ['stock.*' => 'How many are left is a whole number from 0 to '.number_format(Product::MAX_STOCK).'.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $row = DB::transaction(function () use ($request, $user, $product) {
            $row = Product::where('user_id', $user->id)->lockForUpdate()->find($product);
            if (! $row) {
                return null;
            }
            if ($request->has('change')) {
                if ($row->stock === null) {
                    return false; // not counted: there is nothing to change
                }
                $row->stock = max(0, min(Product::MAX_STOCK, (int) $row->stock + (int) $request->input('change')));
            } else {
                $row->stock = $request->input('stock') === null || $request->input('stock') === '' ? null : (int) $request->input('stock');
            }
            $row->save();

            return $row;
        });

        if ($row === false) {
            return $this->fail('Set how many are left first.');
        }

        return $row ? $this->ok($this->withCounts([$row])[0], $row->stock === 0 ? 'Sold out.' : 'Saved.') : $this->fail('That product was not found.', 404);
    }

    public function destroy(Request $request, int $product): JsonResponse
    {
        $row = Product::where('user_id', $request->user()->id)->find($product);
        if (! $row) {
            return $this->fail('That product was not found.', 404);
        }
        MediaStorage::delete($row->image_path);
        $row->forceFill(['code' => null, 'image_path' => null])->save();
        $row->delete();

        return $this->ok(null, 'Product deleted.');
    }

    /** A click on a product's link: counted, then on to the shop. */
    public function go(Request $request, string $token): RedirectResponse
    {
        $product = Product::where('token', $token)->first();
        abort_unless($product !== null, 404);
        $this->products->click($product, $request);

        return redirect()->away($product->link)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    // ------------------------------------------------------------------

    private function save(Request $request, Product $product): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'price' => ['nullable', 'string', 'max:40'],
            'oldPrice' => ['nullable', 'string', 'max:40'],
            'showPercent' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:300'],
            'link' => ['required', 'string', 'max:1000', 'url:http,https'],
            'button' => ['nullable', 'string', 'max:'.Product::MAX_BUTTON],
            'code' => ['nullable', 'string', 'max:21'],
            'stock' => ['nullable', 'integer', 'min:0', 'max:'.Product::MAX_STOCK],
            'image' => ['nullable', 'string', 'max:'.(int) ceil(self::IMAGE_BYTES * 4 / 3 + 100)],
            'removeImage' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Give the product a name.',
            'link.required' => 'Paste the link where people buy it.',
            'link.url' => 'The link starts with https:// (copy it from your shop).',
            'oldPrice.max' => 'The price before the discount is 40 characters at most.',
            'button.max' => 'The button takes '.Product::MAX_BUTTON.' characters at most (for example Buy now).',
            'image.max' => 'That picture is too big.',
            'stock.*' => 'How many are left is a whole number from 0 to '.number_format(Product::MAX_STOCK).'. Leave it empty not to count them.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $code = null;
        if (trim((string) $request->input('code')) !== '') {
            $code = Products::normaliseCode($request->input('code'));
            if ($code === null) {
                return $this->fail('A code is 2 to 20 letters and numbers, with no spaces (for example SHOES1).');
            }
            $taken = Product::where('user_id', $product->user_id)->where('code', $code)->when($product->exists, fn ($q) => $q->whereKeyNot($product->id))->exists();
            if ($taken) {
                return $this->fail('Another of your products uses the code '.$code.'. Each product has its own.');
            }
        }
        $price = trim(strip_tags((string) $request->input('price'))) ?: null;
        $oldPrice = $request->exists('oldPrice') ? (trim(strip_tags((string) $request->input('oldPrice'))) ?: null) : $product->old_price;
        if ($oldPrice !== null) {
            $problem = $this->discountProblem($price, $oldPrice);
            if ($problem !== null && $request->exists('oldPrice')) {
                return $this->fail($problem);
            }
            if ($problem !== null) {
                $oldPrice = null; // a page that does not know about discounts changed the price past it
            }
        }
        $image = null;
        if (is_string($request->input('image')) && $request->input('image') !== '') {
            $image = MediaStorage::putDataUrl((int) $product->user_id, $request->input('image'), 'products', self::IMAGE_BYTES);
            if ($image === null) {
                return $this->fail('That picture could not be used. Try a JPG or PNG.');
            }
        }

        $old = $product->image_path;
        $product->fill([
            'name' => trim(strip_tags((string) $request->input('name'))),
            'price' => $price,
            'old_price' => $oldPrice,
            'description' => trim(strip_tags((string) $request->input('description'))) ?: null,
            'link' => trim((string) $request->input('link')),
            'code' => $code,
        ]);
        if ($request->exists('showPercent')) {
            $product->show_percent = $request->boolean('showPercent');
        }
        if ($request->exists('button')) {
            $button = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $request->input('button'))));
            $product->button_text = $button !== '' && $button !== Product::DEFAULT_BUTTON ? $button : null;
        }
        if ($request->exists('stock')) {
            $product->stock = $request->input('stock') === null || $request->input('stock') === '' ? null : (int) $request->input('stock');
        }
        if ($image !== null) {
            $product->image_path = $image;
        } elseif ($request->boolean('removeImage')) {
            $product->image_path = null;
        }
        $product->save();
        if ($old && $old !== $product->image_path) {
            MediaStorage::delete($old);
        }

        return $this->ok($this->withCounts([$product])[0], 'Saved.');
    }

    /** Why $oldPrice cannot be the price before the discount to $price, or null when it can. */
    private function discountProblem(?string $price, string $oldPrice): ?string
    {
        if ($price === null) {
            return 'Type the price now too: the one before the discount shows struck through next to it.';
        }
        $now = Product::amountOf($price);
        $was = Product::amountOf($oldPrice);
        if ($now === null || $was === null) {
            return 'Write both prices as numbers (for example ₱1,599 and ₱1,299) to show a discount.';
        }
        if ($was <= $now) {
            return 'The price before the discount must be higher than the price now.';
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function listFor(User $user): array
    {
        return $this->withCounts(Product::where('user_id', $user->id)->orderBy('position')->orderBy('id')->get()->all());
    }

    /**
     * Each product as the pages show it, with its clicks (and how many people made them) and codes so far.
     *
     * @param  list<Product>  $products
     * @return list<array<string, mixed>>
     */
    private function withCounts(array $products): array
    {
        $ids = array_map(fn (Product $p) => $p->id, $products);
        $counts = $ids ? ProductEvent::whereIn('product_id', $ids)
            ->select('product_id', 'kind', DB::raw('count(*) as n'), DB::raw('count(distinct visitor) as people'))
            ->groupBy('product_id', 'kind')->get()->groupBy('product_id') : collect();

        return array_map(function (Product $p) use ($counts) {
            $mine = $counts->get($p->id, collect())->keyBy('kind');

            return $p->toClient() + [
                'clicks' => (int) ($mine->get('click')->n ?? 0),
                'people' => (int) ($mine->get('click')->people ?? 0),
                'codes' => (int) ($mine->get('code')->n ?? 0),
            ];
        }, $products);
    }
}
