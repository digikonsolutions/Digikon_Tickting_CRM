<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceMonthClose;
use App\Models\AuditLog;
use App\Models\EmployeeLetterDetail;
use App\Models\LeaveRequest;
use App\Models\SalaryInvoice;
use App\Models\User;
use App\Notifications\DocumentNotice;
use App\Services\Payroll\SalaryInvoices;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Attendance starts with the person; salary follows attendance; the invoice is issued when the month closes. */
class SalaryTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-02 08:00');
        $this->employee = User::factory()->create(['role' => Role::Employee, 'name' => 'Eli Employee', 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => Role::Admin, 'name' => 'Ada Admin', 'is_active' => true]);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Karachi'));
    }

    private function salary(User $who, int $amount = 50000): void
    {
        EmployeeLetterDetail::query()->updateOrCreate(['user_id' => $who->id], ['details' => ['monthly_salary' => $amount, 'currency' => 'PKR']]);
    }

    private function punch(string $date, string $in = '10:00', string $out = '16:00'): void
    {
        $this->at("{$date} {$in}");
        $this->actingAs($this->employee->fresh())->postJson('/api/attendance/check-in')->assertOk();
        $this->at("{$date} {$out}");
        $this->postJson('/api/attendance/check-out')->assertOk();
    }

    public function test_nothing_is_counted_before_the_first_day(): void
    {
        $this->at('2026-11-20 12:00');
        $days = $this->actingAs($this->employee)->getJson('/api/attendance/days?from=2026-11-01&to=2026-11-20')->assertOk()->assertJsonPath('summary.absent', 0)->assertJsonPath('summary.target_minutes', 0);
        $this->actingAs($this->admin)->getJson('/api/admin/attendance/overview?date=2026-11-19')->assertJsonPath('counts.absent', 0)->assertJsonPath('rows.0.not_started', true);

        // Their first check-in starts the count: only later gaps are absences.
        $this->punch('2026-11-24');
        $this->at('2026-11-27 09:00');
        $this->getJson('/api/attendance/today');
        $this->actingAs($this->employee->fresh())->getJson('/api/attendance/days?from=2026-11-01&to=2026-11-26')->assertJsonPath('summary.absent', 2);

        // A recorded joining date takes over, and days after it without attendance are absences.
        $this->employee->employeeProfile()->updateOrCreate([], ['join_date' => '2026-11-23']);
        $this->actingAs($this->employee->fresh())->getJson('/api/attendance/days?from=2026-11-01&to=2026-11-26')->assertJsonPath('summary.absent', 3);
    }

    public function test_the_statement_deducts_only_what_the_rules_say(): void
    {
        // November 2026 has 25 working days (Monday to Saturday); one of them is a holiday and is paid.
        $this->salary($this->employee);
        AttendanceHoliday::create(['date' => '2026-11-09', 'name' => 'Iqbal Day']);
        $this->punch('2026-11-17');                                   // starts on Tuesday 17
        $this->punch('2026-11-18', '11:00', '17:00');                 // late: not deducted
        $this->punch('2026-11-19', '10:00', '12:00');                 // half day
        LeaveRequest::create(['user_id' => $this->employee->id, 'type' => 'annual', 'start_date' => '2026-11-20', 'end_date' => '2026-11-20', 'days' => 1, 'reason' => 'x', 'status' => 'approved']);
        LeaveRequest::create(['user_id' => $this->employee->id, 'type' => 'unpaid', 'start_date' => '2026-11-21', 'end_date' => '2026-11-21', 'days' => 1, 'reason' => 'x', 'status' => 'approved']);
        foreach (['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27'] as $date) {
            $this->punch($date);                                      // 28 and 30 are absences
        }

        $this->at('2026-12-02 09:00');
        $data = $this->actingAs($this->employee->fresh())->getJson('/api/my/pay')->assertOk()->json();
        $november = collect($data['months'])->firstWhere('month', '2026-11');
        $this->assertSame('waiting_for_close', $november['state']);
        $this->assertSame(25, $november['working_days']);
        $this->assertSame('2026-11-17', $november['period']['from']);
        $lines = collect($november['deductions'])->pluck('days', 'key')->all();
        // Working days before the 17th: 2-7 (6), 10-14 (5), 16 (1) and the holiday on the 9th = 13.
        $this->assertEquals(['outside' => 13, 'absent' => 2, 'half' => 0.5, 'unpaid' => 1], $lines);
        $this->assertEquals(50000 - (16.5 * 2000), $november['net']);
        $this->assertSame(1, $november['attendance']['late'] >= 1 ? 1 : 0);
    }

    public function test_nobody_without_a_single_check_in_is_invoiced_until_an_administrator_reviews_it(): void
    {
        $missing = User::factory()->create(['role' => Role::Employee, 'name' => 'Mo Missing', 'is_active' => true]);
        $onLeave = User::factory()->create(['role' => Role::Employee, 'name' => 'Lee Leave', 'is_active' => true]);
        foreach ([$this->employee, $missing, $onLeave] as $person) {
            $this->salary($person);
            $person->employeeProfile()->updateOrCreate([], ['join_date' => '2026-11-02']);
        }
        LeaveRequest::create(['user_id' => $onLeave->id, 'type' => 'annual', 'start_date' => '2026-11-02', 'end_date' => '2026-11-30', 'days' => 25, 'reason' => 'x', 'status' => 'approved']);
        $this->punch('2026-11-30');

        $this->at('2026-12-02 11:00');
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/close')->assertOk();
        // One check-in is enough to be invoiced, and so is a month of approved leave; no check-in with absences is not.
        $this->assertEqualsCanonicalizing([$this->employee->id, $onLeave->id], SalaryInvoice::query()->pluck('user_id')->all());
        Notification::assertNotSentTo($missing, DocumentNotice::class);
        $this->getJson('/api/admin/attendance/months/2026-11/invoices')
            ->assertJsonCount(1, 'held')->assertJsonPath('held.0.employee', 'Mo Missing')->assertJsonPath('held.0.absent_days', 25)->assertJsonCount(0, 'without_salary');
        $pay = $this->actingAs($missing->fresh())->getJson('/api/my/pay')->assertJsonCount(0, 'invoices')->json('months');
        $this->assertSame('held', collect($pay)->firstWhere('month', '2026-11')['state']);

        // Issuing what is missing still holds it; only naming the person issues it.
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/invoices')->assertJsonPath('issued_now', 0)->assertJsonCount(1, 'held');
        $this->postJson('/api/admin/attendance/months/2026-11/invoices', ['reviewed' => ['all']])->assertUnprocessable();
        $this->postJson('/api/admin/attendance/months/2026-11/invoices', ['reviewed' => [$missing->id]])
            ->assertOk()->assertJsonPath('issued_now', 1)->assertJsonCount(0, 'held')->assertJsonCount(3, 'invoices');
        $this->actingAs($missing->fresh())->getJson('/api/my/pay')->assertJsonCount(1, 'invoices');
        $this->actingAs($missing)->postJson('/api/admin/attendance/months/2026-11/invoices', ['reviewed' => [$missing->id]])->assertForbidden();

        // After reopening, the review starts again.
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/reopen', ['reason' => 'Attendance was missing.'])->assertOk();
        $this->postJson('/api/admin/attendance/months/2026-11/close')->assertOk();
        $this->getJson('/api/admin/attendance/months/2026-11/invoices')->assertJsonCount(1, 'held');
    }

    /** Runs `$meanwhile` once, while the invoice's figures are being read: what a second request could do just then. */
    private function whileCalculating(\Closure $meanwhile): void
    {
        $done = false;
        DB::listen(function ($query) use (&$done, $meanwhile): void {
            if (! $done && str_contains($query->sql, 'attendance_holidays')) {
                $done = true;
                $meanwhile();
            }
        });
    }

    /** A closed month in which the employee still has no invoice. */
    private function closedMonthWithoutInvoice(): void
    {
        $this->punch('2026-11-30');
        $this->at('2026-12-02 11:00');
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/close')->assertOk();
        $this->salary($this->employee);
    }

    public function test_an_invoice_issued_meanwhile_is_not_issued_twice(): void
    {
        $this->closedMonthWithoutInvoice();
        $this->whileCalculating(fn () => SalaryInvoice::create([
            'user_id' => $this->employee->id, 'month' => '2026-11', 'revision' => 1, 'number' => 'DK-OTHER-REQUEST',
            'data' => [], 'issued_by' => $this->admin->id, 'issued_at' => now(),
        ]));

        $result = app(SalaryInvoices::class)->issue('2026-11', $this->admin);

        $this->assertSame(0, $result['issued']);
        $this->assertSame('DK-OTHER-REQUEST', SalaryInvoice::query()->whereNull('voided_at')->sole()->number);
    }

    public function test_nothing_is_issued_if_the_month_is_reopened_meanwhile(): void
    {
        $this->closedMonthWithoutInvoice();
        $this->whileCalculating(fn () => AttendanceMonthClose::query()->where('month', '2026-11')->update(['closed_at' => null]));

        $this->assertSame(0, app(SalaryInvoices::class)->issue('2026-11', $this->admin)['issued']);
        $this->assertSame(0, SalaryInvoice::query()->count());
    }

    public function test_issuing_releasing_and_viewing_are_audited(): void
    {
        $missing = User::factory()->create(['role' => Role::Employee, 'name' => 'Mo Missing', 'is_active' => true]);
        foreach ([$this->employee, $missing] as $person) {
            $this->salary($person);
            $person->employeeProfile()->updateOrCreate([], ['join_date' => '2026-11-02']);
        }
        $this->punch('2026-11-30');
        $this->at('2026-12-02 11:00');
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/close')->assertOk();
        $logged = fn (string $action): int => AuditLog::query()->where(['action' => $action, 'user_id' => $this->admin->id])->count();
        $this->assertSame([1, 0, 0], [$logged('issued_salary_invoice'), $logged('released_held_invoice'), $logged('viewed_salary_month')]);

        $this->getJson('/api/admin/attendance/months/2026-11/invoices')->assertOk();
        $this->postJson('/api/admin/attendance/months/2026-11/invoices', ['reviewed' => [$missing->id]])->assertOk();
        $this->assertSame([1, 1, 2], [$logged('issued_salary_invoice'), $logged('released_held_invoice'), $logged('viewed_salary_month')]);
        $this->assertSame(
            SalaryInvoice::query()->where('user_id', $missing->id)->value('id'),
            AuditLog::query()->where('action', 'released_held_invoice')->value('subject_id'),
        );
    }

    public function test_a_salary_without_a_start_date_is_listed_as_not_started(): void
    {
        $new = User::factory()->create(['role' => Role::Employee, 'name' => 'Nia New', 'is_active' => true]);
        $this->salary($new);
        $this->punch('2026-11-30');
        $this->at('2026-12-02 11:00');
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/close')->assertOk();
        $this->getJson('/api/admin/attendance/months/2026-11/invoices')
            ->assertJsonPath('not_started', ['Nia New'])->assertJsonCount(0, 'held')->assertJsonPath('without_salary', ['Eli Employee']);

        // A joining date after the month means nothing is owed for it, so they are no longer listed.
        $new->employeeProfile()->updateOrCreate([], ['join_date' => '2026-12-01']);
        $this->getJson('/api/admin/attendance/months/2026-11/invoices')->assertJsonPath('not_started', []);
    }

    public function test_a_cancelled_invoice_is_marked_void(): void
    {
        $this->salary($this->employee);
        $this->punch('2026-11-30');
        $this->at('2026-12-02 11:00');
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/close')->assertOk();
        $invoice = SalaryInvoice::query()->sole();
        $this->assertStringNotContainsString('<strong>VOID</strong>', app(SalaryInvoices::class)->html($invoice));
        $this->assertStringNotContainsString('VOID', $this->get("/api/admin/attendance/invoices/{$invoice->id}/pdf")->assertOk()->headers->get('Content-Disposition'));

        $this->postJson('/api/admin/attendance/months/2026-11/reopen', ['reason' => 'A day was wrong.'])->assertOk();
        $this->assertStringContainsString('<strong>VOID</strong>', app(SalaryInvoices::class)->html($invoice->fresh()));
        $response = $this->get("/api/admin/attendance/invoices/{$invoice->id}/pdf")->assertOk();
        $this->assertStringContainsString("{$invoice->number}-VOID.pdf", $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_every_salary_change_is_kept_encrypted_with_old_and_new_amounts(): void
    {
        config(['letters.enabled' => true]);
        $url = "/api/admin/employees/{$this->employee->id}/letters";
        $this->actingAs($this->admin)->patchJson($url, ['monthly_salary' => 50000])->assertOk();
        $this->patchJson($url, ['designation' => 'Developer'])->assertOk()->assertJsonCount(1, 'salary_history');
        $this->patchJson($url, ['monthly_salary' => 90000])->assertOk();
        $history = $this->patchJson($url, ['monthly_salary' => null])->assertOk()->assertJsonCount(3, 'salary_history')->json('salary_history');

        $this->assertNull($history[0]['to']);
        $this->assertEquals(['amount' => 90000, 'currency' => 'PKR'], $history[0]['from']);
        $this->assertEquals(50000, $history[1]['from']['amount']);
        $this->assertNull($history[2]['from']);
        $this->assertSame('Ada Admin', $history[1]['changed_by']);
        foreach (DB::table('salary_changes')->pluck('data') as $stored) {
            $this->assertStringNotContainsString('90000', $stored);
        }
        $this->actingAs($this->employee)->getJson($url)->assertForbidden();
    }

    public function test_closing_the_month_issues_invoices_that_only_their_owner_can_read(): void
    {
        $other = User::factory()->create(['role' => Role::Employee, 'name' => 'No Salary', 'is_active' => true]);
        $this->salary($this->employee);
        $this->punch('2026-11-30');
        $this->actingAs($other)->postJson('/api/attendance/check-in')->assertOk();
        $this->postJson('/api/attendance/check-out')->assertOk();

        $this->at('2026-12-02 11:00');
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/close')->assertOk();
        $invoice = SalaryInvoice::query()->sole();
        $this->assertSame('DK-202611-'.str_pad((string) $this->employee->id, 4, '0', STR_PAD_LEFT), $invoice->number);
        $this->assertStringNotContainsString('50000', (string) DB::table('salary_invoices')->value('data'));
        Notification::assertSentTo($this->employee, DocumentNotice::class, fn (DocumentNotice $n) => ! str_contains($n->payload['body'], '2,000'));
        $this->getJson('/api/admin/attendance/months/2026-11/invoices')->assertJsonCount(1, 'invoices')->assertJsonPath('without_salary.0', 'No Salary');

        // The salary changes later: the issued invoice does not.
        $this->salary($this->employee, 90000);
        $this->actingAs($this->employee->fresh())->getJson('/api/my/pay')->assertJsonPath('invoices.0.statement.monthly_salary', 50000)->assertJsonCount(1, 'months');
        $this->assertStringStartsWith('%PDF', $this->get("/api/my/pay/{$invoice->id}/pdf")->assertOk()->getContent());
        $this->actingAs($other)->getJson("/api/my/pay/{$invoice->id}/pdf")->assertNotFound();
        $this->getJson('/api/my/pay')->assertJsonPath('salary_on_record', false)->assertJsonCount(0, 'invoices');
        $this->getJson("/api/admin/attendance/invoices/{$invoice->id}/pdf")->assertForbidden();

        // A salary added afterwards can be issued without reopening.
        $this->salary($other, 30000);
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/invoices')->assertOk()->assertJsonPath('issued_now', 1)->assertJsonCount(2, 'invoices');

        // Reopening voids them; closing again gives a new revision.
        $this->postJson('/api/admin/attendance/months/2026-11/reopen', ['reason' => 'A day was wrong.'])->assertOk();
        $this->actingAs($this->employee->fresh())->getJson("/api/my/pay/{$invoice->id}/pdf")->assertNotFound();
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/months/2026-11/close')->assertOk();
        $this->assertTrue(SalaryInvoice::query()->where('user_id', $this->employee->id)->whereNull('voided_at')->sole()->number === $invoice->number.'-R2');
    }
}
