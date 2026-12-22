<?php

namespace Tests\Feature\Recordings;

use App\Models\CloudApp;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A video made in the video editor, uploaded from the browser to the person's
 * own YouTube channel (editor.youtube), on every plan: Meetly opens the
 * resumable upload on a channel connected in Settings › Live streaming and
 * checks the video on that channel once YouTube has it.
 */
class VideoEditorYouTubeTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status&upload_id=YT123';

    private const UPLOAD = 'yt_k3x9w2a1';

    private const VIDEO = 'dQw4w9WgXcQ';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->postJson(route('editor.youtube'), ['step' => 'channels'])->assertUnauthorized();
    }

    public function test_the_editor_names_the_connected_channels_and_where_to_connect_more(): void
    {
        $channel = $this->channel(['name' => 'Coach Lia']);
        $user = $channel->user;
        $this->channel(['name' => 'Another channel'], $user);
        $this->channel(['name' => 'Somebody else’s channel']);
        StreamDestination::factory()->facebookPage()->create(['user_id' => $user->id, 'name' => 'Lia’s Page']);

        $response = $this->actingAs($user)->get(route('editor', ['frame' => 1]))->assertOk();
        $config = $response->viewData('config');

        $this->assertSame(['Another channel', 'Coach Lia'], array_column($config['youtube'], 'name'));
        $this->assertSame(['id', 'name', 'picture'], array_keys($config['youtube'][0]));
        $this->assertSame(route('editor.youtube'), $config['routes']['youtube']);
        $this->assertSame(route('streaming.index').'#youtube', $config['routes']['connectYouTube']);
        $this->assertNull($config['routes']['connectCloud'], 'No Google Drive or Dropbox is offered until Meetly has one set up.');
        $response->assertDontSee($channel->access_token, false)->assertDontSee($channel->refresh_token, false);

        CloudApp::factory()->create();
        $this->assertSame(route('cloud.index'), $this->get(route('editor', ['frame' => 1]))->viewData('config')['routes']['connectCloud']);
    }

    public function test_a_free_plan_video_goes_to_the_chosen_channel_and_is_checked_there(): void
    {
        $channel = $this->channel();
        $this->assertFalse($channel->user->isPaying());
        Http::fake([
            'www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200, ['Location' => self::SESSION]),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => [[
                'id' => self::VIDEO,
                'snippet' => ['channelId' => $channel->external_id, 'title' => 'Coaching highlights'],
                'status' => ['uploadStatus' => 'uploaded', 'privacyStatus' => 'unlisted'],
            ]]]),
        ]);

        $this->actingAs($channel->user)->postJson(route('editor.youtube'), [
            'step' => 'start', 'upload' => self::UPLOAD, 'channel' => $channel->id, 'bytes' => 5_000_000, 'name' => 'Coaching edited.mp4',
            'title' => 'Coaching <highlights>', 'description' => 'Part one', 'privacy' => 'unlisted', 'forKids' => false,
        ], ['Origin' => $this->origin()])
            ->assertOk()
            ->assertJsonPath('data', ['kind' => 'google', 'url' => self::SESSION, 'where' => 'YouTube', 'name' => $channel->name]);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet%2Cstatus')
            && $r->hasHeader('Authorization', 'Bearer '.$channel->access_token)
            && $r->hasHeader('Origin', $this->origin()) && $r->hasHeader('X-Upload-Content-Length', '5000000')
            && $r['snippet']['title'] === 'Coaching highlights' && $r['snippet']['description'] === 'Part one'
            && $r['status']['privacyStatus'] === 'unlisted' && $r['status']['selfDeclaredMadeForKids'] === false);

        $this->postJson(route('editor.youtube'), ['step' => 'done', 'upload' => self::UPLOAD, 'fileId' => self::VIDEO])
            ->assertOk()
            ->assertJsonPath('message', 'It’s on YouTube.')
            ->assertJsonPath('data.cloud.url', 'https://www.youtube.com/watch?v='.self::VIDEO)
            ->assertJsonPath('data.cloud.studioUrl', 'https://studio.youtube.com/video/'.self::VIDEO.'/edit')
            ->assertJsonPath('data.cloud.privacy', 'unlisted')
            ->assertJsonPath('data.cloud.channel', $channel->name);

        $this->postJson(route('editor.youtube'), ['step' => 'done', 'upload' => self::UPLOAD, 'fileId' => self::VIDEO])
            ->assertStatus(422)->assertJsonPath('message', 'Start uploading the video first.');
    }

    public function test_a_video_youtube_does_not_have_on_that_channel_is_not_called_uploaded(): void
    {
        $channel = $this->channel();
        Http::fake([
            'www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200, ['Location' => self::SESSION]),
            'www.googleapis.com/youtube/v3/videos*' => Http::sequence()
                ->push(['items' => [['id' => self::VIDEO, 'snippet' => ['channelId' => 'UCsomebodyElse'], 'status' => ['uploadStatus' => 'uploaded']]]])
                ->push(['items' => [['id' => self::VIDEO, 'snippet' => ['channelId' => $channel->external_id], 'status' => ['uploadStatus' => 'rejected', 'rejectionReason' => 'length']]]]),
        ]);
        $this->actingAs($channel->user)->postJson(route('editor.youtube'), $this->start($channel))->assertOk();

        $this->postJson(route('editor.youtube'), ['step' => 'done', 'upload' => self::UPLOAD, 'fileId' => self::VIDEO])
            ->assertStatus(422)->assertJsonPath('message', 'YouTube does not have that video on “'.$channel->name.'”. Upload it again.');
        $this->postJson(route('editor.youtube'), ['step' => 'done', 'upload' => self::UPLOAD, 'fileId' => self::VIDEO])
            ->assertStatus(422)->assertJsonPath('message', 'YouTube takes videos longer than 15 minutes only from channels with a verified phone number. Verify yours at youtube.com/verify, then upload it again.');
    }

    public function test_youtube_saying_the_channel_reached_its_daily_uploads_is_passed_on(): void
    {
        $channel = $this->channel();
        Http::fake(['www.googleapis.com/upload/youtube/v3/videos*' => Http::response(['error' => ['code' => 400, 'message' => 'Upload limit', 'errors' => [['reason' => 'uploadLimitExceeded']]]], 400)]);

        $this->actingAs($channel->user)->postJson(route('editor.youtube'), $this->start($channel))
            ->assertStatus(422)->assertJsonPath('message', 'This channel has uploaded as many videos as YouTube allows for today. Try again tomorrow.');
    }

    public function test_only_the_persons_own_connected_channel_takes_a_video(): void
    {
        $user = User::factory()->create();
        StreamApp::factory()->youtube()->create(['user_id' => $user->id]);
        $strangers = $this->channel();
        $withoutProject = StreamDestination::factory()->youtubeChannel()->create();

        foreach ([[$user, $strangers], [$withoutProject->user, $withoutProject]] as [$who, $channel]) {
            $this->actingAs($who)->postJson(route('editor.youtube'), $this->start($channel))
                ->assertStatus(422)->assertJsonPath('message', 'That YouTube channel is not connected any more. Connect it again in Settings › Live streaming.');
        }
        Http::assertNothingSent();
    }

    public function test_done_comes_only_after_start_by_the_same_person(): void
    {
        $channel = $this->channel();
        $other = $this->channel();
        Http::fake(['www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200, ['Location' => self::SESSION])]);
        $this->actingAs($channel->user)->postJson(route('editor.youtube'), $this->start($channel))->assertOk();

        $this->actingAs($other->user)->postJson(route('editor.youtube'), ['step' => 'done', 'upload' => self::UPLOAD, 'fileId' => self::VIDEO])
            ->assertStatus(422)->assertJsonPath('message', 'Start uploading the video first.');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badForms(): array
    {
        return [
            'no title' => [['title' => ''], 'Give the video a title.'],
            'who can watch is not YouTube’s' => [['privacy' => 'friends'], 'Choose who can watch it: private, unlisted or public.'],
            'no channel' => [['channel' => null], 'Choose the YouTube channel.'],
            'an upload id with odd characters' => [['upload' => '../x'], 'The upload field must only contain letters, numbers, dashes, and underscores.'],
        ];
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('badForms')]
    public function test_what_youtube_needs_is_asked_for(array $change, string $message): void
    {
        $channel = $this->channel();

        $this->actingAs($channel->user)->postJson(route('editor.youtube'), array_replace($this->start($channel), $change))
            ->assertStatus(422)->assertJsonPath('message', $message);
        Http::assertNothingSent();
    }

    public function test_the_channels_are_read_again_after_connecting_in_another_tab(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->postJson(route('editor.youtube'), ['step' => 'channels'])->assertOk()->assertJsonPath('data', []);

        $channel = $this->channel(['name' => 'Coach Lia'], $user);
        $this->postJson(route('editor.youtube'), ['step' => 'channels'])
            ->assertOk()->assertJsonPath('data', [['id' => $channel->id, 'name' => 'Coach Lia', 'picture' => null]]);
    }

    public function test_an_account_on_hold_uploads_nothing(): void
    {
        $channel = $this->channel([], User::factory()->suspended()->create());

        $this->actingAs($channel->user)->postJson(route('editor.youtube'), $this->start($channel))->assertForbidden();
        Http::assertNothingSent();
    }

    /**
     * A YouTube channel connected through its owner's Google project.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function channel(array $attributes = [], ?User $user = null): StreamDestination
    {
        $user ??= User::factory()->create();
        StreamApp::firstOrCreate(['user_id' => $user->id, 'platform' => 'youtube'], StreamApp::factory()->youtube()->make(['user_id' => $user->id])->only(['client_id', 'client_secret']));

        return StreamDestination::factory()->youtubeChannel()->create(['user_id' => $user->id, 'picture_url' => null] + $attributes);
    }

    /** @return array<string, mixed> */
    private function start(StreamDestination $channel): array
    {
        return ['step' => 'start', 'upload' => self::UPLOAD, 'channel' => $channel->id, 'bytes' => 3000, 'title' => 'Coaching', 'privacy' => 'private', 'forKids' => false];
    }

    /** This site's own address, as a browser sends it in Origin. */
    private function origin(): string
    {
        $url = parse_url(url('/'));

        return $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
    }
}
