<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Attendance;
use App\Models\Client;
use App\Models\User;
use App\Notifications\PastDutiesRecordedByAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Duties that were done for a client but never recorded (e.g. the staff went before the assignment
 * was made). The admin fills them in later, date by date, from the client's page.
 */
class PastDutyController extends Controller
{
    /** The longest date range that can be filled in at once. */
    private const MAX_DAYS = 62;

    /**
     * The client's assignments (closed ones too) and the duties already recorded in the range.
     */
    public function index(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
        ], [
            'from.before_or_equal' => 'The start date cannot be in the future.',
            'to.before_or_equal' => 'The end date cannot be in the future.',
            'to.after_or_equal' => 'The end date must be on or after the start date.',
        ]);

        if (Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'Choose at most '.self::MAX_DAYS.' days at a time.']);
        }

        $assignments = $client->assignments()
            ->with('staff:id,name,designation')
            ->orderByRaw("status = 'closed'")
            ->latest()
            ->get(['id', 'staff_id', 'client_id', 'start_date', 'end_date', 'shift_start', 'shift_hours', 'shift_type', 'staff_rate', 'client_rate', 'status']);

        $duties = $client->attendances()
            ->with('staff:id,name')
            ->whereBetween('duty_date', [$data['from'], $data['to']])
            ->orderBy('clock_in')
            ->get(['id', 'staff_id', 'client_id', 'assignment_id', 'duty_date', 'clock_in', 'clock_out', 'status', 'worked_minutes', 'break_minutes', 'manual_amount', 'staff_amount', 'client_amount', 'staff_rate', 'client_rate']);

        return response()->json(['assignments' => $assignments, 'duties' => $duties]);
    }

    /**
     * Record finished duties for this client. Every row is checked first; if any row is wrong,
     * nothing is saved. The duties wait for payment approval like any other duty.
     */
    public function store(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate([
            'duties' => ['required', 'array', 'min:1', 'max:'.(self::MAX_DAYS * 3)],
            'duties.*.date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'duties.*.assignment_id' => ['required', 'integer'],
            'duties.*.start_time' => ['required', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'duties.required' => 'Choose the staff for at least one date.',
            'duties.*.date.before_or_equal' => 'A date cannot be in the future.',
            'duties.*.start_time.required' => 'Enter the duty start time.',
        ]);

        $assignments = $client->assignments()->with('staff')->get()->keyBy('id');
        $rows = $this->checkedRows($data['duties'], $assignments);

        $attendances = DB::transaction(fn () => $rows->map(function (array $row) use ($request, $data) {
            /** @var Assignment $assignment */
            $assignment = $row['assignment'];

            // The assignment started at least as early as its first recorded duty.
            if ($assignment->start_date && $row['clock_in']->toDateString() < $assignment->start_date->toDateString()) {
                $assignment->update(['start_date' => $row['clock_in']->toDateString()]);
            }

            $attendance = new Attendance([
                'staff_id' => $assignment->staff_id,
                'client_id' => $assignment->client_id,
                'assignment_id' => $assignment->id,
                'duty_date' => $row['clock_in']->toDateString(),
                'clock_in' => $row['clock_in'],
                'status' => 'on_duty',
                'notes' => $data['notes'] ?? 'Added later by the office',
                'started_by' => $request->user()->id,
                'ended_by' => $request->user()->id,
            ]);
            $attendance->applyRates()->save();
            $attendance->finalize($row['clock_out']);

            return $attendance;
        }));

        $attendances->groupBy('staff_id')->each(function (Collection $duties) use ($client) {
            User::find($duties->first()->staff_id)?->notify(new PastDutiesRecordedByAdmin($client, $duties));
        });

        return response()->json(['created' => $attendances->count()], 201);
    }

    /**
     * Turn the submitted rows into clock-in / clock-out times and reject any row that does not fit.
     *
     * @param  array<int, array{date: string, assignment_id: int, start_time: string}>  $duties
     * @param  Collection<int, Assignment>  $assignments
     * @return Collection<int, array{assignment: Assignment, clock_in: Carbon, clock_out: Carbon}>
     */
    private function checkedRows(array $duties, Collection $assignments): Collection
    {
        $errors = [];
        $rows = collect();

        foreach ($duties as $i => $duty) {
            $label = Carbon::parse($duty['date'])->format('j M');
            $assignment = $assignments->get((int) $duty['assignment_id']);

            if (! $assignment) {
                $errors["duties.$i.assignment_id"] = "$label: choose a staff member assigned to this client.";

                continue;
            }

            $clockIn = Carbon::parse("{$duty['date']} {$duty['start_time']}");
            $clockOut = $clockIn->copy()->addHours($assignment->shift_hours ?: 12);
            $staffName = $assignment->staff?->name ?? 'This staff member';

            if ($clockOut->isFuture()) {
                $errors["duties.$i.date"] = "$label: this duty has not finished yet. Record it from the Attendance page once it is over.";

                continue;
            }

            if ($assignment->status === 'closed' && $assignment->end_date && $duty['date'] > $assignment->end_date->toDateString()) {
                $errors["duties.$i.assignment_id"] = "$label: {$staffName}'s assignment was closed on {$assignment->end_date->format('j M')}.";

                continue;
            }

            $overlapsSaved = Attendance::where('staff_id', $assignment->staff_id)
                ->where('clock_in', '<', $clockOut)
                ->where(fn ($q) => $q->whereNull('clock_out')->orWhere('clock_out', '>', $clockIn))
                ->exists();

            $overlapsRow = $rows->contains(fn (array $row) => $row['assignment']->staff_id === $assignment->staff_id
                && $row['clock_in']->lt($clockOut) && $row['clock_out']->gt($clockIn));

            if ($overlapsSaved || $overlapsRow) {
                $errors["duties.$i.date"] = "$label: {$staffName} already has a duty at this time.";

                continue;
            }

            $rows->push(['assignment' => $assignment, 'clock_in' => $clockIn, 'clock_out' => $clockOut]);
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }
}
