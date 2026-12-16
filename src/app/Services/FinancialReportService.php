<?php

namespace App\Services;

use App\Models\CashEntry;
use App\Models\Sale;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resultado calculado com dados do sistema: receita de vendas confirmadas,
 * custo medio das compras recebidas e despesas pagas no caixa.
 */
class FinancialReportService
{
    private const CONFIRMED_DATE = 'COALESCE(sales.confirmed_at, sales.created_at)';

    /**
     * @return array<string, mixed>
     */
    public function result(CarbonInterface $from, CarbonInterface $to): array
    {
        $sales = Sale::query()->confirmed()
            ->whereRaw(self::CONFIRMED_DATE.' BETWEEN ? AND ?', [$from, $to])
            ->selectRaw('COUNT(*) as sales_count, COALESCE(SUM(subtotal), 0) as gross, COALESCE(SUM(discount), 0) as discount, COALESCE(SUM(total), 0) as net')
            ->toBase()->first();

        $gross = round((float) $sales->gross, 2);
        $discount = round((float) $sales->discount, 2);
        $net = round((float) $sales->net, 2);

        $items = $this->itemsWithCost($from, $to);
        $cogs = round((float) $items->sum('cost'), 2);
        $itemsRevenue = (float) $items->sum('revenue');
        $coverage = $itemsRevenue > 0 ? round((float) $items->whereNotNull('average_cost')->sum('revenue') / $itemsRevenue * 100, 2) : 0.0;

        $expenses = $this->operatingExpenses($from, $to);
        $grossProfit = round($net - $cogs, 2);
        $operatingProfit = round($grossProfit - $expenses, 2);

        return [
            'sales_count' => (int) $sales->sales_count,
            'gross' => $gross,
            'discount' => $discount,
            'net' => $net,
            'cogs' => $cogs,
            'cost_coverage_pct' => $coverage,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $this->percentage($grossProfit, $net),
            'operating_expenses' => $expenses,
            'operating_profit' => $operatingProfit,
            'operating_margin_pct' => $this->percentage($operatingProfit, $net),
        ];
    }

    /**
     * Margem so sobre itens com custo conhecido, para nao mostrar lucro de 100% onde falta custo.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function marginByCategory(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return $this->itemsWithCost($from, $to)
            ->groupBy('category')
            ->map(function (Collection $rows, string $category): array {
                $known = $rows->whereNotNull('average_cost');
                $revenue = round((float) $rows->sum('revenue'), 2);
                $knownRevenue = (float) $known->sum('revenue');
                $cost = round((float) $known->sum('cost'), 2);
                $margin = round($knownRevenue - $cost, 2);

                return [
                    'category' => $category,
                    'item_count' => (int) $rows->sum('item_count'),
                    'total_quantity' => (float) $rows->sum('quantity'),
                    'total_revenue' => $revenue,
                    'estimated_cost' => $known->isEmpty() ? null : $cost,
                    'estimated_margin' => $known->isEmpty() ? null : $margin,
                    'margin_pct' => $known->isEmpty() ? null : $this->percentage($margin, $knownRevenue),
                    'cost_coverage_pct' => $this->percentage($knownRevenue, $revenue),
                ];
            })
            ->sortByDesc('total_revenue')
            ->values();
    }

    /**
     * @return array{revenue: float, cost: float, coverage_pct: float}
     */
    public function clientCost(int $clientId, CarbonInterface $from, CarbonInterface $to): array
    {
        $items = $this->itemsWithCost($from, $to, $clientId);
        $revenue = (float) $items->sum('revenue');

        return [
            'revenue' => round($revenue, 2),
            'cost' => round((float) $items->sum('cost'), 2),
            'coverage_pct' => $this->percentage((float) $items->whereNotNull('average_cost')->sum('revenue'), $revenue),
        ];
    }

    /**
     * @return Collection<int, object>
     */
    private function itemsWithCost(CarbonInterface $from, CarbonInterface $to, ?int $clientId = null): Collection
    {
        $averageCosts = DB::table('purchase_receipts')
            ->join('purchase_order_items', 'purchase_order_items.id', '=', 'purchase_receipts.purchase_order_item_id')
            ->whereNotNull('purchase_order_items.catalog_item_id')
            ->groupBy('purchase_order_items.catalog_item_id')
            ->selectRaw('purchase_order_items.catalog_item_id as item_id')
            ->selectRaw('SUM(purchase_receipts.quantity * purchase_receipts.unit_cost) / SUM(purchase_receipts.quantity) as average_cost')
            ->pluck('average_cost', 'item_id');

        return DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('catalog_items', 'catalog_items.id', '=', 'sale_items.catalog_item_id')
            ->leftJoin('categories', 'categories.id', '=', 'catalog_items.category_id')
            ->where('sales.status', Sale::STATUS_CONFIRMED)
            ->when($clientId !== null, fn ($query) => $query->where('sales.client_id', $clientId))
            ->whereRaw(self::CONFIRMED_DATE.' BETWEEN ? AND ?', [$from, $to])
            ->groupBy('sale_items.catalog_item_id', 'categories.name')
            ->selectRaw('sale_items.catalog_item_id, categories.name as category')
            ->selectRaw('COUNT(*) as item_count, SUM(sale_items.quantity) as quantity, SUM(sale_items.line_total) as revenue')
            ->get()
            ->map(function (object $row) use ($averageCosts): object {
                $average = $averageCosts[$row->catalog_item_id ?? 0] ?? null;

                $row->category ??= 'sem categoria';
                $row->average_cost = $average === null ? null : (float) $average;
                $row->cost = $average === null ? 0.0 : (float) $row->quantity * (float) $average;

                return $row;
            });
    }

    /**
     * Saidas do caixa, menos compra de mercadoria (ja esta no custo) e devolucao de venda cancelada.
     */
    private function operatingExpenses(CarbonInterface $from, CarbonInterface $to): float
    {
        return round((float) CashEntry::query()
            ->where('cash_entries.type', 'saida')
            ->whereBetween('cash_entries.occurred_at', [$from, $to])
            ->leftJoin('payables', function ($join): void {
                $join->on('payables.id', '=', 'cash_entries.origin_id')->where('cash_entries.origin_type', '=', 'payable');
            })
            ->whereRaw("COALESCE(payables.category, '') <> 'compra'")
            ->whereRaw("COALESCE(cash_entries.origin_type, '') <> 'venda_cancelada'")
            ->sum('cash_entries.amount'), 2);
    }

    private function percentage(float $part, float $total): float
    {
        return $total > 0 ? round($part / $total * 100, 2) : 0.0;
    }
}
