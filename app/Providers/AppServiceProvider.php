<?php

namespace App\Providers;

use App\Contracts\CredentialCipher;
use App\Contracts\DnsResolver;
use App\Contracts\ImapConnectionTester;
use App\Contracts\MailServerProbe;
use App\Contracts\NewMailNotifier;
use App\Contracts\Pop3ConnectionTester;
use App\Contracts\SmtpConnectionTester;
use App\Contracts\SmtpMessageSender;
use App\Http\Middleware\NativeBrowserGate;
use App\Services\Credentials\NativeCredentialCipher;
use App\Services\Mail\DesktopNewMailNotifier;
use App\Services\Mail\Discovery\SocketMailServerProbe;
use App\Services\Mail\Discovery\SystemDnsResolver;
use App\Services\Mail\Imap\ImapProtocolConnectionTester;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\Imap\StreamImapSocket;
use App\Services\Mail\Pop3\Pop3ProtocolConnectionTester;
use App\Services\Mail\Pop3\RawPop3Client;
use App\Services\Mail\Smtp\EsmtpConnectionTester;
use App\Services\Mail\Smtp\EsmtpMessageSender;
use App\Services\NativeBuild;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Fortify;
use Native\Desktop\Builder\Builder;
use Native\Desktop\Drivers\Electron\ElectronServiceProvider;
use Native\Desktop\Http\Middleware\PreventRegularBrowserAccess;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Fortify::ignoreRoutes();
        $this->app->bind(CredentialCipher::class, NativeCredentialCipher::class);
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
        $this->app->bind(MailServerProbe::class, fn (): SocketMailServerProbe => new SocketMailServerProbe(new StreamImapSocket(5.0)));
        $this->app->bind(PreventRegularBrowserAccess::class, NativeBrowserGate::class);
        $this->app->bind(ImapConnectionTester::class, ImapProtocolConnectionTester::class);
        $this->app->bind(RawImapClient::class, fn (): RawImapClient => new RawImapClient(new StreamImapSocket(40.0)));
        $this->app->bind(Pop3ConnectionTester::class, Pop3ProtocolConnectionTester::class);
        // Downloaded messages can have lines far longer than protocol responses; RFC 5322's 998 is often exceeded.
        $this->app->bind(RawPop3Client::class, fn (): RawPop3Client => new RawPop3Client(new StreamImapSocket(40.0, maxLineBytes: 1_048_576)));
        $this->app->bind(SmtpConnectionTester::class, EsmtpConnectionTester::class);
        $this->app->bind(SmtpMessageSender::class, EsmtpMessageSender::class);
        $this->app->bind(NewMailNotifier::class, DesktopNewMailNotifier::class);
        $this->app->bind(Builder::class, fn (): NativeBuild => new NativeBuild(
            buildPath: ElectronServiceProvider::buildPath(),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        // Periodic mail sync comes from the scheduler, which `php artisan dev` does not start by itself.
        DevCommands::artisan('schedule:work', 'scheduler');
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
