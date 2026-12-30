<?php

declare(strict_types=1);

namespace App\Providers;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;

/**
 * Corrects what Laravel Cloud writes into our configuration AFTER our config files are read: log channels and the attached
 * storage disk. Anywhere else this class does nothing.
 */
final class ManagedHostServiceProvider extends ServiceProvider
{
    private const LOG_CHANNELS = ['laravel-cloud-socket', 'cloud'];

    public function register(): void
    {
        if (! laravel_cloud()) {
            return;
        }

        $this->logWhereTheOwnerSays();

        // A failed write must be an error, never a silent false.
        // Only with a bucket: half a disk would stop the whole installation.
        if (config('filesystems.disks.media') !== null) {
            config(['filesystems.disks.media.throw' => true]);
        }

        // Without WebSockets there is no key, and the client refuses to be built with none while
        // the app starts. Off, and `lalapay:doctor` says what to attach.
        if (config('broadcasting.default') === 'reverb' && ! is_string(config('broadcasting.connections.reverb.key'))) {
            config(['broadcasting.default' => 'null']);
        }
    }

    /**
     * The build runs with LOG_STACK=stderr in its process, and `php artisan optimize` saves that
     * answer. The running processes have no such variable: the owner's settings are in the .env
     * file, which Laravel does not open once the configuration is saved. So it is opened here,
     * for the log settings only; every other setting is right in the saved configuration.
     */
    private function logWhereTheOwnerSays(): void
    {
        $file = $this->app->configurationIsCached() ? $this->environmentFile() : [];
        // The process first: that is where the build is told to use stderr.
        $setting = static function (string $name) use ($file): ?string {
            $value = Env::get($name) ?? $file[$name] ?? null;

            return is_string($value) && $value !== '' ? $value : null;
        };

        if (($default = $setting('LOG_CHANNEL')) !== null) {
            config(['logging.default' => $default]);
        }
        if (($stack = $setting('LOG_STACK')) !== null) {
            config(['logging.channels.stack.channels' => explode(',', $stack)]);
        }
        // The framework looks for LOG_LEVEL in the process only, and otherwise logs everything.
        if (($level = $setting('LOG_LEVEL')) !== null) {
            foreach (self::LOG_CHANNELS as $channel) {
                if (is_array(config("logging.channels.{$channel}"))) {
                    config(["logging.channels.{$channel}.level" => $level]);
                }
            }
        }
    }

    /** @return array<string, string|null> */
    private function environmentFile(): array
    {
        $path = $this->app->environmentFilePath();

        try {
            return is_readable($path) ? Dotenv::parse((string) file_get_contents($path)) : [];
        } catch (InvalidFileException) {
            return []; // its message quotes the file
        }
    }
}
