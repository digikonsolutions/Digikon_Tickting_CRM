<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\User;
use App\Support\MailBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** An employee tied to an agency (agency_id) sees that agency's brand; a shared employee keeps the Digikon look. */
class EmployeeAgencyBrandingTest extends TestCase
{
    use RefreshDatabase;

    private function agency(): Agency
    {
        $agency = Agency::create(['name' => 'Northwind Internal']);
        $agency->branding()->create(['display_name' => 'Northwind', 'primary_color' => '#0F766E', 'tagline' => 'Websites that work']);

        return $agency;
    }

    public function test_an_employee_tied_to_an_agency_gets_its_brand_and_portal(): void
    {
        $agency = $this->agency();
        $employee = User::factory()->create(['role' => Role::Employee, 'agency_id' => $agency->id]);

        $payload = $this->actingAs($employee)->getJson('/api/auth/me')->assertOk()->json('user');

        $this->assertSame('Northwind', $payload['agency']['display_name']);
        $this->assertSame($agency->slug, $payload['agency']['slug']);
        $this->assertSame('Northwind', $payload['agency_name']);
        $this->assertSame('#0F766E', $payload['branding']['primary_color']);
        $this->assertSame('Northwind', MailBrand::for($employee)['name']);
        $this->assertStringContainsString("/a/{$agency->slug}", MailBrand::for($employee)['url']);
    }

    public function test_a_shared_employee_wears_the_brand_of_the_agency_they_are_assigned_to(): void
    {
        $agency = $this->agency();
        $holder = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id]);
        $employee = User::factory()->create(['role' => Role::Employee]);
        $assignment = EmployeeAssignment::create(['holder_id' => $holder->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);

        $payload = $this->actingAs($employee)->getJson('/api/auth/me')->assertOk()->json('user');
        $this->assertSame('Northwind', $payload['agency']['display_name']);
        $this->assertSame('#0F766E', $payload['branding']['primary_color']);
        $this->assertSame('Northwind', MailBrand::for($employee)['name']);

        // Once the assignment ends the employee is back to the Digikon look.
        $assignment->update(['status' => 'ended', 'active_employee_id' => null]);
        $payload = $this->actingAs(User::query()->findOrFail($employee->id))->getJson('/api/auth/me')->json('user');
        $this->assertNull($payload['agency']);
        $this->assertNull($payload['branding']);
    }

    public function test_a_shared_employee_and_staff_keep_the_default_look(): void
    {
        $this->agency();

        foreach ([Role::Employee, Role::Admin] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $payload = $this->actingAs($user)->getJson('/api/auth/me')->assertOk()->json('user');

            $this->assertNull($payload['agency']);
            $this->assertNull($payload['branding']);
            $this->assertNull(MailBrand::for($user));
        }
    }

    public function test_an_employee_never_gets_another_agencys_brand(): void
    {
        $mine = $this->agency();
        $other = Agency::create(['name' => 'Other']);
        $other->branding()->create(['display_name' => 'Other Studio', 'primary_color' => '#C2410C']);
        $employee = User::factory()->create(['role' => Role::Employee, 'agency_id' => $mine->id]);

        $payload = $this->actingAs($employee)->getJson('/api/auth/me')->json('user');

        $this->assertSame('Northwind', $payload['agency']['display_name']);
        $this->assertStringNotContainsString('Other', json_encode($payload));
    }
}
