<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\Quote;
use App\Models\Sale;
use App\Services\QuoteItems\QuoteItemCreatorResolver;
use DomainException;
use Illuminate\Support\Facades\DB;

class SaleService
{
    public function __construct(
        private readonly SequenceService $sequenceService,
        private readonly QuoteItemCreatorResolver $creatorResolver,
    ) {
    }

    /**
     * Venda direta, sem orcamento.
     *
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

    /**
     * Cria a venda pendente e seus itens a partir dos itens do orcamento.
     * Usado pela SaleFacade, que coordena o restante da conversao.
     */
    public function createPendingFromQuote(Quote $quote, ?int $userId): Sale
    {
        $quote->loadMissing('items');

        $sale = Sale::create([
            'client_id' => $quote->client_id,
            'quote_id' => $quote->id,
            'created_by_user_id' => $userId,
            'status' => 'pendente',
            'subtotal' => $quote->subtotal,
            'discount' => $quote->discount,
            'total' => $quote->total,
        ]);

        $saleNumber = $this->sequenceService->generateNext(
            'VD_VENDA',
            'Sale',
            $sale->id
        );
        $sale->update(['sale_number' => $saleNumber]);

        foreach ($quote->items as $item) {
            // As medidas seguem com a venda: sem elas nao da para recalcular vidro.
            $measures = array_filter([
                'width_mm' => $item->width_mm !== null ? (float) $item->width_mm : null,
                'height_mm' => $item->height_mm !== null ? (float) $item->height_mm : null,
            ]);
            $metadata = [...($item->metadata ?? []), ...$measures];

            $sale->items()->create([
                'catalog_item_id' => $item->catalog_item_id,
                'item_name' => $item->item_name,
                'item_type' => $item->item_type,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
                'metadata' => $metadata !== [] ? $metadata : null,
            ]);
        }

        return $sale;
    }

    /**
     * Os totais usam os mesmos criadores do orcamento (Factory Method):
     * vidro por m2, perfil por barra inteira, demais por unidade ou pacote.
     *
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

                $unitPrice = (float) ($payload['unit_price'] ?? ($catalogItem?->price ?? 0));
                $priced = $this->creatorResolver->forProduct($catalogItem)->montarItem($catalogItem, $payload, $unitPrice);

                $sale->items()->create([
                    'catalog_item_id' => $catalogItem?->id,
                    'item_name' => (string) ($payload['item_name'] ?? $catalogItem?->name ?? ''),
                    'item_type' => (string) ($payload['item_type'] ?? $catalogItem?->item_type ?? 'produto'),
                    'quantity' => $priced->quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => $priced->line_total,
                    'metadata' => $priced->metadata,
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
     * Trava e rele a venda, para que duas requisicoes nao alterem ou confirmem a mesma.
     */
    public function lockEditable(Sale $sale): Sale
    {
        $locked = Sale::query()->whereKey($sale->getKey())->lockForUpdate()->firstOrFail();
        $this->assertEditable($locked);

        return $locked;
    }

    public function assertEditable(Sale $sale): void
    {
        if ($sale->status === 'confirmada') {
            throw new DomainException('Venda concluida nao pode ser alterada.');
        }

        if ($sale->status === 'cancelada') {
            throw new DomainException('Venda cancelada nao pode ser alterada.');
        }
    }
}
