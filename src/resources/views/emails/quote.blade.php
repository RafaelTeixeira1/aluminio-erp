<x-mail::message>
# Orçamento {{ $quote->display_number }}

Olá{{ $clientName ? ' '.$clientName : '' }},

Segue em anexo o orçamento solicitado.

- **Data de emissão:** {{ $quote->created_at?->format('d/m/Y') }}
@if($quote->valid_until)
- **Válido até:** {{ $quote->valid_until->format('d/m/Y') }}
@endif

<x-mail::table>
| Produto | Quantidade | Preço unitário | Total |
|:--------|-----------:|---------------:|------:|
@foreach($quote->items as $item)
| {{ str_replace('|', '/', $item->item_name) }} | {{ number_format((float) $item->quantity, 2, ',', '.') }} | R$ {{ number_format((float) $item->unit_price, 2, ',', '.') }} | R$ {{ number_format((float) $item->line_total, 2, ',', '.') }} |
@endforeach
</x-mail::table>

- **Subtotal:** R$ {{ number_format((float) $quote->subtotal, 2, ',', '.') }}
- **Desconto:** R$ {{ number_format((float) $quote->discount, 2, ',', '.') }}
- **Total:** R$ {{ number_format((float) $quote->total, 2, ',', '.') }}

Se tiver dúvidas sobre este orçamento, fale com a gente:

@if($phone)
- **Telefone:** {{ $phone }}
@endif
@if($whatsapp)
- **WhatsApp:** {{ $whatsapp }}
@endif
@if($contactEmail)
- **E-mail:** {{ $contactEmail }}
@endif

Atenciosamente,<br>
{{ config('app.company_name', config('app.name')) }}
</x-mail::message>
