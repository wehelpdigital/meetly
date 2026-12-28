<?php

namespace Tests\Feature\App;

use App\Mail\PasswordChangedMail;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Laravel Cloud runs no queue worker for LemonJuice, so the scheduler empties
 * the queue every minute: queued e-mails (sign-in links, support replies) and
 * jobs (the client sync to DS AXIS) go out within about a minute.
 */
class QueueWorkerTest extends TestCase
{
    use RefreshDatabase;

    private function worker(): Event
    {
        $events = collect(app(Schedule::class)->events())->filter(fn (Event $event) => str_contains((string) $event->command, 'queue:work'));
        $this->assertCount(1, $events);

        return $events->first();
    }

    public function test_the_scheduler_empties_the_queue_every_minute_one_run_at_a_time(): void
    {
        $worker = $this->worker();

        $this->assertSame('* * * * *', $worker->expression);
        $this->assertTrue($worker->withoutOverlapping);
        $this->assertTrue($worker->runInBackground);
        $this->assertStringContainsString('--stop-when-empty', $worker->command);
        // it stops before the next minute's run starts
        $this->assertSame(1, preg_match('/--max-time=(\d+)/', $worker->command, $maxTime));
        $this->assertLessThan(60, (int) $maxTime[1]);
    }

    public function test_the_scheduled_run_sends_what_waited_in_the_queue(): void
    {
        config(['queue.default' => 'database']);
        $user = User::factory()->create(['email' => 'ana@example.com']);
        Mail::to($user)->queue(new PasswordChangedMail($user));
        $this->assertSame(1, DB::table('jobs')->count());

        Artisan::call((string) preg_replace('/^.*?artisan[\'"]?\s+/', '', $this->worker()->command));

        $this->assertSame(0, DB::table('jobs')->count());
        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame('ana@example.com', $sent->first()->getEnvelope()->getRecipients()[0]->getAddress());
    }
}
