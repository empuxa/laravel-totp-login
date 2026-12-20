<?php

use Empuxa\TotpLogin\Models\User;
use Empuxa\TotpLogin\Notifications\LoginCode;
use Empuxa\TotpLogin\Tests\TestbenchTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;

class UpgradeFromSeven extends TestbenchTestCase
{
    private const LEGACY = __DIR__ . '/../../build/legacy';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app->usePublicPath(__DIR__ . '/../../build/upgrade/public');
        $config = require self::LEGACY . '/config/totp-login.php';
        $config['model'] = User::class;
        $config['route']['prefix'] = 'custom-login';
        $app['config']->set('totp-login', $config);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadLaravelMigrations(['--database' => 'testbench']);
        $this->loadMigrationsFrom([
            '--database' => 'testbench',
            '--path'     => self::LEGACY . '/database/migrations',
            '--realpath' => true,
        ]);
    }

    public function test_upgrade(): void
    {
        Notification::fake();
        $user = User::create(['name' => 'Example', 'email' => 'upgrade@example.com', 'password' => 'unused']);

        // Simulate published templates that still override the package defaults.
        view()->prependNamespace('totp-login', self::LEGACY . '/resources/views');
        $this->get('/custom-login')->assertOk()->assertSee('cdn.tailwindcss.com');
        $this->post('/custom-login', ['email' => $user->email])->assertRedirect('/custom-login/code');
        $this->get('/custom-login/code')->assertOk()->assertSee('cdn.tailwindcss.com');
        $this->assertSame('required|array|size:6', config('totp-login.code.validation'));

        $this->assertSame(0, Artisan::call('vendor:publish', ['--tag' => 'totp-login-assets', '--force' => true]));
        foreach (['login.js', 'login.css'] as $file) {
            $this->assertFileEquals(__DIR__ . '/../../resources/dist/' . $file, public_path('vendor/totp-login/' . $file));
        }

        // After merging the new templates, a code already sent remains usable.
        view()->replaceNamespace('totp-login', __DIR__ . '/../../resources/views');
        view()->getFinder()->flush();
        $this->get('/custom-login/code')->assertOk()->assertSee('vendor/totp-login/login.js')->assertDontSee('cdn.');
        $mail = Notification::sent($user, LoginCode::class)->sole()->toMail($user->fresh());
        $this->post('/custom-login/code', ['code' => $mail->viewData['code']])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }
}
