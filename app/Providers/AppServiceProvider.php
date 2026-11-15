<?php

namespace App\Providers;

use App\Doctor\Diagnostics\UploadLimitsAllowUploads;
use App\Http\Controllers\Controller;
use App\Models\System\Setting;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Doctor\Doctor;
use Spatie\Backup\Events\DumpingDatabase;

use function is_string;

/**
 * @noinspection PhpUnused
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @throws BindingResolutionException
     */
    public function boot(): void
    {
        Event::listen(DumpingDatabase::class, function (DumpingDatabase $event): void {
            $rawPath = config('database.dump_binary_path');
            $configuredPath = is_string($rawPath) ? $rawPath : '';
            $binaryPath = collect([
                $configuredPath,
                '/opt/homebrew/bin',
                '/usr/local/bin',
            ])->first(fn (string $path): bool => $path !== '' && is_file($path.'/mariadb-dump'));

            if (is_string($binaryPath)) {
                $event->dbDumper->setDumpBinaryPath($binaryPath);
            }
        });

        Paginator::useBootstrapFive();

        View::share('currencySymbol', Setting::getCurrencySymbol());

        // Blade cannot read the protected controller constant directly.
        View::share('perPageGridDetail', Controller::detailGridRows());

        if (class_exists(Doctor::class)) {
            $this->app->make(Doctor::class)->diagnostic(UploadLimitsAllowUploads::class);
        }
    }
}
