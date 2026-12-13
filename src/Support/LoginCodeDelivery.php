<?php

namespace Empuxa\TotpLogin\Support;

use Closure;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

final class LoginCodeDelivery
{
    /** @var array<string, bool> */
    private array $pending = [];

    public function send(Closure $notify, object $notification): bool
    {
        // Only Laravel's synchronous channel manager provides immediate channel receipts.
        if (! ($notification instanceof Notification) || $notification instanceof ShouldQueue
            || ! (app(Dispatcher::class) instanceof ChannelManager)) {
            $notify($notification);

            return true;
        }

        // Laravel clones notifications per channel, preserving the notification ID.
        $id = $notification->id ?: (string) Str::uuid();
        $notification->id = $id;
        $this->pending[$id] = false;

        try {
            $notify($notification);

            return $this->pending[$id];
        } finally {
            unset($this->pending[$id]);
        }
    }

    public function record(NotificationSent $event): void
    {
        if ($this->pending === []) {
            return;
        }

        $id = $event->notification->id;
        if (isset($this->pending[$id]) && ($event->channel !== 'mail' || $event->response !== null)) {
            $this->pending[$id] = true;
        }
    }
}
