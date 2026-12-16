<?php

namespace App\Services;

use App\Enums\QuoteStatus;
use App\Models\CatalogItem;
use App\Models\Quote;
use DomainException;
use Illuminate\Support\Facades\DB;

class QuoteService
{
    public function __construct(
        private readonly SequenceService $sequenceService
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data, ?int $userId): Quote
    {
        return DB::transaction(function () use ($data, $userId): Quote {
            $quote = Quote::create([
                'client_id' => $data['client_id'] ?? null,
                'created_by_user_id' => $userId,
                'status' => $data['status'] ?? 'aberto',
                'subtotal' => $data['subtotal'] ?? 0,
                'discount' => $data['discount'] ?? 0,
                'total' => $data['total'] ?? 0,
                'valid_until' => $data['valid_until'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'notes' => $data['notes'] ?? null,
                'item_quantification_notes' => $data['item_quantification_notes'] ?? null,
            ]);

            // Gera número sequencial do orçamento
            $quoteNumber = $this->sequenceService->generateNext(
                'QT_ORCAMENTO',
                'Quote',
                $quote->id
            );
            $quote->update(['quote_number' => $quoteNumber]);

            return $quote->fresh();
        });
    }

    /**
     * Atualiza cabecalho e itens juntos, respeitando o estado atual do orcamento.
     *
     * @param array<string, mixed> $data
     * @param array<int, array<string, mixed>>|null $items null mantem os itens como estao
     */
    public function update(Quote $quote, array $data, ?array $items = null, bool $refreshPrices = false): Quote
    {
        return DB::transaction(function () use ($quote, $data, $items, $refreshPrices): Quote {
            $quote = $this->lockEditable($quote);
            $status = $quote->currentStatus();

            // Reabrir uma proposta vencida ou cancelada e fazer uma proposta nova: vale o preco de hoje.
            $refreshPrices = $refreshPrices || !$status->keepsAgreedPrices();

            $target = QuoteStatus::tryFrom((string) ($data['status'] ?? $status->value));
            if ($target === null || !$status->canTransitionTo($target)) {
                throw new DomainException("Orcamento {$status->value} nao pode passar para ".($data['status'] ?? '-').'.');
            }
            $data['status'] = $target->value;

            $quote->fill($data);
            if ($target->isConvertible() && $target !== $status && $quote->isPastDue()) {
                throw new DomainException('Informe uma nova data de validade para reabrir ou aprovar este orcamento.');
            }
            $quote->save();

            return $items === null
                ? $this->recalculate($quote)
                : $this->replaceItems($quote, $items, $refreshPrices);
        });
    }

    public function delete(Quote $quote): void
    {
        DB::transaction(function () use ($quote): void {
            $this->lockEditable($quote)->delete();
        });
    }

    private function lockEditable(Quote $quote): Quote
    {
        $locked = Quote::query()->whereKey($quote->getKey())->lockForUpdate()->firstOrFail();

        if (!$locked->currentStatus()->isEditable()) {
            throw new DomainException('Orcamento ja convertido em venda nao pode ser alterado.');
        }

        return $locked;
    }

    public function expireOverdueQuotes(): int
    {
        return Quote::query()
            ->whereIn('status', ['aberto', 'aprovado'])
            ->whereNotNull('valid_until')
            ->whereDate('valid_until', '<', now()->toDateString())
            ->update(['status' => 'expirado']);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public function replaceItems(Quote $quote, array $items, bool $refreshPrices = false): Quote
    {
        return DB::transaction(function () use ($quote, $items, $refreshPrices) {
            $quote = $this->lockEditable($quote);

            // Precos ja combinados, por produto, na ordem das linhas.
            $agreedPrices = [];
            if (!$refreshPrices) {
                foreach ($quote->items()->whereNotNull('catalog_item_id')->orderBy('id')->get() as $current) {
                    $agreedPrices[$current->catalog_item_id][] = (float) $current->unit_price;
                }
            }

            $quote->items()->delete();

            foreach ($items as $payload) {
                $catalogItem = null;
                if (!empty($payload['catalog_item_id'])) {
                    $catalogItem = CatalogItem::query()->findOrFail($payload['catalog_item_id']);
                }

                $quantity = (float) ($payload['quantity'] ?? 0);
                $unitPrice = $catalogItem !== null
                    ? (float) ($this->nextAgreedPrice($agreedPrices, $catalogItem->id) ?? $catalogItem->price)
                    : (float) ($payload['unit_price'] ?? 0);
                $itemName = $catalogItem !== null
                    ? (string) $catalogItem->name
                    : (string) ($payload['item_name'] ?? '');
                $itemType = $catalogItem !== null
                    ? (string) $catalogItem->item_type
                    : (string) ($payload['item_type'] ?? 'produto');

                $quote->items()->create([
                    'catalog_item_id' => $catalogItem?->id,
                    'item_name' => $itemName,
                    'item_type' => $itemType,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'width_mm' => $payload['width_mm'] ?? null,
                    'height_mm' => $payload['height_mm'] ?? null,
                    'line_total' => $quantity * $unitPrice,
                    'metadata' => $payload['metadata'] ?? null,
                ]);
            }

            return $this->recalculate($quote->fresh());
        });
    }

    /**
     * @param array<int, array<int, float>> $agreedPrices
     */
    private function nextAgreedPrice(array &$agreedPrices, int $catalogItemId): ?float
    {
        $prices = $agreedPrices[$catalogItemId] ?? [];
        if ($prices === []) {
            return null;
        }

        // Linha extra do mesmo produto repete o ultimo preco combinado.
        if (count($prices) > 1) {
            array_shift($agreedPrices[$catalogItemId]);
        }

        return $prices[0];
    }

    public function recalculate(Quote $quote): Quote
    {
        $subtotal = (float) $quote->items()->sum('line_total');
        $discount = max(0, min((float) $quote->discount, $subtotal));
        $total = $subtotal - $discount;

        $quote->update([
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
        ]);

        return $quote->fresh(['items', 'designSketches', 'pieceDesigns', 'client']);
    }
}
