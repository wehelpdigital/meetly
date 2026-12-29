<?php

namespace Tests\Feature\Recordings;

use App\Models\User;
use App\Services\Mother\MotherSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

/**
 * The video editor's "Schedule in DS AXIS" (editor.axis), for LemonJuice admins only: the finished video goes
 * into DS AXIS Studio piece by piece through LemonJuice, then is scheduled with the Scheduler there. DS AXIS
 * does the work; this passes each step on, signed, as the signed-in admin.
 */
class VideoEditorAxisTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    private const KEY = 'k3x9w2a1k3x9w2a1k3x9w2a1k3x9w2a1k3x9w2a1k3x9w2a1';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->linkAxis();
        $this->admin = User::factory()->admin()->create(['name' => 'Mia Reyes', 'email' => 'mia@lemonjuice.test']);
    }

    public function test_only_admins_get_it(): void
    {
        $this->postJson(route('editor.axis'), ['step' => 'accounts'])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson(route('editor.axis'), ['step' => 'accounts'])->assertForbidden();

        $this->assertNull($this->actingAs(User::factory()->create())->get(route('editor', ['frame' => 1]))->assertOk()->viewData('config')['axis']);
        $this->assertSame(['url' => route('editor.axis')], $this->actingAs($this->admin)->get(route('editor', ['frame' => 1]))->assertOk()->viewData('config')['axis']);

        // not linked to DS AXIS: nothing to offer
        config(['meetly.mother.token' => '']);
        $this->assertNull($this->actingAs($this->admin)->get(route('editor', ['frame' => 1]))->assertOk()->viewData('config')['axis']);
        $this->actingAs($this->admin)->postJson(route('editor.axis'), ['step' => 'accounts'])->assertStatus(503);
    }

    public function test_it_asks_ds_axis_where_the_video_can_go_for_this_admin(): void
    {
        $this->fakeAxis(['/admin/studio*' => Http::response(['data' => [
            'owner' => ['name' => 'Mia', 'email' => 'mia@lemonjuice.test'],
            'brands' => [['id' => 1, 'name' => 'anee.io', 'accounts' => [['id' => 5, 'platform' => 'facebook', 'name' => 'anee.io Page', 'status' => 'connected']]]],
            'platforms' => ['facebook' => ['label' => 'Facebook Page', 'captionMax' => 5000, 'maxSeconds' => 900]],
        ]])]);

        $this->actingAs($this->admin)->postJson(route('editor.axis'), ['step' => 'accounts'])->assertOk()
            ->assertJsonPath('data.brands.0.accounts.0.name', 'anee.io Page');

        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === $this->axisUrl.'/api/meetly/v1/admin/studio?email=mia%40lemonjuice.test'
            && $r->header('X-Meetly-Signature')[0] === MotherSignature::sign($this->axisSecret, (int) $r->header('X-Meetly-Timestamp')[0],
                MotherSignature::requestLine('GET', '/api/meetly/v1/admin/studio', ['email' => 'mia@lemonjuice.test'])));
    }

    public function test_the_video_goes_in_pieces_with_each_pieces_key_and_number_signed(): void
    {
        $this->fakeAxis([
            '/admin/studio/uploads' => Http::response(['data' => ['uploadKey' => self::KEY, 'chunkSize' => 5242880, 'media' => ['id' => 44]]]),
            '/admin/studio/uploads/chunk*' => Http::response(['data' => ['received' => 9]]),
            '/admin/studio/uploads/finish' => Http::response(['data' => ['id' => 44, 'status' => 'ready', 'composer' => 'https://axis.test/studio-scheduler?media=44']]),
        ]);

        $this->actingAs($this->admin)->postJson(route('editor.axis'), ['step' => 'start', 'name' => 'Launch.mp4', 'mime' => 'video/mp4', 'size' => 9])->assertOk()
            ->assertJsonPath('data.uploadKey', self::KEY);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/admin/studio/uploads')
            && $r['email'] === 'mia@lemonjuice.test' && $r['size'] === 9 && $r['by'] === ['name' => 'Mia Reyes', 'email' => 'mia@lemonjuice.test']);

        $this->actingAs($this->admin)->call('POST', route('editor.axis', ['step' => 'piece', 'key' => self::KEY, 'index' => 0]), [], [], [],
            $this->transformHeadersToServerVars(['Content-Type' => 'application/octet-stream', 'Accept' => 'application/json']), 'videobyte')->assertOk()
            ->assertJsonPath('data.received', 9);
        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), '/admin/studio/uploads/chunk?')) {
                return false;
            }
            $ts = (int) $r->header('X-Meetly-Timestamp')[0];

            return $r->body() === 'videobyte'
                && str_ends_with($r->url(), '?key='.self::KEY.'&index=0')
                && $r->header('X-Meetly-Signature')[0] === MotherSignature::sign($this->axisSecret, $ts, 'videobyte')
                && $r->header('X-Meetly-Part')[0] === hash_hmac('sha256', $ts.'.'.self::KEY.'.0', $this->axisSecret);
        });

        $this->actingAs($this->admin)->postJson(route('editor.axis'), ['step' => 'finish', 'key' => self::KEY, 'width' => 1080, 'height' => 1920, 'duration' => 12.5])->assertOk()
            ->assertJsonPath('data.composer', 'https://axis.test/studio-scheduler?media=44');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/admin/studio/uploads/finish') && $r['key'] === self::KEY && $r['width'] === 1080 && $r['duration'] === 12.5);

        // an empty piece never goes on
        $this->actingAs($this->admin)->call('POST', route('editor.axis', ['step' => 'piece', 'key' => self::KEY, 'index' => 1]), [], [], [],
            $this->transformHeadersToServerVars(['Content-Type' => 'application/octet-stream', 'Accept' => 'application/json']), '')->assertStatus(422);
    }

    public function test_it_schedules_with_the_choices_and_says_what_the_scheduler_refused(): void
    {
        $answers = [
            Http::response(['data' => ['id' => 90, 'message' => 'Scheduled for Thu, Dec 31, 7:00 PM.', 'url' => 'https://axis.test/studio-scheduler?post=90']]),
            Http::response(['message' => 'That time has already passed. Pick a time ahead, or "Post now".'], 422),
        ];
        $this->fakeAxis(['/admin/studio/posts' => function () use (&$answers) {
            return array_shift($answers);
        }]);
        $post = [
            'step' => 'schedule', 'mediaId' => 44, 'title' => 'Launch day', 'caption' => 'Bagong labas!', 'when' => 'later', 'scheduledAt' => '2026-12-31 19:00',
            'targets' => [['accountId' => 5, 'options' => ['as' => 'reel']], ['accountId' => 6, 'options' => ['privacy' => 'unlisted', 'title' => 'On YouTube']]],
        ];

        $this->actingAs($this->admin)->postJson(route('editor.axis'), $post)->assertOk()
            ->assertJsonPath('message', 'Scheduled for Thu, Dec 31, 7:00 PM.')
            ->assertJsonPath('data.url', 'https://axis.test/studio-scheduler?post=90');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/admin/studio/posts') && $r['email'] === 'mia@lemonjuice.test' && $r['mediaId'] === 44
            && $r['when'] === 'later' && $r['scheduledAt'] === '2026-12-31 19:00' && $r['by']['name'] === 'Mia Reyes'
            && $r['targets'] === [['accountId' => 5, 'options' => ['as' => 'reel']], ['accountId' => 6, 'options' => ['privacy' => 'unlisted', 'title' => 'On YouTube']]]);

        $this->actingAs($this->admin)->postJson(route('editor.axis'), $post)->assertStatus(422)
            ->assertJsonPath('message', 'That time has already passed. Pick a time ahead, or "Post now".');

        $this->actingAs($this->admin)->postJson(route('editor.axis'), ['step' => 'schedule', 'mediaId' => 44, 'when' => 'now'])->assertStatus(422)
            ->assertJsonPath('message', 'Tick at least one account to post to.');
    }
}
