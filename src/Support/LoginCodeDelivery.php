<?php

namespace Empuxa\TotpLogin\Support;

use Closure;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\MailManager;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Channels\MailChannel;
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
        if (! isset($this->pending[$id])) {
            return;
        }

        // Laravel 9's MailChannel returns null even on success. Its mailer emits
        // MessageSent unless delivery was cancelled. Fakes and custom channels
        // may only provide NotificationSent, without a response.
        if ($event->channel === 'mail' && $event->response === null
            && app(ChannelManager::class)->driver('mail')::class === MailChannel::class
            && app(MailFactory::class)::class === MailManager::class) {
            return;
        }

        $this->pending[$id] = true;
    }

    public function recordMail(MessageSent $event): void
    {
        $id = $event->data['__laravel_notification_id'] ?? null;
        if (is_string($id) && isset($this->pending[$id])) {
            $this->pending[$id] = true;
        }
    }
}
