<?php

use Empuxa\TotpLogin\Models\User;
use Empuxa\TotpLogin\Requests\CodeRequest;
use Empuxa\TotpLogin\Support\LoginCodeHash;
use Empuxa\TotpLogin\Tests\TestbenchTestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

require __DIR__ . '/../../vendor/autoload.php';

putenv('PGGSSENCMODE=disable');
putenv('APP_KEY=base64:' . base64_encode(str_repeat('x', 32)));

class ParallelLogin extends TestbenchTestCase
{
    public function runCheck(string $driver, string $prefix, bool $worker): void
    {
        $this->setUp();
        config([
            'database.connections.parallel' => [
                'driver'   => $driver,
                'host'     => '127.0.0.1',
                'port'     => getenv('OTP_DB_PORT') ?: ($driver === 'mysql' ? 3306 : 5432),
                'database' => 'otp_test',
                'username' => 'otp',
                'password' => 'otp_ci',
                'prefix'   => $prefix,
            ],
            'database.default'              => 'parallel',
            'cache.default'                 => 'array',
        ]);
        $db = DB::connection();
        if ($worker) {
            Notification::fake();
            session(['email' => 'user@example.com']);
            $db->beforeExecuting(static function ($sql) {
                if (str_contains(strtolower($sql), 'for update')) {
                    echo "locking\n";
                }
            });
            $request = CodeRequest::create('/login/code', 'POST', ['code' => str_split('123456')]);
            try {
                $request->authenticate();
                echo "accepted\n";
            } catch (ValidationException $e) {
                if (! isset($e->errors()['code'])) {
                    throw $e;
                }
                echo "rejected\n";
            }

            return;
        }

        $schema = $db->getSchemaBuilder();
        $schema->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('login_totp_code')->nullable();
            $table->timestamp('login_totp_code_valid_until');
            $table->timestamps();
        });

        $workers = [];
        try {
            User::create(['email' => 'user@example.com', 'login_totp_code' => Hash::make(LoginCodeHash::input('user@example.com', '123456')), 'login_totp_code_valid_until' => now()->addMinutes(5)]);

            // Hold the row until both independent connections reach SELECT FOR UPDATE.
            $db->transaction(function () use ($driver, $prefix, &$workers) {
                User::query()->lockForUpdate()->firstOrFail();
                for ($i = 0; $i < 2; $i++) {
                    $process = new Process([PHP_BINARY, __FILE__, $driver, $prefix]);
                    $workers[] = $process;
                    $process->setTimeout(30)->start();
                }
                foreach ($workers as $process) {
                    if (! $process->waitUntil(fn ($type, $output) => str_contains($output, 'locking'))) {
                        throw new RuntimeException('Worker did not try to lock the row. ' . $process->getErrorOutput() . $process->getOutput());
                    }
                }
            });

            $results = [];
            foreach ($workers as $process) {
                if ($process->wait() !== 0) {
                    throw new RuntimeException($process->getErrorOutput() . $process->getOutput());
                }
                $lines = explode("\n", trim($process->getOutput()));
                $results[] = end($lines);
            }
            sort($results);
            if ($results !== ['accepted', 'rejected']) {
                throw new RuntimeException(json_encode($results));
            }
            echo "$driver passed (one acceptance, one rejection)\n";
        } finally {
            foreach ($workers as $process) {
                $process->stop();
            }
            $schema->drop('users');
        }
    }
}

if (! in_array($argv[1] ?? null, ['mysql', 'pgsql'], true)) {
    throw new InvalidArgumentException('Specify mysql or pgsql.');
}

try {
    (new ParallelLogin('runCheck'))->runCheck($argv[1], $argv[2] ?? 'otp_' . bin2hex(random_bytes(6)) . '_', isset($argv[2]));
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage() . PHP_EOL);
    exit(1);
}
