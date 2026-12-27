<?php

use App\Services\NativeBuild;
use Illuminate\Process\Exceptions\ProcessFailedException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Native\Desktop\Builder\Builder;
use Native\Desktop\Drivers\Electron\ElectronServiceProvider;

test('native commands resolve the application builder with the native build directory', function () {
    $builder = app(Builder::class);

    expect($builder)->toBeInstanceOf(NativeBuild::class);
    expect($builder->buildPath())->toBe(rtrim(ElectronServiceProvider::buildPath(), '/'));
});

test('composer gets the build timeout and only build artifacts are pruned after success', function (?int $timeout, int $expectedTimeout) {
    if ($timeout !== null) {
        config(['nativephp.build.composer_timeout' => $timeout]);
    }
    $disk = Storage::fake('native-build');
    $disk->put('app/vendor/bin/tool', 'temporary');
    $disk->put('app/vendor/nativephp/php-bin/bin/php.zip', 'temporary');
    $disk->put('app/vendor/autoload.php', 'keep');
    $disk->put('source/vendor/bin/tool', 'keep');
    Process::preventStrayProcesses();
    Process::fake(['composer install --no-dev --no-interaction --prefer-dist' => Process::result()]);
    $builder = new NativeBuild($disk->path(''));

    $builder->pruneVendorDirectory();

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === 'composer install --no-dev --no-interaction --prefer-dist'
        && $process->path === $builder->buildPath('app')
        && $process->timeout === $expectedTimeout);
    $disk->assertMissing(['app/vendor/bin/tool', 'app/vendor/nativephp/php-bin/bin/php.zip']);
    $disk->assertExists(['app/vendor/autoload.php', 'source/vendor/bin/tool']);
})->with([[null, 1800], [2400, 2400]]);

test('a failed composer install stops packaging without pruning its diagnostic files', function () {
    $disk = Storage::fake('native-build');
    $disk->put('app/vendor/bin/tool', 'keep');
    Process::preventStrayProcesses();
    Process::fake(['composer install --no-dev --no-interaction --prefer-dist' => Process::result(exitCode: 1)]);
    $builder = new NativeBuild($disk->path(''));

    expect(fn () => $builder->pruneVendorDirectory())->toThrow(ProcessFailedException::class);

    $disk->assertExists('app/vendor/bin/tool');
});

test('packaging excludes development configuration caches while retaining app source', function () {
    $disk = Storage::fake('native-build');
    $disk->put('source/bootstrap/cache/config.php', 'development secrets');
    $disk->put('source/bootstrap/cache/routes-v7.php', 'development routes');
    $disk->put('source/app/example.php', 'app source');
    $builder = new NativeBuild($disk->path('build'), $disk->path('source'));

    $builder->copyToBuildDirectory();

    $disk->assertMissing(['build/app/bootstrap/cache/config.php', 'build/app/bootstrap/cache/routes-v7.php']);
    $disk->assertExists('build/app/app/example.php');
});

test('packaging leaves out development files, server rendering output and private local files', function (string $path) {
    $disk = Storage::fake('native-build');
    $disk->put('source/'.$path, 'not for users');
    $disk->put('source/app/example.php', 'app source');
    $disk->put('source/public/build/manifest.json', 'built assets');
    $disk->put('source/resources/views/app.blade.php', 'app view');
    $builder = new NativeBuild($disk->path('build'), $disk->path('source'));

    $builder->copyToBuildDirectory();

    $disk->assertMissing('build/app/'.$path);
    $disk->assertExists([
        'build/app/app/example.php', 'build/app/public/build/manifest.json', 'build/app/resources/views/app.blade.php',
    ]);
})->with([
    'tests' => 'tests/Feature/ExampleTest.php',
    'documents' => 'docs/milestones.md',
    'workflows' => '.github/workflows/release.yml',
    'assistant settings' => '.claude/settings.local.json',
    'assistant skills' => '.agents/skills/example/SKILL.md',
    'project rules' => '.ai/rules/app.md',
    'editor settings' => '.vscode/settings.json',
    'tool server settings' => '.mcp.json',
    'other environments' => '.env.production',
    'server rendering bundle' => 'bootstrap/ssr/ssr.js',
    'private storage' => 'storage/app/private/export.eml',
    'storage keys' => 'storage/oauth-private.key',
    'development server marker' => 'public/hot',
]);

test('an invalid build timeout fails before running composer', function () {
    config(['nativephp.build.composer_timeout' => 0]);
    Process::preventStrayProcesses();
    Process::fake();

    expect(fn () => app(Builder::class)->pruneVendorDirectory())->toThrow(InvalidArgumentException::class);

    Process::assertNothingRan();
});

test('the bundled environment keeps sign-in client settings but strips real secrets', function () {
    $disk = Storage::fake('native-build');
    $disk->put('.env', implode("\n", [
        'GOOGLE_OAUTH_CLIENT_ID=google-client',
        'GOOGLE_OAUTH_CLIENT_SECRET_DESKTOP=google-desktop-client-secret',
        'MICROSOFT_OAUTH_CLIENT_ID=microsoft-client',
        'AZURE_CLIENT_SECRET=signing-secret',
        'MAIL_RELAY_SECRET=relay-secret',
    ]));

    (new NativeBuild($disk->path('')))->cleanEnvFile($disk->path('.env'));

    expect($disk->get('.env'))
        ->toContain('GOOGLE_OAUTH_CLIENT_ID=google-client')
        ->toContain('GOOGLE_OAUTH_CLIENT_SECRET_DESKTOP=google-desktop-client-secret')
        ->toContain('MICROSOFT_OAUTH_CLIENT_ID=microsoft-client')
        ->not->toContain('signing-secret')
        ->not->toContain('relay-secret');
});
