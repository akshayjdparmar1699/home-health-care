<?php

namespace App\Notifications;

use App\Models\Attendance;
use App\Notifications\Channels\WebPushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Tells a staff member that the office did not accept one of their duties, and why.
 */
class DutyRejected extends Notification
{
    use Queueable;

    public function __construct(public Attendance $attendance) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', WebPushChannel::class];
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string}
     */
    public function toWebPush(object $notifiable): array
    {
        $attendance = $this->attendance->loadMissing('client:id,name');
        $date = $attendance->duty_date->format('d M');

        return [
            'title' => 'Duty rejected',
            'body' => "Your duty on {$date}".($attendance->client ? " at {$attendance->client->name}" : '')." was rejected: {$attendance->rejection_reason}",
            'url' => '/staff/history',
            'tag' => "rejected-{$attendance->id}",
        ];
    }

    /**
     * @return array{type: string, attendance_id: int, duty_date: string, client_name: ?string, reason: ?string}
     */
    public function toArray(object $notifiable): array
    {
        $attendance = $this->attendance->loadMissing('client:id,name');

        return [
            'type' => 'duty_rejected',
            'attendance_id' => $attendance->id,
            'duty_date' => $attendance->duty_date->toDateString(),
            'client_name' => $attendance->client?->name,
            'reason' => $attendance->rejection_reason,
        ];
    }
}
