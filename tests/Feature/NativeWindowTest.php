<?php

use App\Providers\NativeAppServiceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Native\Desktop\Events\App\OpenedFromURL;

test('desktop opens the local launch route with usable resizing limits', function () {
    config(['nativephp-internal.api_url' => 'http://native.test/']);
    Http::preventStrayRequests();
    Http::fake(['http://native.test/window/open' => Http::response([])]);

    (new NativeAppServiceProvider)->boot();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://native.test/window/open'
        && $request['url'] === route('home')
        && $request['width'] === 1440
        && $request['height'] === 900
        && $request['minWidth'] === 800
        && $request['minHeight'] === 600);
});

test('desktop main window cannot leave the local app or open new windows', function () {
    config(['nativephp-internal.api_url' => 'http://native.test/']);
    Http::preventStrayRequests();
    Http::fake(['http://native.test/window/open' => Http::response([])]);

    (new NativeAppServiceProvider)->boot();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://native.test/window/open'
        && $request['preventLeaveDomain'] === true
        && $request['suppressNewWindows'] === true);
});

test('starting Letter again asks the running app to show its main window', function (string $url) {
    config(['nativephp-internal.api_url' => 'http://native.test/']);
    Http::preventStrayRequests();
    Http::fake(['http://native.test/window/open' => Http::response([])]);

    event(new OpenedFromURL($url));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://native.test/window/open'
        && $request['id'] === 'main'
        && $request['url'] === route('home'));
})->with([
    'a second start' => 'C:\\Program Files\\Letter\\letter.exe',
    'a link from a web page, whose address is ignored' => 'letter-mail://accounts/1/edit?next=https://example.test',
]);

test('the desktop shell is told to keep a single running copy', function () {
    expect(config('nativephp.deeplink_scheme'))->toBe('letter-mail');
});
