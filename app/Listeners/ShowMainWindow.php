<?php

namespace App\Listeners;

use App\Actions\OpenMainWindow;
use Native\Desktop\Events\App\OpenedFromURL;

class ShowMainWindow
{
    public function __construct(private readonly OpenMainWindow $openMainWindow) {}

    /**
     * NativePHP sends this event when Letter is started again while it runs, and when a web page opens its
     * link scheme. The address can come from any page, so it is never read: Letter only shows its window.
     */
    public function handle(OpenedFromURL $event): void
    {
        $this->openMainWindow->handle();
    }
}
