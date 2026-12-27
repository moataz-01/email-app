<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Validator;

class SendMailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'account' => ['required', 'integer', 'min:1'],
            'mode' => ['sometimes', 'required', 'string', 'in:new,reply,reply_all,forward'],
            'original_message' => ['nullable', 'required_if:mode,reply,reply_all,forward', 'prohibited_if:mode,new', 'integer', 'min:1'],
            'forward_attachments' => ['sometimes', 'array', 'max:5', 'prohibited_unless:mode,forward'],
            'forward_attachments.*' => ['required', 'integer', 'min:1', 'distinct'],
            'to' => ['required', 'string', 'max:8192'],
            'cc' => ['nullable', 'string', 'max:8192'],
            'bcc' => ['nullable', 'string', 'max:8192'],
            'subject' => ['required', 'string', 'max:255', 'not_regex:/[\r\n\x00]/'],
            'body' => ['required', 'string', 'max:100000'],
            'attachments' => ['sometimes', 'array', 'max:5'],
            'attachments.*' => ['required', 'file', 'max:10240'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $totalRecipients = 0;
            foreach (['to', 'cc', 'bcc'] as $field) {
                if ($validator->errors()->has($field)) {
                    continue;
                }

                $addresses = $this->addresses($field);
                $totalRecipients += count($addresses);
                if (count($addresses) > 25) {
                    $validator->errors()->add($field, 'Use no more than 25 addresses in this field.');

                    continue;
                }

                foreach ($addresses as $address) {
                    if (ValidatorFacade::make(['address' => $address], [
                        'address' => ['required', 'email:rfc', 'max:255'],
                    ])->fails()) {
                        $validator->errors()->add($field, 'Enter valid email addresses separated by commas.');

                        break;
                    }
                }
            }
            if ($totalRecipients > 50) {
                $validator->errors()->add('to', 'Use no more than 50 recipients in one message.');
            }

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $files = $this->file('attachments', []);
            $totalBytes = 0;
            foreach (is_array($files) ? $files : [] as $file) {
                $totalBytes += $file->getSize();
            }
            if ($totalBytes > 15 * 1024 * 1024) {
                $validator->errors()->add('attachments', 'Attachments must total no more than 15 MB.');
            }
        }];
    }

    /** @return list<string> */
    public function addresses(string $field): array
    {
        $value = trim($this->string($field)->toString());

        return $value === '' ? [] : array_map(trim(...), explode(',', $value));
    }
}
