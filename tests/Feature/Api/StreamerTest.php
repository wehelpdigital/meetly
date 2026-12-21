<?php

namespace Tests\Feature\Api;

use App\Models\LiveStream;
use App\Models\StreamDestination;
use App\Models\StreamLicense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Meetly Streamer, the Windows app, calling Meetly (/api/streamer/v1): the
 * licence code becomes a device token; with it the app says it is ready,
 * takes a live video with the page's one-time ticket and reports on it.
 */
class StreamerTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'tttttttttttttttttttttttttttttttttttttttttttttttttttttttttttttttt';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function host(): User
    {
        return User::factory()->onPlan('starter')->create(['name' => 'Ana Cruz']);
    }

    /** @return array<string, string> */
    private function device(string $code): array
    {
        return ['code' => $code, 'device_id' => str_repeat('a', 32), 'device_name' => 'STUDIO-PC', 'version' => '1.0.0'];
    }

    private function waiting(User $host, StreamDestination ...$to): LiveStream
    {
        return LiveStream::factory()->for($host)->to(...$to)->create(['status' => 'starting', 'started_at' => null, 'ticket_hash' => hash('sha256', 'the-ticket')]);
    }

    public function test_the_licence_code_signs_a_computer_in_however_it_is_typed(): void
    {
        $license = StreamLicense::factory()->for($this->host())->create();

        $token = $this->postJson(route('streamer.activate'), $this->device(strtolower(str_replace('-', ' ', $license->code))))
            ->assertOk()->assertJsonPath('data.account', 'Ana Cruz')->json('data.token');

        $license->refresh();
        $this->assertSame(64, strlen($token));
        $this->assertSame(hash('sha256', $token), $license->token_hash);
        $this->assertSame('STUDIO-PC', $license->device_name);
    }

    public function test_a_second_computer_signs_the_first_one_out(): void
    {
        $license = StreamLicense::factory()->for($this->host())->create();
        $first = $this->postJson(route('streamer.activate'), $this->device($license->code))->json('data.token');
        $second = $this->postJson(route('streamer.activate'), $this->device($license->code))->json('data.token');

        $body = ['ready' => true, 'port' => 47811, 'version' => '1.0.0'];
        $this->withToken($first)->postJson(route('streamer.ready'), $body)->assertUnauthorized();
        $this->withToken($second)->postJson(route('streamer.ready'), $body)->assertOk();
    }

    public function test_a_wrong_code_or_an_account_on_hold_is_not_signed_in(): void
    {
        $this->postJson(route('streamer.activate'), $this->device('MTLY-AAAAA-BBBBB-CCCCC-DDDDD'))->assertUnprocessable()->assertJsonPath('success', false);

        $onHold = StreamLicense::factory()->for(User::factory()->suspended()->create())->create();
        $this->postJson(route('streamer.activate'), $this->device($onHold->code))->assertForbidden();
        $this->assertFalse($onHold->fresh()->isActivated());
    }

    public function test_start_and_stop_tell_meetly_where_the_app_listens(): void
    {
        config(['app.url' => 'https://meetly.example/']);
        $license = StreamLicense::factory()->for($this->host())->ready(self::TOKEN, 47815)->create(['ready_at' => null, 'port' => null]);

        $this->withToken(self::TOKEN)->postJson(route('streamer.ready'), ['ready' => true, 'port' => 47812, 'version' => '1.0.1'])
            ->assertOk()->assertJsonPath('data.origins', [request()->getSchemeAndHttpHost(), 'https://meetly.example']);
        $this->assertTrue($license->refresh()->isReady());
        $this->assertSame([47812, '1.0.1'], [$license->port, $license->app_version]);

        $this->postJson(route('streamer.ready'), ['ready' => false, 'port' => 0, 'version' => '1.0.1'])->assertOk();
        $this->assertFalse($license->refresh()->isReady());
    }

    public function test_the_app_starts_on_free_but_not_for_an_account_on_hold(): void
    {
        $host = User::factory()->create();
        StreamLicense::factory()->for($host)->ready(self::TOKEN)->create();
        $this->withToken(self::TOKEN)->postJson(route('streamer.ready'), ['ready' => true, 'port' => 47811])->assertOk();

        $host->forceFill(['status' => 'suspended'])->save();
        $this->withToken(self::TOKEN)->postJson(route('streamer.ready'), ['ready' => true, 'port' => 47811])->assertForbidden();
    }

    public function test_the_ticket_gives_the_servers_and_keys_once(): void
    {
        $host = $this->host();
        StreamLicense::factory()->for($host)->ready(self::TOKEN)->create();
        $place = StreamDestination::factory()->for($host)->create(['name' => 'Twitch']);
        $stream = $this->waiting($host, $place);

        $this->withToken(self::TOKEN)->postJson(route('streamer.claim'), ['ticket' => 'the-ticket'])->assertOk()
            ->assertJsonPath('data.id', (string) $stream->id)
            ->assertJsonPath('data.targets', [['id' => 'd'.$place->id, 'name' => 'Twitch', 'server' => 'rtmps://live.example.com/app', 'key' => 'the-stream-key']]);
        $this->assertSame('live', $stream->fresh()->status);

        $this->postJson(route('streamer.claim'), ['ticket' => 'the-ticket'])->assertConflict();
    }

    public function test_a_ticket_works_only_for_its_own_account_and_for_a_few_minutes(): void
    {
        $host = $this->host();
        $stream = $this->waiting($host, StreamDestination::factory()->for($host)->create());
        StreamLicense::factory()->for($this->host())->ready(self::TOKEN)->create();

        $this->withToken(self::TOKEN)->postJson(route('streamer.claim'), ['ticket' => 'the-ticket'])->assertConflict();

        StreamLicense::factory()->for($host)->ready(str_repeat('u', 64))->create();
        $this->travel(6)->minutes();
        $this->withToken(str_repeat('u', 64))->postJson(route('streamer.claim'), ['ticket' => 'the-ticket'])->assertConflict();
        $this->assertSame('starting', $stream->fresh()->status);
    }

    public function test_reports_keep_each_platforms_state_and_its_last_problem(): void
    {
        $host = $this->host();
        StreamLicense::factory()->for($host)->ready(self::TOKEN)->create();
        [$good, $bad] = StreamDestination::factory()->count(2)->for($host)->create(['last_error' => 'Old problem']);
        $stream = LiveStream::factory()->for($host)->to($good, $bad)->create(['seen_at' => now()->subMinutes(3)]);
        $stream->forceFill(['targets' => array_map(fn ($t) => ['status' => 'connecting'] + $t, $stream->targets)])->save();

        $this->withToken(self::TOKEN)->postJson(route('streamer.report'), ['id' => $stream->id, 'ended' => false, 'targets' => [
            ['id' => 'd'.$good->id, 'status' => 'live', 'error' => ''],
            ['id' => 'd'.$bad->id, 'status' => 'failed', 'error' => 'The platform refused the stream key.'],
            ['id' => 'd999', 'status' => 'live', 'error' => ''],
        ]])->assertOk()->assertJsonPath('data.stop', false);

        $stream->refresh();
        $this->assertSame(['live', 'failed'], array_column($stream->targets, 'status'));
        $this->assertTrue($stream->seen_at->gt(now()->subMinute()));
        $this->assertNull($good->fresh()->last_error);
        $this->assertNotNull($good->fresh()->last_used_at);
        $this->assertSame('The platform refused the stream key.', $bad->fresh()->last_error);
    }

    public function test_the_last_report_ends_the_live_video_and_forgets_its_keys(): void
    {
        $host = $this->host();
        StreamLicense::factory()->for($host)->ready(self::TOKEN)->create();
        $stream = LiveStream::factory()->for($host)->to(StreamDestination::factory()->for($host)->create())->create();

        $this->withToken(self::TOKEN)->postJson(route('streamer.report'), ['id' => $stream->id, 'targets' => [], 'ended' => true])->assertOk()->assertJsonPath('data.stop', true);

        $stream->refresh();
        $this->assertSame('ended', $stream->status);
        $this->assertSame('ended', $stream->targets[0]['status']);
        $this->assertArrayNotHasKey('key', $stream->targets[0]);
    }

    public function test_an_app_cannot_report_on_another_accounts_live_video(): void
    {
        StreamLicense::factory()->for($this->host())->ready(self::TOKEN)->create();
        $theirs = LiveStream::factory()->create();

        $this->withToken(self::TOKEN)->postJson(route('streamer.report'), ['id' => $theirs->id, 'targets' => [], 'ended' => true])->assertNotFound();
        $this->assertSame('live', $theirs->fresh()->status);
    }

    public function test_signing_out_in_the_app_frees_the_licence(): void
    {
        $license = StreamLicense::factory()->for($this->host())->ready(self::TOKEN)->create();

        $this->withToken(self::TOKEN)->postJson(route('streamer.deactivate'))->assertOk();
        $this->postJson(route('streamer.deactivate'))->assertUnauthorized();

        $this->assertFalse($license->fresh()->isActivated());
    }
}
