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
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Duties that were done for a client but never recorded (e.g. the staff went before the assignment
 * was made). The admin fills them in later from the client's page: who was there for the day shift
 * and who for the night shift on each date. Any staff member can be picked; when they have no
 * assignment with this client for that shift yet, one is created so the staff page shows it too.
 */
class PastDutyController extends Controller
{
    /** The longest date range that can be filled in at once. */
    private const MAX_DAYS = 62;

    /**
     * The client's assignments (closed ones too), every working staff member, and the duties already
     * recorded in the range.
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
            ->orderByRaw("status = 'closed'")
            ->latest()
            ->get(['id', 'staff_id', 'client_id', 'start_date', 'end_date', 'shift_start', 'shift_hours', 'shift_type', 'staff_rate', 'client_rate', 'status']);

        $staff = User::staff()->approved()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'designation']);

        $duties = $client->attendances()
            ->with('staff:id,name')
            ->whereBetween('duty_date', [$data['from'], $data['to']])
            ->orderBy('clock_in')
            ->get(['id', 'staff_id', 'client_id', 'assignment_id', 'duty_date', 'clock_in', 'clock_out', 'status', 'shift_hours', 'shift_type']);

        return response()->json(['assignments' => $assignments, 'staff' => $staff, 'duties' => $duties]);
    }

    /**
     * Record finished duties for this client. Every row is checked first; if any row is wrong,
     * nothing is saved. The duties wait for payment approval like any other duty.
     */
    public function store(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate([
            'duties' => ['required', 'array', 'min:1', 'max:'.(self::MAX_DAYS * 2)],
            'duties.*.date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'duties.*.shift' => ['required', Rule::in(['day', 'night'])],
            'duties.*.staff_id' => ['required', 'integer'],
            'duties.*.start_time' => ['required', 'date_format:H:i'],
            'new_assignments' => ['nullable', 'array'],
            'new_assignments.*.staff_id' => ['required', 'integer'],
            'new_assignments.*.shift_type' => ['required', Rule::in(['day', 'night'])],
            'new_assignments.*.shift_hours' => ['required', 'integer', 'between:1,24'],
            'new_assignments.*.staff_rate' => ['required', 'numeric', 'min:0'],
            'new_assignments.*.client_rate' => ['required', 'numeric', 'min:0'],
            'new_assignments.*.keep_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'duties.required' => 'Choose the staff for at least one date.',
            'duties.*.date.before_or_equal' => 'A date cannot be in the future.',
            'duties.*.start_time.required' => 'Enter the duty start time.',
            'new_assignments.*.staff_rate.required' => 'Enter how much the staff gets per shift.',
            'new_assignments.*.client_rate.required' => 'Enter how much the client pays per shift.',
            'new_assignments.*.shift_hours.required' => 'Enter the shift hours.',
        ]);

        $rows = $this->checkedRows($client, $data['duties'], collect($data['new_assignments'] ?? []));

        $attendances = DB::transaction(function () use ($rows, $client, $request, $data) {
            $created = collect();

            foreach ($rows->groupBy('key') as $group) {
                $assignment = $this->assignmentForRows($client, $group);

                foreach ($group as $row) {
                    $attendance = new Attendance([
                        'staff_id' => $assignment->staff_id,
                        'client_id' => $client->id,
                        'assignment_id' => $assignment->id,
                        'duty_date' => $row['clock_in']->toDateString(),
                        'clock_in' => $row['clock_in'],
                        'status' => 'on_duty',
                        'notes' => $data['notes'] ?? 'Added later by the office',
                        'started_by' => $request->user()->id,
                        'ended_by' => $request->user()->id,
                    ]);
                    $attendance->setRelation('assignment', $assignment);
                    $attendance->applyRates()->save();
                    $attendance->finalize($row['clock_out']);
                    $created->push($attendance);
                }
            }

            return $created;
        });

        $attendances->groupBy('staff_id')->each(function (Collection $duties) use ($client) {
            User::find($duties->first()->staff_id)?->notify(new PastDutiesRecordedByAdmin($client, $duties));
        });

        return response()->json(['created' => $attendances->count()], 201);
    }

    /**
     * The staff member's assignment with this client for the rows' shift: an existing one (stretched
     * to cover the new dates) or a new one made from the settings the admin entered.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function assignmentForRows(Client $client, Collection $rows): Assignment
    {
        $first = $rows->sortBy(fn (array $row) => $row['clock_in']->timestamp)->first();
        $last = $rows->sortBy(fn (array $row) => $row['clock_in']->timestamp)->last();
        $firstDate = $first['clock_in']->toDateString();
        $lastDate = $last['clock_in']->toDateString();

        /** @var Assignment|null $assignment */
        $assignment = $first['assignment'];

