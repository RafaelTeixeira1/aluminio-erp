<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ConfirmSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Na API continua opcional, para nao quebrar quem ja confirma sem informar.
            'payment_method' => [$this->is('api/*') ? 'nullable' : 'required', Rule::enum(PaymentMethod::class)],
            'received_now' => ['nullable', 'boolean'],
            'installments' => ['nullable', 'integer', 'min:1', 'max:24'],
            'first_due_date' => ['nullable', 'date'],
            'interval_days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $method = PaymentMethod::tryFrom((string) $this->input('payment_method'));
            $installments = (int) $this->input('installments', 1);

            if ($method?->isImmediate() && $installments > 1) {
                $validator->errors()->add('installments', $method->label().' é sempre em uma vez.');
            }

            $needsDueDate = $method !== null ? !$method->isImmediate() : $installments > 1;
            if ($needsDueDate && !$this->filled('first_due_date')) {
                $validator->errors()->add('first_due_date', 'Informe a data do primeiro vencimento.');
            }
        });
    }

    public function messages(): array
    {
        return ['payment_method.required' => 'Escolha a forma de pagamento.'];
    }

    /**
     * @return array<string, mixed>
     */
    public function financialOptions(): array
    {
        return [
            'payment_method' => $this->validated('payment_method'),
            'received_now' => $this->boolean('received_now'),
            'installments' => (int) ($this->validated('installments') ?? 1),
            'first_due_date' => $this->validated('first_due_date'),
            'interval_days' => (int) ($this->validated('interval_days') ?? 30),
        ];
    }
}
