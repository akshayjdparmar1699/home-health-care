<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Attendance;
use App\Models\Client;
use App\Models\User;
use App\Notifications\PastDutiesRecordedByAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PastDutiesTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Assignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-17 15:00:00');
        Notification::fake();

        Sanctum::actingAs(User::factory()->create(['phone' => '9000000001', 'role' => 'admin']));

        $this->client = Client::create(['name' => 'Kamla Devi', 'address' => 'Ring Road']);
        $this->assignment = $this->assignmentFor($this->staff('Asha', '9000000002'));
    }

    private function staff(string $name, string $phone): User
    {
        return User::factory()->create(['name' => $name, 'phone' => $phone, 'role' => 'staff', 'status' => 'approved']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function assignmentFor(User $staff, array $overrides = []): Assignment
    {
        return Assignment::create([
            'staff_id' => $staff->id, 'client_id' => $this->client->id, 'start_date' => '2026-12-16',
            'shift_start' => '08:00', 'shift_hours' => 12, 'shift_type' => 'day',
            'staff_rate' => 800, 'client_rate' => 1000, 'status' => 'active', ...$overrides,
        ]);
    }

    public function test_admin_records_past_duties_date_wise_for_a_client(): void
    {
        $nightStaff = $this->staff('Ravi', '9000000003');
        $night = $this->assignmentFor($nightStaff, ['shift_start' => '20:00', 'shift_type' => 'night']);

        $this->postJson("/api/admin/clients/{$this->client->id}/past-duties", ['duties' => [
            ['date' => '2026-12-12', 'assignment_id' => $this->assignment->id, 'start_time' => '08:00'],
            ['date' => '2026-12-13', 'assignment_id' => $this->assignment->id, 'start_time' => '09:00'],
            ['date' => '2026-12-13', 'assignment_id' => $night->id, 'start_time' => '20:00'],
        ]])->assertCreated()->assertJson(['created' => 3]);

        $duties = Attendance::orderBy('clock_in')->get();
        $this->assertCount(3, $duties);

        $first = $duties->first();
        $this->assertSame('completed', $first->status);
        $this->assertSame('2026-12-12 08:00', $first->clock_in->format('Y-m-d H:i'));
        $this->assertSame('2026-12-12 20:00', $first->clock_out->format('Y-m-d H:i'));
        $this->assertSame(720, $first->worked_minutes);
        $this->assertSame(800.0, $first->staff_amount);
        $this->assertSame(1000.0, $first->client_amount);
        $this->assertNull($first->approved_at);
        $this->assertSame($this->client->id, $first->client_id);

        $this->assertSame('2026-12-14 08:00', $duties->last()->clock_out->format('Y-m-d H:i'));
        $this->assertSame('2026-12-12', $this->assignment->fresh()->start_date->toDateString());

        Notification::assertSentToTimes($this->assignment->staff, PastDutiesRecordedByAdmin::class, 1);
        Notification::assertSentToTimes($nightStaff, PastDutiesRecordedByAdmin::class, 1);
    }

    public function test_nothing_is_saved_when_one_row_overlaps_an_existing_duty(): void
    {
        $this->postJson("/api/admin/clients/{$this->client->id}/past-duties", ['duties' => [
            ['date' => '2026-12-12', 'assignment_id' => $this->assignment->id, 'start_time' => '08:00'],
        ]])->assertCreated();

        $this->postJson("/api/admin/clients/{$this->client->id}/past-duties", ['duties' => [
            ['date' => '2026-12-11', 'assignment_id' => $this->assignment->id, 'start_time' => '08:00'],
            ['date' => '2026-12-12', 'assignment_id' => $this->assignment->id, 'start_time' => '10:00'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('duties.1.date');

        $this->assertSame(1, Attendance::count());
    }

    public function test_a_duty_that_has_not_finished_or_belongs_to_another_client_is_rejected(): void
    {
        $otherClient = Client::create(['name' => 'Other', 'address' => 'Elsewhere']);
        $otherAssignment = Assignment::create([
            'staff_id' => $this->assignment->staff_id, 'client_id' => $otherClient->id, 'start_date' => '2026-12-01',
            'shift_hours' => 12, 'shift_type' => 'day', 'staff_rate' => 1, 'client_rate' => 1, 'status' => 'active',
        ]);

        $this->postJson("/api/admin/clients/{$this->client->id}/past-duties", ['duties' => [
            ['date' => '2026-12-17', 'assignment_id' => $this->assignment->id, 'start_time' => '08:00'],
            ['date' => '2026-12-10', 'assignment_id' => $otherAssignment->id, 'start_time' => '08:00'],
            ['date' => '2026-12-18', 'assignment_id' => $this->assignment->id, 'start_time' => '08:00'],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['duties.0.date', 'duties.1.assignment_id', 'duties.2.date']);

        $this->assertSame(0, Attendance::count());
    }

    public function test_a_closed_assignment_accepts_duties_only_up_to_its_close_date(): void
    {
        $this->assignment->update(['status' => 'closed', 'end_date' => '2026-12-14', 'closed_at' => '2026-12-14 18:00']);

        $this->postJson("/api/admin/clients/{$this->client->id}/past-duties", ['duties' => [
            ['date' => '2026-12-15', 'assignment_id' => $this->assignment->id, 'start_time' => '08:00'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('duties.0.assignment_id');

        $this->postJson("/api/admin/clients/{$this->client->id}/past-duties", ['duties' => [
            ['date' => '2026-12-14', 'assignment_id' => $this->assignment->id, 'start_time' => '08:00'],
        ]])->assertCreated();
    }

    public function test_index_lists_assignments_and_duties_already_recorded_in_the_range(): void
    {
        $this->postJson("/api/admin/clients/{$this->client->id}/past-duties", ['duties' => [
            ['date' => '2026-12-12', 'assignment_id' => $this->assignment->id, 'start_time' => '08:00'],
        ]])->assertCreated();

        $this->getJson("/api/admin/clients/{$this->client->id}/past-duties?from=2026-12-10&to=2026-12-16")
            ->assertOk()
            ->assertJsonCount(1, 'assignments')
            ->assertJsonPath('assignments.0.staff.name', 'Asha')
            ->assertJsonCount(1, 'duties')
            ->assertJsonPath('duties.0.duty_date', '2026-12-12');

        $this->getJson("/api/admin/clients/{$this->client->id}/past-duties?from=2026-12-10&to=2026-12-18")
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_staff_cannot_record_past_duties(): void
    {
        Sanctum::actingAs($this->assignment->staff);

        $this->postJson("/api/admin/clients/{$this->client->id}/past-duties", ['duties' => [
            ['date' => '2026-12-12', 'assignment_id' => $this->assignment->id, 'start_time' => '08:00'],
        ]])->assertForbidden();
    }
}
