<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            // Linhas em branco do formulario sao aceitas aqui e descartadas no controller.
            'items' => ['nullable', 'array'],
            'items.*.catalog_item_id' => ['nullable', 'integer', 'exists:catalog_items,id'],
            'items.*.item_name' => ['nullable', 'string', 'max:255'],
            'items.*.item_type' => ['nullable', 'in:produto,acessorio'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.width_mm' => ['nullable', 'numeric', 'min:0'],
            'items.*.height_mm' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
