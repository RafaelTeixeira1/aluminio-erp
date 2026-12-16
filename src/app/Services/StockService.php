<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\StockMovement;
use DomainException;
use Illuminate\Support\Facades\DB;

class StockService
{
    public function entry(
        CatalogItem $item,
        float $quantity,
        ?int $userId,
        ?string $notes = null,
        ?string $originType = null,
        ?int $originId = null,
    ): StockMovement {
        return $this->applyDelta($item, abs($quantity), 'entrada', $userId, $notes, $originType, $originId);
    }

    public function manualOutput(
        CatalogItem $item,
        float $quantity,
        ?int $userId,
        ?string $notes = null,
    ): StockMovement {
        return $this->applyDelta($item, -abs($quantity), 'saida', $userId, $notes, 'manual', null);
    }

    public function outputForSale(
        CatalogItem $item,
        float $quantity,
        ?int $userId,
        int $saleId,
    ): StockMovement {
        return $this->applyDelta($item, -abs($quantity), 'saida', $userId, 'Baixa por venda', 'venda', $saleId);
    }

    public function reversalForCancelledSale(
        CatalogItem $item,
        float $quantity,
        ?int $userId,
        int $saleId,
    ): StockMovement {
        return $this->applyDelta($item, abs($quantity), 'entrada', $userId, 'Estorno por cancelamento de venda', 'venda_cancelada', $saleId);
    }

    public function adjust(
        CatalogItem $item,
        float $newStock,
        ?int $userId,
        ?string $notes = null,
    ): StockMovement {
        // O saldo precisa ser lido com a linha travada, senao o ajuste parte de um valor antigo.
        return DB::transaction(function () use ($item, $newStock, $userId, $notes): StockMovement {
            $locked = $this->lockItem($item);
            $delta = $newStock - (float) $locked->stock;

            return $this->applyDelta($item, $delta, 'ajuste', $userId, $notes, 'manual', null);
        });
    }

    private function applyDelta(
        CatalogItem $item,
        float $delta,
        string $movementType,
        ?int $userId,
        ?string $notes,
        ?string $originType,
        ?int $originId,
    ): StockMovement {
        return DB::transaction(function () use ($item, $delta, $movementType, $userId, $notes, $originType, $originId): StockMovement {
            $locked = $this->lockItem($item);

            $stockBefore = (float) $locked->stock;
            $stockAfter = round($stockBefore + $delta, 3);

            if ($stockAfter < 0) {
                throw new DomainException('Estoque insuficiente. Operacao cancelada.');
            }

            $locked->update(['stock' => $stockAfter]);
            $item->refresh();

            return StockMovement::create([
                'catalog_item_id' => $locked->id,
                'user_id' => $userId,
                'movement_type' => $movementType,
                'origin_type' => $originType,
                'origin_id' => $originId,
                'quantity' => abs($delta),
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'notes' => $notes,
                'created_at' => now(),
            ]);
        });
    }

    private function lockItem(CatalogItem $item): CatalogItem
    {
        return CatalogItem::withTrashed()->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
    }
}
