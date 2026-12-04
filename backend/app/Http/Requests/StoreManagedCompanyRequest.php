<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreManagedCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('cnpj') && is_string($this->input('cnpj'))) {
            $this->merge(['cnpj' => preg_replace('/\D/', '', $this->input('cnpj'))]);
        }
        self::normalizeEsocial($this);
    }

    public function rules(): array
    {
        return [
            'corporate_name' => ['required', 'string', 'max:255'],
            'trade_name' => ['nullable', 'string', 'max:255'],
            'cnpj' => [
                'required', 'digits:14',
                Rule::unique('managed_companies', 'cnpj')->where('company_id', app('company.id')),
                function ($attribute, $value, $fail) {
                    if (! self::validCnpj((string) $value)) {
                        $fail('O CNPJ informado é inválido.');
                    }
                },
            ],
            'risk_grade' => ['required', 'integer', 'between:1,4'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string'],
            ...self::esocialRules(),
        ];
    }

    /**
     * Campos opcionais do S-2220 (PR 2): natureza jurídica e médico responsável pelo PCMSO.
     * Os dados do médico são informados em conjunto (nome, CRM e UF); CPF é opcional.
     */
    public static function esocialRules(): array
    {
        return [
            'legal_nature_code' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4}$/'],
            'pcmso_physician_name' => ['sometimes', 'nullable', 'string', 'min:2', 'max:70',
                'required_with:pcmso_physician_crm,pcmso_physician_uf,pcmso_physician_cpf'],
            'pcmso_physician_crm' => ['sometimes', 'nullable', 'string', 'max:10',
                'required_with:pcmso_physician_name,pcmso_physician_uf,pcmso_physician_cpf'],
            'pcmso_physician_uf' => ['sometimes', 'nullable', Rule::in(\App\Services\Esocial\S2220\S2220InputMapper::UFS),
                'required_with:pcmso_physician_name,pcmso_physician_crm,pcmso_physician_cpf'],
            'pcmso_physician_cpf' => ['sometimes', 'nullable', 'digits:11', function ($attribute, $value, $fail) {
                if ($value !== null && ! \App\Services\Esocial\Support\Documents::isValidCpf((string) $value)) {
                    $fail('CPF do médico responsável pelo PCMSO inválido.');
                }
            }],
        ];
    }

    /** Normaliza máscaras/caixa dos campos do S-2220 antes da validação. */
    public static function normalizeEsocial(FormRequest $request): void
    {
        foreach (['legal_nature_code', 'pcmso_physician_cpf'] as $key) {
            if ($request->exists($key) && is_string($request->input($key))) {
                $digits = preg_replace('/\D/', '', $request->input($key));
                $request->merge([$key => $digits === '' ? null : $digits]);
            }
        }
        if ($request->exists('pcmso_physician_uf') && is_string($request->input('pcmso_physician_uf'))) {
            $uf = strtoupper(trim($request->input('pcmso_physician_uf')));
            $request->merge(['pcmso_physician_uf' => $uf === '' ? null : $uf]);
        }
    }

    public static function validCnpj(string $cnpj): bool
    {
        if (! preg_match('/^\d{14}$/', $cnpj) || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }
        foreach ([12, 13] as $length) {
            $sum = 0;
            $weight = $length === 12 ? 5 : 6;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $cnpj[$i] * $weight;
                $weight = $weight === 2 ? 9 : $weight - 1;
            }
            $mod = $sum % 11;
            $check = $mod < 2 ? 0 : 11 - $mod;
            if ((int) $cnpj[$length] !== $check) return false;
        }
        return true;
    }
}