        if ($assignment) {
            $changes = [];
            if (! $assignment->start_date || $firstDate < $assignment->start_date->toDateString()) {
                $changes['start_date'] = $firstDate;
            }
            if ($assignment->status === 'closed' && $assignment->end_date && $lastDate > $assignment->end_date->toDateString()) {
                $changes['end_date'] = $lastDate;
                $changes['closed_at'] = $last['clock_out'];
            }
            if ($changes) {
                $assignment->update($changes);
            }

            return $assignment;
        }

        $settings = $first['settings'];
        $keepActive = (bool) ($settings['keep_active'] ?? false);
        $startTime = $first['clock_in']->format('H:i');

        return Assignment::create([
            'staff_id' => $first['staff']->id,
            'client_id' => $client->id,
            'start_date' => $firstDate,
            'shift_start' => $startTime,
            'shift_end' => Carbon::createFromFormat('H:i', $startTime)->addHours((int) $settings['shift_hours'])->format('H:i'),
            'shift_hours' => (int) $settings['shift_hours'],
            'shift_type' => $first['shift'],
            'staff_rate' => $settings['staff_rate'],
            'client_rate' => $settings['client_rate'],
            'notes' => 'Made from past duties added by the office',
            'status' => $keepActive ? 'active' : 'closed',
            'end_date' => $keepActive ? null : $lastDate,
            'closed_at' => $keepActive ? null : $last['clock_out'],
        ]);
    }

    /**
     * Turn the submitted rows into clock-in / clock-out times and reject any row that does not fit.
     *
     * @param  array<int, array{date: string, shift: string, staff_id: int, start_time: string}>  $duties
     * @param  Collection<int, array<string, mixed>>  $newAssignments
     * @return Collection<int, array<string, mixed>>
     */
    private function checkedRows(Client $client, array $duties, Collection $newAssignments): Collection
    {
        $assignments = $client->assignments()->latest()->get();
        $staff = User::staff()->approved()->whereIn('id', collect($duties)->pluck('staff_id'))->get()->keyBy('id');
        $settingsByKey = $newAssignments->keyBy(fn (array $a) => $a['staff_id'].'-'.$a['shift_type']);

        $errors = [];
        $rows = collect();

        foreach ($duties as $i => $duty) {
            $label = Carbon::parse($duty['date'])->format('j M').' '.ucfirst($duty['shift']);
            $member = $staff->get((int) $duty['staff_id']);

            if (! $member) {
                $errors["duties.$i.staff_id"] = "$label: choose a staff member from the list.";

                continue;
            }

            $key = $member->id.'-'.$duty['shift'];
            $assignment = $this->matchingAssignment($assignments, $member->id, $duty['shift']);
            $settings = $assignment ? null : $settingsByKey->get($key);

            if (! $assignment && ! $settings) {
                $errors["duties.$i.staff_id"] = "$label: {$member->name} is not assigned to this client for the {$duty['shift']} shift. Enter the shift hours and rates.";

                continue;
            }

            $hours = $assignment ? ($assignment->shift_hours ?: 12) : (int) $settings['shift_hours'];
            $clockIn = Carbon::parse("{$duty['date']} {$duty['start_time']}");
            $clockOut = $clockIn->copy()->addHours($hours);

            if ($clockOut->isFuture()) {
                $errors["duties.$i.date"] = "$label: this duty has not finished yet. Record it from the Attendance page once it is over.";

                continue;
            }

            $overlapsSaved = Attendance::where('staff_id', $member->id)
                ->where('clock_in', '<', $clockOut)
                ->where(fn ($q) => $q->whereNull('clock_out')->orWhere('clock_out', '>', $clockIn))
                ->exists();

            $overlapsRow = $rows->contains(fn (array $row) => $row['staff']->id === $member->id
                && $row['clock_in']->lt($clockOut) && $row['clock_out']->gt($clockIn));

            if ($overlapsSaved || $overlapsRow) {
                $errors["duties.$i.date"] = "$label: {$member->name} already has a duty at this time.";

                continue;
            }

            $rows->push([
                'key' => $key,
                'shift' => $duty['shift'],
                'staff' => $member,
                'assignment' => $assignment,
                'settings' => $settings,
                'clock_in' => $clockIn,
                'clock_out' => $clockOut,
            ]);
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /**
     * The staff member's assignment with this client for a shift (no shift type counts as day),
     * an active one first.
     *
     * @param  Collection<int, Assignment>  $assignments
     */
    private function matchingAssignment(Collection $assignments, int $staffId, string $shift): ?Assignment
    {
        $matches = $assignments->filter(fn (Assignment $a) => $a->staff_id === $staffId && ($a->shift_type ?: 'day') === $shift);

        return $matches->firstWhere('status', 'active') ?? $matches->first();
    }
}
