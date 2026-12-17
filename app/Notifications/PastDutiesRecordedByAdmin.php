<?php

namespace App\Notifications;

use App\Models\Attendance;
use App\Models\Client;
use App\Notifications\Channels\WebPushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Tells a staff member that the office added past duties for them at a client, in one message
 * instead of one per duty, so they can report a mistake.
 */
class PastDutiesRecordedByAdmin extends Notification
{
    use Queueable;

    /**
     * @param  Collection<int, Attendance>  $duties
     */
    public function __construct(public Client $client, public Collection $duties) {}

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
        $count = $this->duties->count();
        $word = $count === 1 ? 'duty' : 'duties';

        return [
            'title' => 'Duties added by the office',
            'body' => "{$count} {$word} at {$this->client->name} ({$this->period()}) were recorded by the office.",
            'url' => '/staff/history',
            'tag' => 'past-duties-'.$this->duties->first()->id,
        ];
    }

    /**
     * @return array{type: string, client_name: string, count: int, attendance_ids: array<int, int>, period: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'past_duties_recorded_by_admin',
            'client_name' => $this->client->name,
            'count' => $this->duties->count(),
            'attendance_ids' => $this->duties->pluck('id')->all(),
            'period' => $this->period(),
        ];
    }

    /** e.g. "12 Dec" or "10 Dec - 14 Dec". */
    private function period(): string
    {
        $first = $this->duties->min('clock_in')->format('j M');
        $last = $this->duties->max('clock_in')->format('j M');

        return $first === $last ? $first : "{$first} - {$last}";
    }
}
