<?php

namespace App\Providers;

use App\Actions\OpenMainWindow;
use Native\Desktop\Contracts\ProvidesPhpIni;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    /**
     * Executed once the native application has been booted.
     * Use this method to open windows, register global shortcuts, etc.
     */
    public function boot(): void
    {
        app(OpenMainWindow::class)->handle();
    }

    /**
     * Return an array of php.ini directives to be set.
     *
     * @return array<string, string|int|bool>
     */
    public function phpIni(): array
    {
        return [
        ];
    }
}
