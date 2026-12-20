<?php

namespace Empuxa\TotpLogin\Tests\Feature\Jobs;

use Empuxa\TotpLogin\Jobs\CreateAndSendLoginCode;
use Empuxa\TotpLogin\Models\User;
use Empuxa\TotpLogin\Notifications\LoginCode;
use Empuxa\TotpLogin\Tests\TestbenchTestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

class TransactionalDeliveryTest extends TestbenchTestCase
{
    use DatabaseTransactions;

    protected function defineDatabaseMigrations(): void
    {
        // Testbench 7 disconnects SQLite before the migration teardown runs.
        if (method_exists($this, 'loadLaravelMigrationsWithoutRollback')) {
            $this->loadLaravelMigrationsWithoutRollback(['--database' => 'testbench']);
            $this->loadMigrationsWithoutRollbackFrom(__DIR__ . '/../../../database/migrations');

            return;
        }

        parent::defineDatabaseMigrations();
    }

    private function recipient(): User
    {
        $user = User::create(['name' => 'Example', 'email' => 'user@example.com', 'password' => 'unused']);
        $this->assertSame(1, $user->getConnection()->transactionLevel());

        return $user;
    }

    public function test_login_with_a_fake_mailer(): void
    {
        Mail::fake();
        $user = $this->recipient();
        $code = null;
        Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$code) {
            $code = $event->notification->toMail($event->notifiable)->viewData['code'];
        });

        $this->post(route('totp-login.identifier.handle'), ['email' => $user->email])->assertSessionHasNoErrors();
        $this->assertNotNull($code);
        $this->post(route('totp-login.code.handle'), ['code' => $code])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_synchronous_delivery_inside_the_test_transaction(): void
    {
        Notification::fake();
        $user = $this->recipient();
        CreateAndSendLoginCode::dispatchSync($user);

        $this->assertNotNull($user->fresh()->login_totp_code);
        Notification::assertSentTo($user, LoginCode::class);
    }

    public function test_default_mail_channel_accepts_the_message(): void
    {
        $user = $this->recipient();
        CreateAndSendLoginCode::dispatchSync($user);
        $this->assertTrue(now()->lessThan($user->fresh()->login_totp_code_valid_until));
    }

    public function test_custom_mail_channel_can_return_void(): void
    {
        $channel = new class
        {
            public bool $sent = false;

            public function send($notifiable, $notification): void
            {
                $this->sent = true;
            }
        };
        app(ChannelManager::class)->extend('mail', static fn () => $channel);
        $user = $this->recipient();
        CreateAndSendLoginCode::dispatchSync($user);

        $this->assertTrue($channel->sent);
        $this->assertTrue(now()->lessThan($user->fresh()->login_totp_code_valid_until));
    }

    public function test_cancelled_mail_expires_the_code(): void
    {
        Event::listen(MessageSending::class, static fn () => false);
        $user = $this->recipient();
        CreateAndSendLoginCode::dispatchSync($user);
        $this->assertTrue(now()->greaterThan($user->fresh()->login_totp_code_valid_until));
    }

    public function test_deferred_delivery_respects_nested_rollback(): void
    {
        Bus::fake([CreateAndSendLoginCode::class]);
        config(['totp-login.identifier.send_after_response' => true]);
        $user = $this->recipient();
        $connection = $user->getConnection();
        $connection->beginTransaction();
        try {
            CreateAndSendLoginCode::forRequest($user, '');
        } finally {
            $connection->rollBack();
        }
        Bus::assertNotDispatchedAfterResponse(CreateAndSendLoginCode::class);
        CreateAndSendLoginCode::forRequest($user, '');
        Bus::assertDispatchedAfterResponse(CreateAndSendLoginCode::class);
    }

    public function test_application_transaction_still_waits_for_commit(): void
    {
        Notification::fake();
        $user = $this->recipient();
        $user->getConnection()->transaction(function () use ($user) {
            CreateAndSendLoginCode::dispatchSync($user);
            Notification::assertNothingSent();
        });

        Notification::assertSentToTimes($user, LoginCode::class, 1);
    }
}
