<?php

namespace App\Http\Requests;

use App\Models\MailAccount;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\RequiredIf;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class UpdateMailAccountRequest extends StoreMailAccountRequest
{
    public function authorize(): bool
    {
        $account = $this->route('account');

        return $account instanceof MailAccount && $account->hasEditableServerSettings();
    }

    /**
     * An account keeps its incoming protocol; switching between IMAP and POP3 means adding the account again.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return Arr::except(parent::rules(), 'incoming_protocol');
    }

    public function incomingProtocol(): string
    {
        $account = $this->route('account');

        return $account instanceof MailAccount && $account->usesPop3() ? 'pop3' : 'imap';
    }

    /**
     * Accounts without editable settings behave as if the edit route did not exist.
     */
    protected function failedAuthorization(): void
    {
        throw new NotFoundHttpException;
    }

    /**
     * A saved password may be kept, unless its server changes: never send it to a different host unasked.
     */
    protected function passwordRequirement(string $protocol): string|RequiredIf
    {
        $account = $this->route('account');

        return Rule::requiredIf(fn (): bool => ! $account instanceof MailAccount
            || strcasecmp((string) $this->input("{$protocol}_host"), (string) $account->getAttribute("{$protocol}_host")) !== 0);
    }
}
