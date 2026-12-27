<?php

namespace Database\Factories;

use App\Models\MailAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MailAccount> */
class MailAccountFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'provider' => 'imap_smtp',
            'name' => fake()->company(),
            'email' => fake()->unique()->safeEmail(),
        ];
    }

    /** A POP3 account with implicit-TLS POP3 and STARTTLS SMTP servers; passwords are stored separately. */
    public function pop3(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'pop3_smtp',
            'pop3_host' => 'pop.example.test', 'pop3_port' => 995, 'pop3_encryption' => 'tls',
            'pop3_username' => $attributes['email'],
            'smtp_host' => 'smtp.example.test', 'smtp_port' => 587, 'smtp_encryption' => 'starttls',
            'smtp_username' => $attributes['email'],
        ]);
    }
}
