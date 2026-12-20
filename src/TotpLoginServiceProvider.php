<?php

namespace Empuxa\TotpLogin;

use Empuxa\TotpLogin\Support\LoginCodeDelivery;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSent;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class TotpLoginServiceProvider extends PackageServiceProvider
{
    public function packageRegistered(): void
    {
        $this->app->singleton(LoginCodeDelivery::class);
        $this->app['events']->listen(NotificationSent::class, [LoginCodeDelivery::class, 'record']);
        $this->app['events']->listen(MessageSent::class, [LoginCodeDelivery::class, 'recordMail']);
    }

    public function configurePackage(Package $package): void
    {
        $package
            ->name('totp-login')
            ->hasConfigFile()
            ->hasMigration('add_totp_columns_to_users_table')
            ->hasTranslations()
            ->hasViews()
            ->hasAssets()
            ->hasRoute('web');
    }
}
