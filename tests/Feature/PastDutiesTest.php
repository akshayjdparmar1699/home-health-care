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
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PastDutiesTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $asha;

    private Assignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-17 15:00:00');
        Notification::fake();

        Sanctum::actingAs(User::factory()->create(['phone' => '9000000001', 'role' => 'admin']));

        $this->client = Client::create(['name' => 'Kamla Devi', 'address' => 'Ring Road']);
        $this->asha = $this->staff('Asha', '9000000002');
        $this->assignment = Assignment::create([
            'staff_id' => $this->asha->id, 'client_id' => $this->client->id, 'start_date' => '2026-12-16',
            'shift_start' => '08:00', 'shift_hours' => 12, 'shift_type' => 'day',
            'staff_rate' => 800, 'client_rate' => 1000, 'status' => 'active',
        ]);
    }

    private function staff(string $name, string $phone): User
    {
        return User::factory()->create(['name' => $name, 'phone' => $phone, 'role' => 'staff', 'status' => 'approved']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $duties
     * @param  array<int, array<string, mixed>>  $newAssignments
     */
    private function record(array $duties, array $newAssignments = []): TestResponse
    {
        return $this->postJson("/api/admin/clients/{$this->client->id}/past-duties", [
            'duties' => $duties,
            'new_assignments' => $newAssignments,
        ]);
    }

    public function test_duties_of_an_assigned_staff_use_their_assignment(): void
    {
        $this->record([
            ['date' => '2026-12-12', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '08:00'],
            ['date' => '2026-12-13', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '09:00'],
        ])->assertCreated()->assertJson(['created' => 2]);

        $first = Attendance::orderBy('clock_in')->first();
        $this->assertSame('completed', $first->status);
        $this->assertSame($this->assignment->id, $first->assignment_id);
        $this->assertSame('2026-12-12 20:00', $first->clock_out->format('Y-m-d H:i'));
        $this->assertSame(800.0, $first->staff_amount);
        $this->assertSame(1000.0, $first->client_amount);
        $this->assertNull($first->approved_at);

        $this->assertSame(1, Assignment::count());
        $this->assertSame('2026-12-12', $this->assignment->fresh()->start_date->toDateString());
        Notification::assertSentToTimes($this->asha, PastDutiesRecordedByAdmin::class, 1);
    }

    public function test_unassigned_staff_gets_a_closed_assignment_made_from_the_rates_entered(): void
    {
        $ravi = $this->staff('Ravi', '9000000003');

        $this->record([
            ['date' => '2026-12-12', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '08:00'],
            ['date' => '2026-12-12', 'shift' => 'night', 'staff_id' => $ravi->id, 'start_time' => '20:00'],
            ['date' => '2026-12-14', 'shift' => 'night', 'staff_id' => $ravi->id, 'start_time' => '20:00'],
        ], [
            ['staff_id' => $ravi->id, 'shift_type' => 'night', 'shift_hours' => 12, 'staff_rate' => 900, 'client_rate' => 1200],
        ])->assertCreated()->assertJson(['created' => 3]);

        $made = Assignment::where('staff_id', $ravi->id)->sole();
        $this->assertSame($this->client->id, $made->client_id);
        $this->assertSame('night', $made->shift_type);
        $this->assertSame('closed', $made->status);
        $this->assertSame('2026-12-12', $made->start_date->toDateString());
        $this->assertSame('2026-12-14', $made->end_date->toDateString());
        $this->assertSame('20:00', substr($made->shift_start, 0, 5));

        $night = Attendance::where('staff_id', $ravi->id)->orderBy('clock_in')->first();
        $this->assertSame($made->id, $night->assignment_id);
        $this->assertSame('night', $night->shift_type);
        $this->assertSame('2026-12-13 08:00', $night->clock_out->format('Y-m-d H:i'));
        $this->assertSame(900.0, $night->staff_amount);
        $this->assertSame(1200.0, $night->client_amount);
    }

    public function test_a_new_assignment_can_stay_active(): void
    {
        $ravi = $this->staff('Ravi', '9000000003');

        $this->record(
            [['date' => '2026-12-12', 'shift' => 'day', 'staff_id' => $ravi->id, 'start_time' => '08:00']],
            [['staff_id' => $ravi->id, 'shift_type' => 'day', 'shift_hours' => 12, 'staff_rate' => 700, 'client_rate' => 900, 'keep_active' => true]],
        )->assertCreated();

        $made = Assignment::where('staff_id', $ravi->id)->sole();
        $this->assertSame('active', $made->status);
        $this->assertNull($made->end_date);
    }

    public function test_unassigned_staff_without_rates_is_rejected(): void
    {
        $ravi = $this->staff('Ravi', '9000000003');

        $this->record([
            ['date' => '2026-12-12', 'shift' => 'night', 'staff_id' => $this->asha->id, 'start_time' => '20:00'],
            ['date' => '2026-12-13', 'shift' => 'day', 'staff_id' => $ravi->id, 'start_time' => '08:00'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['duties.0.staff_id', 'duties.1.staff_id']);

        $this->assertSame(0, Attendance::count());
        $this->assertSame(1, Assignment::count());
    }

    public function test_a_closed_assignment_is_stretched_to_cover_later_dates(): void
    {
        $this->assignment->update(['status' => 'closed', 'end_date' => '2026-12-14', 'closed_at' => '2026-12-14 20:00']);

        $this->record([
            ['date' => '2026-12-15', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '08:00'],
        ])->assertCreated();

        $this->assertSame('2026-12-15', $this->assignment->fresh()->end_date->toDateString());
        $this->assertSame(1, Assignment::count());
    }

    public function test_nothing_is_saved_when_one_row_overlaps_an_existing_duty(): void
    {
        $this->record([['date' => '2026-12-12', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '08:00']])->assertCreated();

        $this->record([
            ['date' => '2026-12-11', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '08:00'],
            ['date' => '2026-12-12', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '10:00'],
        ])->assertUnprocessable()->assertJsonValidationErrors('duties.1.date');

        $this->assertSame(1, Attendance::count());
    }

    public function test_a_duty_that_has_not_finished_is_rejected(): void
    {
        $this->record([
            ['date' => '2026-12-17', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '08:00'],
            ['date' => '2026-12-18', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '08:00'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['duties.0.date', 'duties.1.date']);

        $this->assertSame(0, Attendance::count());
    }

    public function test_index_lists_staff_assignments_and_recorded_duties(): void
    {
        $this->staff('Ravi', '9000000003');
        $this->record([['date' => '2026-12-12', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '08:00']])->assertCreated();

        $this->getJson("/api/admin/clients/{$this->client->id}/past-duties?from=2026-12-10&to=2026-12-16")
            ->assertOk()
            ->assertJsonCount(1, 'assignments')
            ->assertJsonCount(2, 'staff')
            ->assertJsonCount(1, 'duties')
            ->assertJsonPath('duties.0.duty_date', '2026-12-12');

        $this->getJson("/api/admin/clients/{$this->client->id}/past-duties?from=2026-12-10&to=2026-12-18")
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_staff_cannot_record_past_duties(): void
    {
        Sanctum::actingAs($this->asha);

        $this->record([['date' => '2026-12-12', 'shift' => 'day', 'staff_id' => $this->asha->id, 'start_time' => '08:00']])->assertForbidden();
    }
}
