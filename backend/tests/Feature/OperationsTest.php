<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Services\ErrorAlerts;
use App\Services\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/** The administrator's second sign-in step, error notes, the scheduler heartbeat and database copies. */
class OperationsTest extends TestCase
{
    use RefreshDatabase;

    private const WORD = 'Qa-Test-Only-1234!';

    private function admin(): User
    {
        return User::factory()->create(['role' => Role::Admin, 'email' => 'qa-admin@example.test', 'password' => Hash::make(self::WORD)]);
    }

    private function signIn(array $extra = [])
    {
        auth('web')->logout();

        return $this->postJson('/api/auth/login', ['email' => 'qa-admin@example.test', 'password' => self::WORD, ...$extra]);
    }

    public function test_codes_follow_the_published_example(): void
    {
        $this->assertSame('287082', app(TwoFactor::class)->codeAt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1));
    }

    public function test_an_admin_turns_the_second_step_on_signs_in_with_it_and_off_again(): void
    {
        $this->travelTo('2027-01-05 10:00:00');
        $admin = $this->admin();
        $codes = app(TwoFactor::class);
        $this->actingAs($admin)->postJson('/api/auth/two-factor', ['password' => 'wrong'])->assertStatus(422);
        $secret = $this->actingAs($admin)->postJson('/api/auth/two-factor', ['password' => self::WORD])->assertOk()->json('secret');
        // Not on until the app has shown a right code.
        $this->signIn()->assertOk();
        $this->actingAs($admin->fresh())->postJson('/api/auth/two-factor/confirm', ['code' => '000000x'])->assertStatus(422);
        $recovery = $this->postJson('/api/auth/two-factor/confirm', ['code' => $codes->codeAt($secret, $codes->step())])->assertOk()->json('recovery_codes');
        $this->assertCount(8, $recovery);

        $this->signIn()->assertStatus(422)->assertJsonPath('two_factor_required', true);
        $this->signIn(['password' => 'wrong'])->assertStatus(422)->assertJsonMissingPath('two_factor_required');
        // The code used to switch it on cannot be used again; the next one works once.
        $this->signIn(['code' => $codes->codeAt($secret, $codes->step())])->assertStatus(422);
        $this->travelTo('2027-01-05 10:01:00');
        $now = $codes->codeAt($secret, $codes->step());
        $this->signIn(['code' => $now])->assertOk();
        $this->signIn(['code' => $now])->assertStatus(422);
        $this->signIn(['code' => $recovery[0]])->assertOk();
        $this->signIn(['code' => $recovery[0]])->assertStatus(422);

        $this->actingAs($admin->fresh())->deleteJson('/api/auth/two-factor', ['password' => self::WORD, 'code' => $recovery[1]])->assertOk();
        $this->signIn()->assertOk();
    }

    public function test_only_an_admin_has_the_second_step_and_the_server_can_switch_it_off(): void
    {
        $employee = User::factory()->create(['role' => Role::Employee]);
        $this->actingAs($employee)->getJson('/api/auth/two-factor')->assertForbidden();
        $admin = $this->admin();
        $admin->forceFill(['two_factor_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'two_factor_enabled_at' => now()])->save();
        $this->artisan('admin:two-factor-off', ['email' => 'qa-admin@example.test'])->assertSuccessful();
        $this->signIn()->assertOk();
    }

    public function test_an_unexpected_error_is_reported_once_without_its_message(): void
    {
        config(['operations.error_email' => 'qa-alerts@example.test']);
        $sent = [];
        $this->partialMock(ErrorAlerts::class, function ($mock) use (&$sent): void {
            $mock->shouldReceive('mail')->andReturnUsing(function (string $to, string $subject, string $body) use (&$sent): void {
                $sent[] = $body;
            });
        });
        $error = new RuntimeException('secret detail of a person');
        report($error);
        report($error);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('RuntimeException', $sent[0]);
        $this->assertStringNotContainsString('secret detail', $sent[0]);
    }

    public function test_the_scheduler_address_fails_when_the_scheduler_has_stopped(): void
    {
        Cache::forget('scheduler:last_run');
        $this->getJson('/api/health/scheduler')->assertStatus(503);
        Cache::forever('scheduler:last_run', now()->toIso8601String());
        $this->getJson('/api/health/scheduler')->assertOk();
        $this->travel(11)->minutes();
        $this->getJson('/api/health/scheduler')->assertStatus(503);
    }

    public function test_a_database_copy_is_written_and_old_ones_removed(): void
    {
        $folder = storage_path('framework/testing/backups-'.uniqid());
        $source = $folder.'-source.sqlite';
        file_put_contents($source, 'pretend database');
        mkdir($folder, 0700, true);
        file_put_contents($old = $folder.'/db-20200101-000000.sql.gz', 'old');
        touch($old, now()->subDays(30)->getTimestamp());
        $default = config('database.default');
        config(['operations.backup.path' => $folder, 'database.connections.qa_copy' => ['driver' => 'sqlite', 'database' => $source], 'database.default' => 'qa_copy']);

        try {
            $this->artisan('backup:database')->assertSuccessful();
        } finally {
            config(['database.default' => $default]);
        }

        $files = glob($folder.'/db-*.sql.gz');
        $this->assertCount(1, $files);
        $this->assertSame('pretend database', implode('', gzfile($files[0])));
        array_map('unlink', [...$files, $source]);
        rmdir($folder);
    }
}
