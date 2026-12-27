<?php

namespace Database\Factories;

use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\MailPendingChange;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MailPendingChange>
 */
class MailPendingChangeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mail_account_id' => MailAccount::factory(),
            'mailbox_id' => fn (array $attributes): int => Mailbox::factory()->create(['mail_account_id' => $attributes['mail_account_id']])->id,
            'uid' => (string) fake()->numberBetween(1, 10_000),
            'uid_validity' => '7',
            'action' => 'mark_read',
        ];
    }
}
