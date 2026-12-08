<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_grants_and_revokes_admin_rights_by_email(): void
    {
        $first = User::factory()->create(['email' => 'mia@example.ph', 'name' => 'Mia Reyes']);
        $second = User::factory()->create(['email' => 'ana@example.ph']);

        $this->artisan('meetly:admin', ['email' => 'MIA@example.ph'])->expectsOutputToContain('Mia Reyes is now an admin.')->assertSuccessful();
        $this->assertTrue($first->fresh()->is_admin);
        $row = AdminAction::query()->where('action', 'admin.granted')->firstOrFail();
        $this->assertSame([null, $first->id, 'console'], [$row->admin_id, $row->target_user_id, $row->details['by']['via'] ?? null]);
        $this->assertSame('Console', $row->actorLabel());

        $this->artisan('meetly:admin', ['email' => 'ana@example.ph'])->assertSuccessful();
        $this->artisan('meetly:admin', ['email' => 'ana@example.ph', '--revoke' => true])->expectsOutputToContain('is no longer an admin.')->assertSuccessful();
        $this->assertFalse($second->fresh()->is_admin);
    }

    public function test_it_refuses_unknown_emails_and_the_last_admin(): void
    {
        User::factory()->admin()->create(['email' => 'mia@example.ph']);

        $this->artisan('meetly:admin', ['email' => 'nobody@example.ph'])->assertFailed();
        $this->artisan('meetly:admin', ['email' => 'mia@example.ph', '--revoke' => true])->expectsOutputToContain('last admin')->assertFailed();
        $this->assertSame(1, User::query()->where('is_admin', true)->count());
    }
}
