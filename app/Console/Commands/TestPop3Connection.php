<?php

namespace App\Console\Commands;

use App\Contracts\Pop3ConnectionTester;
use App\Services\Mail\ConnectionTesting\MailServerRules;
use App\Services\Mail\ConnectionTesting\Pop3ConnectionSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Throwable;

#[Signature('mail:test-pop3 {--host= : POP3 hostname} {--port= : Port, defaults to 995 for TLS or 110 for STARTTLS} {--encryption=tls : tls or starttls} {--username= : POP3 username}')]
#[Description('Test a real POP3 login without saving credentials or downloading mail')]
class TestPop3Connection extends Command
{
    public function handle(Pop3ConnectionTester $tester): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Run this command interactively so the password can be entered securely.');

            return self::FAILURE;
        }

        $settings = [
            'pop3_host' => $this->option('host') ?? $this->ask('POP3 hostname'),
            'pop3_username' => $this->option('username') ?? $this->ask('POP3 username'),
            'pop3_encryption' => $this->option('encryption'),
            'pop3_port' => $this->option('port') ?? ($this->option('encryption') === 'starttls' ? 110 : 995),
        ];
        $rules = MailServerRules::forProtocol('pop3');
        $passwordRules = ['pop3_password' => $rules['pop3_password']];
        unset($rules['pop3_password']);
        $validator = Validator::make($settings, $rules);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        try {
            $password = $this->secret('POP3 password or app password', fallback: false);
        } catch (Throwable) {
            $this->error('Hidden password input is unavailable. Use an interactive terminal.');

            return self::FAILURE;
        }
        if (Validator::make(['pop3_password' => $password], $passwordRules)->fails()) {
            $this->error('Enter a nonempty password without control characters, up to 4096 characters.');

            return self::FAILURE;
        }

        $result = $tester->test(new Pop3ConnectionSettings(
            host: $settings['pop3_host'], port: (int) $settings['pop3_port'],
            encryption: $settings['pop3_encryption'], username: $settings['pop3_username'], password: $password,
        ));
        unset($password);
        if (! $result->successful) {
            $this->error($result->summary);

            return self::FAILURE;
        }
        $this->info('POP3 login succeeded. No credentials were saved and no messages were downloaded.');

        return self::SUCCESS;
    }
}
