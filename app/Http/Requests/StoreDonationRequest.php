<?php

namespace App\Http\Requests;

use App\Enums\Frequency;
use App\Models\Campaign;
use App\Rules\TaxCode;
use App\Services\Integrations;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDonationRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless($this->route('campaign')->active, 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('donor.tax_code');

        if (is_string($code)) {
            $this->merge(['donor' => ['tax_code' => strtoupper(preg_replace('/\s+/', '', $code))] + $this->input('donor')]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(Integrations $integrations): array
    {
        /** @var Campaign $campaign */
        $campaign = $this->route('campaign');
        $methods = $integrations->availableMethods();
        $frequencies = array_filter(Frequency::cases(), fn ($f) => $campaign->minimumFor($f) !== null);
        $frequency = Frequency::tryFrom($this->string('frequency')->toString());

        $rules = [
            'amount' => ['bail', 'required', 'integer:strict', 'min:'.($frequency ? $campaign->minimumFor($frequency) ?? 1 : 1), 'max:'.config('donations.max_amount')],
            'frequency' => ['bail', 'required', 'string', Rule::in(array_column($frequencies, 'value'))],
            'method' => [
                'bail', 'required', 'string', Rule::in(array_keys($methods)),
                function (string $attribute, string $value, Closure $fail) use ($methods, $frequency) {
                    if ($frequency?->isRecurring() && ! $methods[$value]) {
                        $fail('Questo metodo di pagamento non accetta donazioni regolari.');
                    }
                },
            ],
            // La carta va dal browser al gateway. Se arriva qui la pagina è sbagliata, e deve accorgersene subito.
            'card' => ['prohibited'],
            'note' => ['nullable', 'string', 'max:500'],
            'return_url' => [
                'bail', 'nullable', 'string', 'max:2000',
                function (string $attribute, string $value, Closure $fail) use ($campaign) {
                    if (! $campaign->allowsReturnTo($value)) {
                        $fail('Questo indirizzo di ritorno non è ammesso per la campagna.');
                    }
                },
            ],

            'donor' => ['required', 'array'],
            'donor.type' => ['sometimes', 'string', Rule::in(['person', 'company'])],
            'donor.first_name' => ['nullable', 'required_unless:donor.type,company', 'string', 'max:100'],
            'donor.last_name' => ['nullable', 'required_unless:donor.type,company', 'string', 'max:100'],
            'donor.company_name' => ['nullable', 'required_if:donor.type,company', 'string', 'max:255'],
            'donor.email' => ['required', 'string', 'email:rfc', 'max:255'],
            'donor.phone' => ['nullable', 'string', 'max:32'],
            'donor.tax_code' => ['bail', 'nullable', 'string', 'max:32', ...($this->input('donor.country', 'IT') === 'IT' ? [new TaxCode] : [])],
            'donor.vat_number' => ['nullable', 'string', 'max:32'],
            'donor.birth_date' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'donor.address' => ['nullable', 'string', 'max:255'],
            'donor.postal_code' => ['nullable', 'string', 'max:16'],
            'donor.city' => ['nullable', 'string', 'max:100'],
            'donor.province' => ['nullable', 'string', 'max:100'],
            'donor.country' => ['sometimes', 'string', 'regex:/^[A-Z]{2}$/'],
            'donor.locale' => ['sometimes', 'string', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],

            'consents' => ['required', 'array'],
        ];

        foreach (config('donations.consents') as $purpose => $required) {
            $rules["consents.$purpose"] = $required ? ['required', 'accepted'] : ['sometimes', 'boolean'];
        }

        return $rules;
    }
}
