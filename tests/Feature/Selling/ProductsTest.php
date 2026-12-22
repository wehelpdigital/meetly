<?php

namespace Tests\Feature\Selling;

use App\Mail\ProductLinkMail;
use App\Models\MeetRegistration;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Models\User;
use App\Services\Media\MediaStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * Products shown in meetings, webinars and live videos (paid plans): kept per
 * account with one code each, their links counted with who clicked when
 * Meetly knows, and a code typed in the meeting's chat brings the product's
 * card (and an e-mail to someone who registered with one). A product may show
 * a discount (the price before it, struck through, and a "−20%" badge) and
 * its button's words.
 */
class ProductsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private const PIXEL = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(MediaStorage::diskName());
        $this->seller = User::factory()->onPlan('starter')->create();
    }

    /** @param  array<string, mixed>  $input */
    private function add(array $input = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->seller)->postJson(route('products.store'), $input + [
            'name' => 'Running shoes', 'price' => '₱1,299', 'description' => 'Light and comfy', 'link' => 'https://shop.example.com/shoes', 'code' => 'shoes1',
        ]);
    }

    public function test_a_paid_account_adds_a_product_with_its_code_in_capitals(): void
    {
        $this->add(['code' => ' #shoes1 ', 'image' => self::PIXEL])->assertOk()
            ->assertJsonPath('data.name', 'Running shoes')
            ->assertJsonPath('data.code', 'SHOES1')
            ->assertJsonPath('data.clicks', 0);

        $product = Product::sole();
        $this->assertSame($this->seller->id, $product->user_id);
        $this->assertNotNull($product->image_path);
        Storage::disk(MediaStorage::diskName())->assertExists($product->image_path);
        $this->assertStringContainsString('/go/'.$product->token, $product->toClient()['url']);
    }

    public function test_a_free_account_cannot_add_products(): void
    {
        $free = User::factory()->create();

        $this->add([], $free)->assertStatus(402)->assertJsonPath('success', false);
        $this->actingAs($free)->getJson(route('products.list'))->assertOk()->assertJsonPath('data.paid', false);
        $this->assertSame(0, Product::count());
    }

    public function test_each_code_belongs_to_one_product_of_an_account(): void
    {
        $this->add()->assertOk();

        $this->add(['name' => 'Socks'])->assertStatus(422)->assertJsonPath('message', 'Another of your products uses the code SHOES1. Each product has its own.');
        $this->add(['name' => 'Socks', 'code' => 'two words'])->assertStatus(422);
        $this->add([], User::factory()->onPlan('starter')->create())->assertOk(); // another account's own SHOES1
        $this->add(['name' => 'Gift card', 'code' => ''])->assertOk()->assertJsonPath('data.code', null);
    }

    public function test_a_link_must_be_a_web_address(): void
    {
        $this->add(['link' => 'javascript:alert(1)'])->assertStatus(422);
        $this->add(['link' => ''])->assertStatus(422)->assertJsonPath('message', 'Paste the link where people buy it.');
    }

    public function test_changing_a_product_replaces_its_picture(): void
    {
        $this->add(['image' => self::PIXEL])->assertOk();
        $product = Product::sole();
        $old = $product->image_path;

        $this->actingAs($this->seller)->putJson(route('products.update', $product->id), [
            'name' => 'Trail shoes', 'link' => 'https://shop.example.com/trail', 'code' => 'SHOES1', 'image' => self::PIXEL,
        ])->assertOk()->assertJsonPath('data.name', 'Trail shoes');

        $product->refresh();
        $this->assertNotSame($old, $product->image_path);
        Storage::disk(MediaStorage::diskName())->assertMissing($old);
    }

    public function test_nobody_changes_or_deletes_another_accounts_product(): void
    {
        $theirs = Product::factory()->create();

        $this->actingAs($this->seller)->putJson(route('products.update', $theirs->id), ['name' => 'Mine', 'link' => 'https://x.example.com'])->assertNotFound();
        $this->actingAs($this->seller)->deleteJson(route('products.destroy', $theirs->id))->assertNotFound();
        $this->assertNotSoftDeleted($theirs);
    }

    public function test_deleting_a_product_frees_its_code_and_keeps_its_clicks(): void
    {
        $product = Product::factory()->for($this->seller)->create(['code' => 'SHOES1']);
        ProductEvent::create(['product_id' => $product->id, 'user_id' => $this->seller->id, 'kind' => 'click', 'source' => 'link']);

        $this->actingAs($this->seller)->deleteJson(route('products.destroy', $product->id))->assertOk();

        $this->assertSoftDeleted($product);
        $this->assertNull($product->fresh()->code);
        $this->assertSame(1, ProductEvent::count());
        $this->add()->assertOk(); // SHOES1 is free again
    }

    public function test_a_click_is_counted_with_who_then_goes_to_the_shop(): void
    {
        $room = $this->meetRoom($this->seller);
        $guest = $this->joinAsGuest($room, 'Bea');
        $product = Product::factory()->for($this->seller)->create(['link' => 'https://shop.example.com/shoes']);

        $this->get(route('go', ['token' => $product->token, 's' => 'stage', 'r' => $room->code, 'p' => $guest['peerId']]))
            ->assertRedirect('https://shop.example.com/shoes');

        $click = ProductEvent::sole();
        $this->assertSame(['click', 'stage', 'Bea', $room->id], [$click->kind, $click->source, $click->name, $click->room_id]);
        $this->assertNotNull($click->participant_id);
        $this->assertNotNull($click->visitor);
    }

    public function test_a_click_from_an_email_knows_who_registered(): void
    {
        $room = $this->meetRoom($this->seller);
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Carla Cruz', 'email' => 'carla@example.com']);
        $product = Product::factory()->for($this->seller)->create();

        $this->get(route('go', ['token' => $product->token, 's' => 'email', 'r' => $room->code, 'e' => $registration->token]))->assertRedirect($product->link);

        $this->assertSame(['email', 'Carla Cruz', 'carla@example.com'], [ProductEvent::sole()->source, ProductEvent::sole()->name, ProductEvent::sole()->email]);
    }

    public function test_a_click_from_another_accounts_room_or_an_unknown_source_says_nothing_about_who(): void
    {
        $theirRoom = $this->meetRoom(User::factory()->create());
        $guest = $this->joinAsGuest($theirRoom, 'Dan');
        $product = Product::factory()->for($this->seller)->create();

        $this->get(route('go', ['token' => $product->token, 's' => 'evil', 'r' => $theirRoom->code, 'p' => $guest['peerId']]))->assertRedirect($product->link);

        $click = ProductEvent::sole();
        $this->assertSame('link', $click->source);
        $this->assertNull($click->room_id);
        $this->assertNull($click->name);
    }

    public function test_an_unknown_product_link_is_not_found(): void
    {
        $this->get('/go/abcdefghij')->assertNotFound();
    }

    public function test_a_code_typed_in_the_chat_brings_the_product_card(): void
    {
        $room = $this->meetRoom($this->seller);
        $product = Product::factory()->for($this->seller)->create(['code' => 'SHOES1', 'name' => 'Running shoes']);
        $guest = $this->joinAsGuest($room, 'Bea');

        $this->postJson(route('meet-api.chat'), ['body' => 'I want shoes1 please!'], $this->peerHeaders($guest))->assertOk()
            ->assertJsonPath('data.message.body', 'I want shoes1 please!')
            ->assertJsonPath('data.product.name', 'Running shoes')
            ->assertJsonPath('data.product.code', 'SHOES1');

        $asked = ProductEvent::sole();
        $this->assertSame(['code', 'chat', 'Bea', 'popup', $product->id], [$asked->kind, $asked->source, $asked->name, $asked->sent, $asked->product_id]);
    }

    public function test_someone_who_registered_also_gets_the_link_by_email_once(): void
    {
        Mail::fake();
        $room = $this->meetRoom($this->seller);
        Product::factory()->for($this->seller)->create(['code' => 'SHOES1']);
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Carla', 'email' => 'carla@example.com']);
        $guest = $this->joinAsGuest($room, 'Carla', ['registration' => $registration->token]);

        $this->postJson(route('meet-api.chat'), ['body' => 'SHOES1'], $this->peerHeaders($guest))->assertOk()->assertJsonPath('data.product.code', 'SHOES1');
        $this->postJson(route('meet-api.chat'), ['body' => 'shoes1 again'], $this->peerHeaders($guest))->assertOk()->assertJsonPath('data.product.code', 'SHOES1');

        Mail::assertSent(ProductLinkMail::class, 1);
        Mail::assertSent(ProductLinkMail::class, fn (ProductLinkMail $mail) => $mail->hasTo('carla@example.com'));
        $this->assertSame('popup,email', ProductEvent::sole()->sent);
    }

    public function test_codes_do_nothing_in_a_free_accounts_meeting(): void
    {
        $free = User::factory()->create();
        $room = $this->meetRoom($free);
        Product::factory()->for($free)->create(['code' => 'SHOES1']);
        $guest = $this->joinAsGuest($room);

        $this->postJson(route('meet-api.chat'), ['body' => 'SHOES1'], $this->peerHeaders($guest))->assertOk()->assertJsonMissingPath('data.product');
        $this->assertSame(0, ProductEvent::count());
    }

    public function test_a_product_may_count_how_many_are_left(): void
    {
        $this->add(['stock' => 12])->assertOk()->assertJsonPath('data.stock', 12);
        $this->add(['name' => 'Socks', 'code' => 'SOCKS', 'stock' => null])->assertOk()->assertJsonPath('data.stock', null);
        $this->add(['name' => 'Hat', 'code' => 'HAT', 'stock' => -1])->assertStatus(422);
        $this->add(['name' => 'Hat', 'code' => 'HAT', 'stock' => 'lots'])->assertStatus(422);

        $shoes = Product::where('code', 'SHOES1')->sole();
        $this->actingAs($this->seller)->putJson(route('products.update', $shoes->id), ['name' => 'Running shoes', 'link' => $shoes->link, 'code' => 'SHOES1', 'stock' => ''])
            ->assertOk()->assertJsonPath('data.stock', null);
    }

    public function test_a_product_shows_a_discount_with_the_price_before_it_and_how_much_it_saves(): void
    {
        $this->add(['price' => '₱1,299', 'oldPrice' => ' ₱1,599 ', 'showPercent' => true])->assertOk()
            ->assertJsonPath('data.price', '₱1,299')
            ->assertJsonPath('data.oldPrice', '₱1,599')
            ->assertJsonPath('data.showPercent', true)
            ->assertJsonPath('data.off', 19);
        $product = Product::sole();
        $this->assertSame('₱1,599', $product->old_price);

        $this->actingAs($this->seller)->putJson(route('products.update', $product->id), ['name' => 'Running shoes', 'link' => $product->link, 'price' => '₱1,299', 'oldPrice' => '₱1,599', 'showPercent' => false])
            ->assertOk()->assertJsonPath('data.oldPrice', '₱1,599')->assertJsonPath('data.showPercent', false)->assertJsonPath('data.off', null);
        $this->actingAs($this->seller)->putJson(route('products.update', $product->id), ['name' => 'Running shoes', 'link' => $product->link, 'price' => '₱1,299', 'oldPrice' => ''])
            ->assertOk()->assertJsonPath('data.oldPrice', null)->assertJsonPath('data.off', null);
        $this->assertNull($product->fresh()->old_price);
    }

    public function test_the_price_before_a_discount_must_be_higher_than_the_price(): void
    {
        $this->add(['price' => '₱1,299', 'oldPrice' => '₱999'])->assertStatus(422)->assertJsonPath('message', 'The price before the discount must be higher than the price now.');
        $this->add(['price' => '₱1,299', 'oldPrice' => '₱1,299'])->assertStatus(422)->assertJsonPath('message', 'The price before the discount must be higher than the price now.');
        $this->add(['price' => '', 'oldPrice' => '₱1,599'])->assertStatus(422)->assertJsonPath('message', 'Type the price now too: the one before the discount shows struck through next to it.');
        $this->add(['price' => 'Ask us', 'oldPrice' => '₱1,599'])->assertStatus(422)->assertJsonPath('message', 'Write both prices as numbers (for example ₱1,599 and ₱1,299) to show a discount.');
        $this->add(['price' => '₱1,299', 'oldPrice' => str_repeat('9', 41)])->assertStatus(422);
        $this->assertSame(0, Product::count());

        $product = Product::factory()->for($this->seller)->create(['price' => '₱1,299', 'old_price' => '₱1,599']);
        $this->actingAs($this->seller)->putJson(route('products.update', $product->id), ['name' => $product->name, 'link' => $product->link, 'price' => '₱2,000', 'oldPrice' => '₱1,599'])
            ->assertStatus(422);
        $this->assertSame('₱1,299', $product->fresh()->price, 'A refused change keeps what was there.');
    }

    public function test_a_product_has_a_button_in_its_owners_words(): void
    {
        $this->add()->assertOk()->assertJsonPath('data.button', 'Buy now')->assertJsonPath('data.buttonText', null);
        $product = Product::sole();

        $this->actingAs($this->seller)->putJson(route('products.update', $product->id), ['name' => 'Running shoes', 'link' => $product->link, 'button' => '  Get   yours <b>now</b> '])
            ->assertOk()->assertJsonPath('data.button', 'Get yours now')->assertJsonPath('data.buttonText', 'Get yours now');
        $this->actingAs($this->seller)->putJson(route('products.update', $product->id), ['name' => 'Running shoes', 'link' => $product->link, 'button' => str_repeat('a', 25)])
            ->assertStatus(422);
        $this->actingAs($this->seller)->putJson(route('products.update', $product->id), ['name' => 'Running shoes', 'link' => $product->link])
            ->assertOk()->assertJsonPath('data.button', 'Get yours now'); // a page that does not send it keeps it
        $this->actingAs($this->seller)->putJson(route('products.update', $product->id), ['name' => 'Running shoes', 'link' => $product->link, 'button' => ''])
            ->assertOk()->assertJsonPath('data.button', 'Buy now');
        $this->assertNull($product->fresh()->button_text);
    }

    public function test_the_chat_card_and_the_email_show_the_discount_and_the_button(): void
    {
        Mail::fake();
        $room = $this->meetRoom($this->seller);
        Product::factory()->for($this->seller)->create(['code' => 'SHOES1', 'name' => 'Running shoes', 'price' => '₱800', 'old_price' => '₱1,000', 'button_text' => 'Get it']);
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Carla', 'email' => 'carla@example.com']);
        $guest = $this->joinAsGuest($room, 'Carla', ['registration' => $registration->token]);

        $card = $this->postJson(route('meet-api.chat'), ['body' => 'SHOES1'], $this->peerHeaders($guest))->assertOk()
            ->assertJsonPath('data.product.oldPrice', '₱1,000')
            ->assertJsonPath('data.product.off', 20)
            ->assertJsonPath('data.product.button', 'Get it')
            ->json('data.product');
        $this->assertStringContainsString('/go/', $card['url']);

        Mail::assertSent(ProductLinkMail::class, function (ProductLinkMail $mail) {
            $html = $mail->render();

            return str_contains($html, '₱1,000') && str_contains($html, '−20%') && str_contains($html, 'Get it');
        });
    }

    public function test_the_studio_changes_how_many_are_left_by_a_few_until_sold_out(): void
    {
        $product = Product::factory()->for($this->seller)->create(['stock' => 2]);
        $stock = fn (array $body, ?User $as = null) => $this->actingAs($as ?? $this->seller)->putJson(route('products.stock', $product->id), $body);

        $stock(['change' => -1])->assertOk()->assertJsonPath('data.stock', 1)->assertJsonPath('message', 'Saved.');
        $stock(['change' => -5])->assertOk()->assertJsonPath('data.stock', 0)->assertJsonPath('message', 'Sold out.');
        $stock(['stock' => 30])->assertOk()->assertJsonPath('data.stock', 30);
        $stock(['stock' => null])->assertOk()->assertJsonPath('data.stock', null);
        $stock(['change' => 1])->assertStatus(422)->assertJsonPath('message', 'Set how many are left first.');
        $stock(['stock' => 30], User::factory()->onPlan('starter')->create())->assertNotFound();
        $stock(['stock' => 30], User::factory()->create())->assertStatus(402);
        $this->assertNull($product->fresh()->stock);
    }

    public function test_the_products_page_lists_them_with_their_clicks(): void
    {
        $product = Product::factory()->for($this->seller)->create(['name' => 'Running shoes']);
        ProductEvent::create(['product_id' => $product->id, 'user_id' => $this->seller->id, 'kind' => 'click', 'source' => 'stage', 'visitor' => 'a']);
        ProductEvent::create(['product_id' => $product->id, 'user_id' => $this->seller->id, 'kind' => 'click', 'source' => 'stage', 'visitor' => 'a']);
        ProductEvent::create(['product_id' => $product->id, 'user_id' => $this->seller->id, 'kind' => 'code', 'source' => 'chat']);

        $this->actingAs($this->seller)->getJson(route('products.list'))->assertOk()
            ->assertJsonPath('data.products.0.clicks', 2)
            ->assertJsonPath('data.products.0.people', 1)
            ->assertJsonPath('data.products.0.codes', 1);
        $this->actingAs($this->seller)->get(route('products.index'))->assertOk()->assertSee('Running shoes');
    }
}
