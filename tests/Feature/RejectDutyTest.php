<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Attendance;
use App\Models\Client;
use App\Models\User;
use App\Notifications\DutyRejected;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RejectDutyTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Attendance $duty;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-17 15:00:00');
        Notification::fake();

        Sanctum::actingAs(User::factory()->create(['phone' => '9000000001', 'role' => 'admin']));

        $client = Client::create(['name' => 'Kamla Devi', 'address' => 'Ring Road']);
        $this->staff = User::factory()->create(['name' => 'Asha', 'phone' => '9000000002', 'role' => 'staff', 'status' => 'approved']);
        $assignment = Assignment::create([
            'staff_id' => $this->staff->id, 'client_id' => $client->id, 'start_date' => '2026-12-01',
            'shift_start' => '08:00', 'shift_hours' => 12, 'shift_type' => 'day',
            'staff_rate' => 800, 'client_rate' => 1000, 'status' => 'active',
        ]);

        $this->duty = new Attendance([
            'staff_id' => $this->staff->id, 'client_id' => $client->id, 'assignment_id' => $assignment->id,
            'duty_date' => '2026-12-15', 'clock_in' => Carbon::parse('2026-12-15 08:00'), 'status' => 'on_duty',
        ]);
        $this->duty->applyRates()->save();
        $this->duty->finalize(Carbon::parse('2026-12-15 20:00'));
    }

    public function test_rejected_duty_has_no_pay_or_charge_and_the_staff_is_told_why(): void
    {
        $this->postJson("/api/admin/attendance/{$this->duty->id}/reject", ['reason' => 'Did not go to the client'])
            ->assertOk()
            ->assertJsonPath('rejection_reason', 'Did not go to the client');

        $duty = $this->duty->fresh();
        $this->assertNotNull($duty->rejected_at);
        $this->assertNull($duty->approved_at);
        $this->assertSame(0.0, $duty->staff_amount);
        $this->assertSame(0.0, $duty->client_amount);
        $this->assertSame(0, Attendance::awaitingApproval()->count());

        Notification::assertSentTo($this->staff, DutyRejected::class);

        Sanctum::actingAs($this->staff);
        $this->getJson('/api/staff/history?from=2026-12-01&to=2026-12-17')
            ->assertOk()
            ->assertJsonPath('records.0.rejection_reason', 'Did not go to the client')
            ->assertJsonPath('summary.pending_approval', 0)
            ->assertJsonPath('summary.rejected', 1);
    }

    public function test_a_reason_is_required(): void
    {
        $this->postJson("/api/admin/attendance/{$this->duty->id}/reject", ['reason' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->assertNull($this->duty->fresh()->rejected_at);
    }

    public function test_approving_a_rejected_duty_takes_the_rejection_back(): void
    {
        $this->postJson("/api/admin/attendance/{$this->duty->id}/reject", ['reason' => 'Wrong day'])->assertOk();

        $this->postJson("/api/admin/attendance/{$this->duty->id}/approve", ['staff_amount' => 800])->assertOk();

        $duty = $this->duty->fresh();
        $this->assertNull($duty->rejected_at);
        $this->assertNull($duty->rejection_reason);
        $this->assertNotNull($duty->approved_at);
        $this->assertSame(800.0, $duty->staff_amount);
        $this->assertSame(1000.0, $duty->client_amount);
    }

    public function test_an_open_or_billed_duty_cannot_be_rejected(): void
    {
        $this->duty->forceFill(['invoice_id' => null, 'payout_id' => null, 'status' => 'on_duty'])->save();
        $this->postJson("/api/admin/attendance/{$this->duty->id}/reject", ['reason' => 'No'])
            ->assertUnprocessable()->assertJsonValidationErrors('duty');
    }

    public function test_editing_a_rejected_duty_keeps_it_at_zero(): void
    {
        $this->postJson("/api/admin/attendance/{$this->duty->id}/reject", ['reason' => 'Wrong day'])->assertOk();

        $this->putJson("/api/admin/attendance/{$this->duty->id}", [
            'clock_in' => '2026-12-15 08:00:00', 'clock_out' => '2026-12-15 19:00:00', 'staff_amount' => 500, 'client_amount' => 700,
        ])->assertOk();

        $duty = $this->duty->fresh();
        $this->assertSame(0.0, $duty->staff_amount);
        $this->assertSame(0.0, $duty->client_amount);
        $this->assertNotNull($duty->rejected_at);
    }
}
