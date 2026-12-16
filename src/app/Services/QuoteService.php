<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\Quote;
use App\Services\QuoteItems\QuoteItemCreatorResolver;
use Illuminate\Support\Facades\DB;

class QuoteService
{
    public function __construct(
        private readonly SequenceService $sequenceService,
        private readonly QuoteItemCreatorResolver $creatorResolver,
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
                'status' => 'aberto',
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

    public function expireOverdueQuotes(): int
    {
        return Quote::query()
            ->whereIn('status', ['aberto', 'aprovado'])
            ->whereNotNull('valid_until')
            ->whereDate('valid_until', '<', now()->toDateString())
            ->update(['status' => 'expirado']);
    }

    /**
     * Substitui os itens do orcamento. Cada item e montado pelo criador
     * correspondente a unidade de venda do produto (Factory Method), e a
     * alteracao so acontece se a situacao atual do orcamento permitir (State).
     *
     * O preco ja combinado e mantido; $refreshPrices passa os itens para o preco atual do catalogo.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function replaceItems(Quote $quote, array $items, bool $refreshPrices = false): Quote
    {
        return DB::transaction(function () use ($quote, $items, $refreshPrices) {
            $quote = $this->lock($quote);
            $quote->state()->assertCanEdit($quote);

            $agreedPrices = $refreshPrices ? [] : $this->agreedPrices($quote);

            $quote->items()->delete();

            foreach ($items as $payload) {
                $catalogItem = null;
                if (!empty($payload['catalog_item_id'])) {
                    $catalogItem = CatalogItem::query()->findOrFail($payload['catalog_item_id']);
                }

                $item = $this->creatorResolver
                    ->forProduct($catalogItem)
                    ->montarItem(
                        $catalogItem,
                        $payload,
                        $catalogItem !== null ? $this->nextAgreedPrice($agreedPrices, $catalogItem->id) : null,
                    );

                $quote->items()->save($item);
            }

            return $this->recalculate($quote->fresh());
        });
    }

    /**
     * Cria um orcamento aberto e o leva a situacao pedida, se houver.
     *
     * @param array<string, mixed> $attributes
     * @param array<int, array<string, mixed>>|null $items
     */
    public function createWithItems(array $attributes, ?array $items, ?int $userId): Quote
    {
        return DB::transaction(function () use ($attributes, $items, $userId): Quote {
            $targetStatus = $attributes['status'] ?? null;
            unset($attributes['status']);

            // create() tambem gera o numero sequencial.
            $quote = $this->create($attributes, $userId);

            $quote = $items !== null && $items !== []
                ? $this->replaceItems($quote, $items)
                : $this->recalculate($quote);

            if (is_string($targetStatus) && $targetStatus !== '') {
                $quote->transitionTo($targetStatus);
            }

            return $quote->fresh(['items', 'designSketches', 'pieceDesigns', 'client']);
        });
    }

    /**
     * Atualiza dados e itens do orcamento e, por ultimo, aplica a mudanca de situacao.
     * Orcamentos convertidos, cancelados ou expirados nao aceitam alteracoes.
     *
     * @param array<string, mixed> $data
     * @param array<int, array<string, mixed>>|null $items
     */
    public function update(Quote $quote, array $data, ?array $items = null, bool $refreshPrices = false): Quote
    {
        return DB::transaction(function () use ($quote, $data, $items, $refreshPrices): Quote {
            $quote = $this->lock($quote);
            $quote->state()->assertCanEdit($quote);

            $targetStatus = $data['status'] ?? null;
            unset($data['status']);

            $quote->update($data);

            $quote = $items !== null && $items !== []
                ? $this->replaceItems($quote, $items, $refreshPrices)
                : $this->recalculate($quote->fresh());

            if (is_string($targetStatus) && $targetStatus !== '') {
                $quote->transitionTo($targetStatus);
            }

            return $quote->fresh(['items', 'designSketches', 'pieceDesigns', 'client']);
        });
    }

    public function delete(Quote $quote): void
    {
        DB::transaction(function () use ($quote): void {
            $quote = $this->lock($quote);
            $quote->state()->assertCanDelete($quote);
            $quote->delete();
        });
    }

    /**
     * Valida se o orcamento pode ser convertido e o marca como convertido (usado pela SaleFacade).
     */
    public function assertCanConvert(Quote $quote): void
    {
        $quote->state()->assertCanConvert($quote);
    }

    public function markAsConverted(Quote $quote): void
    {
        $quote->state()->convert($quote);
    }

    /**
     * Devolve o orcamento para aprovado quando a venda que ele gerou e cancelada (usado pela SaleFacade).
     */
    public function releaseFromSale(Quote $quote): void
    {
        $quote->state()->releaseFromSale($quote);
    }

    /**
     * Trava e rele o orcamento: as regras do estado precisam valer para a situacao atual do banco.
     */
    private function lock(Quote $quote): Quote
    {
        return Quote::query()->whereKey($quote->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Precos ja combinados, por produto, na ordem das linhas.
     *
     * @return array<int, array<int, float>>
     */
    private function agreedPrices(Quote $quote): array
    {
        $prices = [];
        foreach ($quote->items()->whereNotNull('catalog_item_id')->orderBy('id')->get() as $item) {
            $prices[$item->catalog_item_id][] = (float) $item->unit_price;
        }

        return $prices;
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
