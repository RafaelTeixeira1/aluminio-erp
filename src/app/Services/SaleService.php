<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\Quote;
use App\Models\Sale;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;

class SaleService
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly ReceivableService $receivableService,
        private readonly SequenceService $sequenceService,
        private readonly AuditLogService $auditLogService,
    )
    {
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, array<string, mixed>> $items
     */
    public function create(array $data, array $items, ?int $userId): Sale
    {
        return DB::transaction(function () use ($data, $items, $userId): Sale {
            $sale = Sale::query()->create([
                'client_id' => $data['client_id'] ?? null,
                'discount' => $data['discount'] ?? 0,
                'status' => Sale::STATUS_PENDING,
                'created_by_user_id' => $userId,
            ]);

            $sale->update(['sale_number' => $this->sequenceService->generateNext('VD_VENDA', 'Sale', $sale->id)]);

            return $items !== [] ? $this->replaceItems($sale, $items) : $sale;
        });
    }

    public function createFromQuote(Quote $quote, ?int $userId): Sale
    {
        return DB::transaction(function () use ($quote, $userId) {
            $quote = Quote::query()->whereKey($quote->getKey())->lockForUpdate()->firstOrFail();
            $quote->load('items', 'client');

            $alreadyConverted = Sale::query()
                ->notCanceled()
                ->where('quote_id', $quote->id)
                ->exists();

            if ($quote->status === 'convertido' || $alreadyConverted) {
                throw new DomainException('Este orcamento ja foi convertido em venda.');
            }

            if (!$quote->currentStatus()->isConvertible()) {
                throw new DomainException("Orcamento {$quote->status} nao pode ser convertido em venda.");
            }

            if ($quote->isPastDue()) {
                throw new DomainException('Orcamento vencido. Atualize a validade antes de converter.');
            }

            $sale = Sale::create([
                'client_id' => $quote->client_id,
                'quote_id' => $quote->id,
                'created_by_user_id' => $userId,
                'status' => 'pendente',
                'subtotal' => $quote->subtotal,
                'discount' => $quote->discount,
                'total' => $quote->total,
            ]);

            // Gera número sequencial da venda
            $saleNumber = $this->sequenceService->generateNext(
                'VD_VENDA',
                'Sale',
                $sale->id
            );
            $sale->update(['sale_number' => $saleNumber]);

            foreach ($quote->items as $item) {
                $sale->items()->create([
                    'catalog_item_id' => $item->catalog_item_id,
                    'item_name' => $item->item_name,
                    'item_type' => $item->item_type,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_total' => $item->line_total,
                    'metadata' => $item->metadata,
                ]);
            }

            $quote->update(['status' => 'convertido']);

            $this->auditLogService->record(
                action: 'quote.converted_to_sale',
                userId: $userId,
                entityType: Sale::class,
                entityId: $sale->id,
                payload: [
                    'quote_id' => $quote->id,
                    'total' => (float) $sale->total,
                ],
            );

            return $sale->fresh(['items', 'client']);
        });
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public function replaceItems(Sale $sale, array $items): Sale
    {
        return DB::transaction(function () use ($sale, $items) {
            $sale = $this->lockEditable($sale);
            $sale->items()->delete();

            foreach ($items as $payload) {
                $catalogItem = null;
                if (!empty($payload['catalog_item_id'])) {
                    $catalogItem = CatalogItem::query()->findOrFail($payload['catalog_item_id']);
                }

                $quantity = (float) ($payload['quantity'] ?? 0);
                $unitPrice = (float) ($payload['unit_price'] ?? ($catalogItem?->price ?? 0));

                $sale->items()->create([
                    'catalog_item_id' => $catalogItem?->id,
                    'item_name' => (string) ($payload['item_name'] ?? $catalogItem?->name ?? ''),
                    'item_type' => (string) ($payload['item_type'] ?? $catalogItem?->item_type ?? 'produto'),
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => $quantity * $unitPrice,
                    'metadata' => $payload['metadata'] ?? null,
                ]);
            }

            return $this->recalculate($sale->fresh());
        });
    }

    public function recalculate(Sale $sale): Sale
    {
        $this->assertEditable($sale);

        $subtotal = (float) $sale->items()->sum('line_total');
        $discount = max(0, min((float) $sale->discount, $subtotal));
        $total = $subtotal - $discount;

        $sale->update([
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
        ]);

        return $sale->fresh(['items', 'client', 'quote']);
    }

    /**
     * @param array<string, mixed> $financialOptions
     */
    public function confirmSale(Sale $sale, ?int $userId, array $financialOptions = []): Sale
    {
        return DB::transaction(function () use ($sale, $userId, $financialOptions) {
            $sale = $this->lockEditable($sale);
            $sale->load('items.catalogItem');

            // Ordem fixa de produtos evita deadlock entre vendas simultaneas.
            foreach ($sale->items->sortBy('catalog_item_id') as $item) {
                if ($item->catalog_item_id === null) {
                    continue;
                }

                $catalogItem = $item->catalogItem;
                if ($catalogItem === null) {
                    throw new DomainException('Item de venda sem produto vinculado.');
                }

                $this->stockService->outputForSale(
                    item: $catalogItem,
                    quantity: (float) $item->quantity,
                    userId: $userId,
                    saleId: (int) $sale->id,
                );
            }

            $sale->update([
                'status' => 'confirmada',
                'confirmed_at' => now(),
            ]);

            $receivable = $this->receivableService->createFromSale($sale, $userId);

            $installments = max(1, (int) ($financialOptions['installments'] ?? 1));
            if ($installments > 1) {
                $firstDueDate = !empty($financialOptions['first_due_date'])
                    ? Carbon::parse((string) $financialOptions['first_due_date'])
                    : now();
                $intervalDays = max(1, (int) ($financialOptions['interval_days'] ?? 30));

                $this->receivableService->splitIntoInstallments(
                    receivable: $receivable,
                    installments: $installments,
                    firstDueDate: $firstDueDate,
                    intervalDays: $intervalDays,
                    userId: $userId,
                );
            }

            $this->auditLogService->record(
                action: 'sale.confirmed',
                userId: $userId,
                entityType: Sale::class,
                entityId: $sale->id,
                payload: [
                    'total' => (float) $sale->total,
                    'items_count' => $sale->items->count(),
                ],
            );

            return $sale->fresh(['items', 'client', 'quote']);
        });
    }

    /**
     * Cancela a venda. Se ja estava confirmada, devolve o estoque e cancela os titulos.
     *
     * @param bool $refundConfirmed o usuario confirma que devolveu ao cliente o que ja foi recebido
     */
    public function cancel(Sale $sale, ?int $userId, ?string $reason = null, bool $refundConfirmed = false): Sale
    {
        return DB::transaction(function () use ($sale, $userId, $reason, $refundConfirmed): Sale {
            $sale = Sale::query()->whereKey($sale->getKey())->lockForUpdate()->firstOrFail();

            if ($sale->status === Sale::STATUS_CANCELED) {
                throw new DomainException('Venda ja esta cancelada.');
            }

            $refunded = 0.0;

            if ($sale->status === Sale::STATUS_CONFIRMED) {
                $refunded = $this->receivableService->cancelForSale($sale, $userId);

                // A excecao desfaz a transacao inteira, inclusive o cancelamento dos titulos acima.
                if ($refunded > 0 && !$refundConfirmed) {
                    throw new DomainException(
                        'Esta venda ja tem R$ '.number_format($refunded, 2, ',', '.').' recebidos. Confirme a devolucao do valor para cancelar.'
                    );
                }

                $sale->load(['items.catalogItem' => fn ($query) => $query->withTrashed()]);
                foreach ($sale->items->sortBy('catalog_item_id') as $item) {
                    if ($item->catalogItem !== null) {
                        $this->stockService->returnFromSale($item->catalogItem, (float) $item->quantity, $userId, (int) $sale->id);
                    }
                }
            }

            $previousStatus = $sale->status;
            $sale->update([
                'status' => Sale::STATUS_CANCELED,
                'canceled_at' => now(),
                'canceled_by_user_id' => $userId,
                'cancel_reason' => $reason,
            ]);

            // O orcamento volta a valer e pode ser convertido de novo.
            if ($sale->quote_id !== null) {
                Quote::query()
                    ->whereKey($sale->quote_id)
                    ->where('status', 'convertido')
                    ->update(['status' => 'aprovado']);
            }

            $this->auditLogService->record(
                action: 'sale.canceled',
                userId: $userId,
                entityType: Sale::class,
                entityId: $sale->id,
                payload: [
                    'previous_status' => $previousStatus,
                    'total' => (float) $sale->total,
                    'refunded' => $refunded,
                    'reason' => $reason,
                ],
            );

            return $sale->fresh(['items', 'client', 'quote']);
        });
    }

    private function lockEditable(Sale $sale): Sale
    {
        $locked = Sale::query()->whereKey($sale->getKey())->lockForUpdate()->firstOrFail();
        $this->assertEditable($locked);

        return $locked;
    }

    private function assertEditable(Sale $sale): void
    {
        if ($sale->status !== Sale::STATUS_PENDING) {
            throw new DomainException(
                $sale->status === Sale::STATUS_CANCELED
                    ? 'Venda cancelada nao pode ser alterada.'
                    : 'Venda concluida nao pode ser alterada.'
            );
        }
    }
}
