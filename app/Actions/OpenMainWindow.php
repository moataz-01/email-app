<?php

namespace App\Actions;

use Native\Desktop\Facades\Window;

class OpenMainWindow
{
    /**
     * Opens Letter's window. When it is already open, NativePHP brings it to the front instead.
     */
    public function handle(): void
    {
        Window::open()
            ->route('home')
            ->width(1440)
            ->height(900)
            ->minWidth(800)
            ->minHeight(600)
            ->preventLeaveDomain()
            ->suppressNewWindows();
    }
}
