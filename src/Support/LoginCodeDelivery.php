<?php

namespace Empuxa\TotpLogin\Support;

use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

final class LoginCodeDelivery
{
    /** @var array<string, bool> */
    private array $pending = [];

    public function send(Model $user, object $notification): bool
    {
        // Only Laravel's synchronous channel manager provides immediate channel receipts.
        if (! ($notification instanceof Notification) || $notification instanceof ShouldQueue
            || ! (app(Dispatcher::class) instanceof ChannelManager)) {
            $user->notify($notification);

            return true;
        }

        // Laravel clones notifications per channel, preserving the notification ID.
        $id = $notification->id ??= (string) Str::uuid();
        $this->pending[$id] = false;

        try {
            $user->notify($notification);

            return $this->pending[$id];
        } finally {
            unset($this->pending[$id]);
        }
    }

    public function record(NotificationSent $event): void
    {
        $id = $event->notification->id ?? null;
        if (isset($this->pending[$id]) && ($event->channel !== 'mail' || $event->response !== null)) {
            $this->pending[$id] = true;
        }
    }
}
