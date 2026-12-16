<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Models\Sale;
use App\Services\FinancialReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Response;

class ReportController extends Controller
{
    public function __construct(private readonly FinancialReportService $financialReport)
    {
    }

    public function salesByPeriod(Request $request): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'item_type' => ['nullable', 'in:produto,acessorio'],
        ]);

        $salesQuery = Sale::query()
            ->confirmed()
            ->whereBetween('created_at', [$data['start_date'].' 00:00:00', $data['end_date'].' 23:59:59'])
            ->with(['client:id,name']);

        $this->applyCommonSaleFilters($salesQuery, $data);

        $sales = $salesQuery
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'period' => $data,
            'total_sales' => $sales->count(),
            'total_amount' => (float) $sales->sum('total'),
            'items' => $sales,
        ]);
    }

    public function bestSellingProducts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'item_type' => ['nullable', 'in:produto,acessorio'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($data['limit'] ?? 20);

        $query = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('catalog_items', 'catalog_items.id', '=', 'sale_items.catalog_item_id')
            ->where('sales.status', Sale::STATUS_CONFIRMED)
            ->selectRaw('sale_items.catalog_item_id')
            ->selectRaw('COALESCE(catalog_items.name, sale_items.item_name) as item_name')
            ->selectRaw('SUM(sale_items.quantity) as total_quantity')
            ->selectRaw('SUM(sale_items.line_total) as total_value')
            ->groupByRaw('sale_items.catalog_item_id, COALESCE(catalog_items.name, sale_items.item_name)')
            ->orderByDesc('total_quantity')
            ->limit($limit);

        if (!empty($data['start_date']) && !empty($data['end_date'])) {
            $query->whereBetween('sales.created_at', [$data['start_date'].' 00:00:00', $data['end_date'].' 23:59:59']);
        }

        if (!empty($data['client_id'])) {
            $query->where('sales.client_id', (int) $data['client_id']);
        }

        if (!empty($data['category_id'])) {
            $query->where('catalog_items.category_id', (int) $data['category_id']);
        }

        if (!empty($data['item_type'])) {
            $itemType = (string) $data['item_type'];
            $query->where(function ($nested) use ($itemType) {
                $nested
                    ->where('catalog_items.item_type', $itemType)
                    ->orWhere(function ($fallback) use ($itemType) {
                        $fallback
                            ->whereNull('catalog_items.id')
                            ->where('sale_items.item_type', $itemType);
                    });
            });
        }

        return response()->json($query->get());
    }

    public function lowStockProducts(Request $request): JsonResponse
    {
        $canViewFinancial = (bool) $request->user()?->canViewFinancial();
        $data = $request->validate([
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'item_type' => ['nullable', 'in:produto,acessorio'],
        ]);

        $items = CatalogItem::query()
            ->whereColumn('stock', '<=', 'stock_minimum')
            ->when(!empty($data['category_id']), fn ($query) => $query->where('category_id', (int) $data['category_id']))
            ->when(!empty($data['item_type']), fn ($query) => $query->where('item_type', (string) $data['item_type']))
            ->orderBy('name')
            ->get();

        if (!$canViewFinancial) {
            $items = $items->map(function (CatalogItem $item) {
                $payload = $item->toArray();
                if (array_key_exists('price', $payload)) {
                    $payload['price'] = null;
                }

                return $payload;
            })->values();
        }

        return response()->json([
            'can_view_financial' => $canViewFinancial,
            'filters' => [
                'category_id' => $data['category_id'] ?? null,
                'item_type' => $data['item_type'] ?? null,
            ],
            'count' => $items->count(),
            'items' => $items,
        ]);
    }

    public function revenue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'item_type' => ['nullable', 'in:produto,acessorio'],
        ]);

        $baseQuery = Sale::query()
            ->confirmed()
            ->whereBetween('created_at', [$data['start_date'].' 00:00:00', $data['end_date'].' 23:59:59']);

        $this->applyCommonSaleFilters($baseQuery, $data);

        $summary = (clone $baseQuery)
            ->selectRaw('COUNT(*) as sales_count')
            ->selectRaw('SUM(total) as gross_total')
            ->selectRaw('SUM(discount) as total_discount')
            ->first();

        $daily = (clone $baseQuery)
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw('SUM(total) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn ($item) => [
                'day' => $item->day,
                'total' => (float) $item->total,
            ])
            ->values();

        return response()->json([
            'period' => $data,
            'sales_count' => (int) ($summary?->sales_count ?? 0),
            'gross_total' => (float) ($summary?->gross_total ?? 0),
            'total_discount' => (float) ($summary?->total_discount ?? 0),
            'daily' => $daily,
        ]);
    }

    public function revenuePdf(Request $request): Response
    {
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'item_type' => ['nullable', 'in:produto,acessorio'],
        ]);

        $baseQuery = Sale::query()
            ->confirmed()
            ->whereBetween('created_at', [$data['start_date'].' 00:00:00', $data['end_date'].' 23:59:59']);

        $this->applyCommonSaleFilters($baseQuery, $data);

        $summary = (clone $baseQuery)
            ->selectRaw('COUNT(*) as sales_count')
            ->selectRaw('SUM(total) as gross_total')
            ->selectRaw('SUM(discount) as total_discount')
            ->first();

        $daily = (clone $baseQuery)
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw('SUM(total) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn ($item) => [
                'day' => $item->day,
                'total' => (float) $item->total,
            ])
            ->values();

        $pdf = Pdf::loadView('pdf.revenue-report', [
            'period' => $data,
            'sales_count' => (int) ($summary?->sales_count ?? 0),
            'gross_total' => (float) ($summary?->gross_total ?? 0),
            'total_discount' => (float) ($summary?->total_discount ?? 0),
            'daily' => $daily,
        ])->setPaper('a4');

        return $pdf->stream('faturamento-'.$data['start_date'].'-'.$data['end_date'].'.pdf');
    }

    private function applyCommonSaleFilters(Builder $query, array $data): void
    {
        if (!empty($data['client_id'])) {
            $query->where('client_id', (int) $data['client_id']);
        }

        if (!empty($data['category_id']) || !empty($data['item_type'])) {
            $categoryId = !empty($data['category_id']) ? (int) $data['category_id'] : null;
            $itemType = !empty($data['item_type']) ? (string) $data['item_type'] : null;

            $query->whereExists(function ($exists) use ($categoryId, $itemType) {
                $exists
                    ->selectRaw('1')
                    ->from('sale_items')
                    ->leftJoin('catalog_items', 'catalog_items.id', '=', 'sale_items.catalog_item_id')
                    ->whereColumn('sale_items.sale_id', 'sales.id')
                    ->when($categoryId !== null, fn ($q) => $q->where('catalog_items.category_id', $categoryId))
                    ->when($itemType !== null, function ($q) use ($itemType) {
                        $q->where(function ($nested) use ($itemType) {
                            $nested
                                ->where('catalog_items.item_type', $itemType)
                                ->orWhere(function ($fallback) use ($itemType) {
                                    $fallback
                                        ->whereNull('catalog_items.id')
                                        ->where('sale_items.item_type', $itemType);
                                });
                        });
                    });
            });
        }
    }

    public function dre(Request $request): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ]);

        $result = $this->financialReport->result(
            Carbon::parse($data['start_date'])->startOfDay(),
            Carbon::parse($data['end_date'])->endOfDay(),
        );

        return response()->json([
            'period' => $data,
            'revenue' => [
                'gross' => $result['gross'],
                'discount' => $result['discount'],
                'net' => $result['net'],
            ],
            'costs' => [
                'cogs_estimated' => $result['cogs'],
                'cost_coverage_pct' => $result['cost_coverage_pct'],
                'gross_profit' => $result['gross_profit'],
                'gross_margin_pct' => $result['gross_margin_pct'],
            ],
            'expenses' => [
                'operating' => $result['operating_expenses'],
                'operating_profit' => $result['operating_profit'],
                'operating_margin_pct' => $result['operating_margin_pct'],
            ],
            'profit' => [
                'net' => $result['operating_profit'],
                'net_margin_pct' => $result['operating_margin_pct'],
            ],
            'warning' => $result['net'] > 0 && $result['cost_coverage_pct'] < 100
                ? 'Parte dos itens vendidos nao tem custo de compra registrado; o lucro real e menor que o mostrado.'
                : null,
        ]);
    }

    public function marginByCategory(Request $request): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ]);

        return response()->json($this->financialReport->marginByCategory(
            Carbon::parse($data['start_date'])->startOfDay(),
            Carbon::parse($data['end_date'])->endOfDay(),
        ));
    }

    public function profitByPeriod(Request $request): JsonResponse
    {
        $data = $request->validate([
            'months_back' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $months = [];
        for ($offset = (int) ($data['months_back'] ?? 12); $offset >= 0; $offset--) {
            $month = now()->startOfMonth()->subMonths($offset);
            $result = $this->financialReport->result($month->copy()->startOfMonth(), $month->copy()->endOfMonth());

            if ($result['sales_count'] === 0 && $result['operating_expenses'] <= 0) {
                continue;
            }

            $months[] = [
                'month' => $month->format('Y-m'),
                'sales_count' => $result['sales_count'],
                'revenue' => [
                    'gross' => $result['gross'],
                    'discount' => $result['discount'],
                    'net' => $result['net'],
                ],
                'profit' => [
                    'estimated_cogs' => $result['cogs'],
                    'cost_coverage_pct' => $result['cost_coverage_pct'],
                    'gross_profit' => $result['gross_profit'],
                    'operating_expenses' => $result['operating_expenses'],
                    'operating_profit' => $result['operating_profit'],
                    'margin_pct' => $result['operating_margin_pct'],
                ],
            ];
        }

        return response()->json($months);
    }
}
