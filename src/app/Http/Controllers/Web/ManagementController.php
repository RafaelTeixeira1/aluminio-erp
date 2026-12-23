<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Sale;
use App\Models\User;
use App\Support\PasswordRules;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ManagementController extends Controller
{
    public function dashboard(): View
    {
        $canViewFinancial = (bool) request()->user()?->canViewFinancial();

        $todayStart = Carbon::today();
        $monthStart = Carbon::now()->startOfMonth();
        $weekStart = Carbon::now()->subDays(6)->startOfDay();

        $salesTodayCount = (int) Sale::query()->notCanceled()->whereDate('created_at', $todayStart)->count();

        $revenueToday = $canViewFinancial
            ? (float) (Sale::query()->confirmed()->whereDate('confirmed_at', $todayStart)->sum('total') ?? 0)
            : 0.0;

        // Contagens da mesma tabela saem em uma consulta so.
        $quoteCounts = DB::table('quotes')
            ->whereNull('deleted_at')
            ->selectRaw("SUM(CASE WHEN status = 'aberto' THEN 1 ELSE 0 END) as open_count")
            ->selectRaw(
                "SUM(CASE WHEN status IN ('aberto', 'aprovado') AND valid_until < ? THEN 1 ELSE 0 END) as overdue_count",
                [$todayStart->toDateString()],
            )
            ->first();

        $stockCounts = CatalogItem::query()
            ->toBase()
            ->where('is_active', true)
            ->selectRaw('SUM(CASE WHEN stock <= stock_minimum THEN 1 ELSE 0 END) as critical_count')
            ->selectRaw('SUM(CASE WHEN stock <= 0 THEN 1 ELSE 0 END) as out_count')
            ->first();

        // Purchase Orders KPIs
        $pendingPurchaseOrders = (int) DB::table('purchase_orders')->whereIn('status', ['aberto', 'parcial'])->count();

        // Financial KPIs
        $overduePayables = 0;
        $totalOverduePayables = 0.0;
        $overdueReceivables = 0;
        $totalOverdueReceivables = 0.0;

        if ($canViewFinancial) {
            [$overduePayables, $totalOverduePayables] = $this->overdueSummary('payables', $todayStart);
            [$overdueReceivables, $totalOverdueReceivables] = $this->overdueSummary('receivables', $todayStart);
        }

        // Sales trend
        $weeklySales = DB::table('sales')
            ->selectRaw('DATE(created_at) as day, COUNT(*) as qty, SUM(total) as total')
            ->where('status', '!=', Sale::STATUS_CANCELED)
            ->where('created_at', '>=', $weekStart)
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        $topProductsMonth = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('catalog_items', 'catalog_items.id', '=', 'sale_items.catalog_item_id')
            ->selectRaw('COALESCE(catalog_items.name, sale_items.item_name) as item_name')
            ->selectRaw('SUM(sale_items.quantity) as qty')
            ->where('sales.status', '!=', Sale::STATUS_CANCELED)
            ->where('sales.created_at', '>=', $monthStart)
            ->groupBy('catalog_items.name', 'sale_items.item_name')
            ->orderByDesc('qty')
            ->limit(3)
            ->get();

        $recentSales = DB::table('sales')
            ->leftJoin('clients', 'clients.id', '=', 'sales.client_id')
            ->select('sales.id', 'sales.sale_number', 'sales.total', 'sales.status', 'sales.created_at', 'clients.name as client_name')
            ->orderByDesc('sales.created_at')
            ->limit(5)
            ->get();

        return view('dashboard.index', [
            'metrics' => [
                'sales_today' => $salesTodayCount,
                'revenue_today' => $revenueToday,
                'open_quotes' => (int) $quoteCounts->open_count,
                'overdue_quotes' => (int) $quoteCounts->overdue_count,
                'critical_stock' => (int) $stockCounts->critical_count,
                'out_of_stock' => (int) $stockCounts->out_count,
                'pending_purchases' => $pendingPurchaseOrders,
                'overdue_payables' => $overduePayables,
                'total_overdue_payables' => $totalOverduePayables,
                'overdue_receivables' => $overdueReceivables,
                'total_overdue_receivables' => $totalOverdueReceivables,
            ],
            'weekly_sales' => $weeklySales,
            'top_products' => $topProductsMonth,
            'recent_sales' => $recentSales,
            'can_view_financial' => $canViewFinancial,
        ]);
    }

    /**
     * @return array{0: int, 1: float} quantidade e saldo vencidos
     */
    private function overdueSummary(string $table, Carbon $today): array
    {
        $row = DB::table($table)
            ->whereIn('status', ['aberto', 'parcial'])
            ->whereDate('due_date', '<', $today)
            ->selectRaw('COUNT(*) as overdue_count, COALESCE(SUM(balance), 0) as overdue_balance')
            ->first();

        return [(int) $row->overdue_count, (float) $row->overdue_balance];
    }

    public function reports(Request $request): View
    {
        return view('reports.index', $this->buildReportsData($request));
    }

    public function exportReportsPdf(Request $request): Response
    {
        $data = $this->buildReportsData($request);
        $pdf = Pdf::loadView('pdf.reports-overview', $data)->setPaper('a4');

        return $pdf->stream('relatorios-'.now()->format('Ymd-His').'.pdf');
    }

    public function profile(Request $request): View
    {
        return view('profile.edit', ['user' => $request->user()]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user === null) {
            return redirect()->route('login');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'current_password' => ['nullable', 'string'],
            'new_password' => ['nullable', ...PasswordRules::forNewPassword(), 'confirmed'],
        ]);

        // Trocar e-mail ou senha exige a senha atual: quem pega uma sessão aberta não assume a conta.
        $changesLogin = $validated['email'] !== $user->email || !empty($validated['new_password']);
        if ($changesLogin && !Hash::check((string) ($validated['current_password'] ?? ''), (string) $user->password)) {
            return back()->withErrors(['current_password' => 'Informe a senha atual para alterar e-mail ou senha.'])->withInput();
        }

        $user->name = $validated['name'];
        $user->email = $validated['email'];

        if (!empty($validated['new_password'])) {
            $user->password = $validated['new_password'];
        }

        $user->save();

        return redirect()->route('profile.edit')->with('success', 'Perfil atualizado com sucesso!');
    }

    public function users(): View
    {
        $users = User::query()->orderBy('name')->get();

        $staleSince = Carbon::now()->subDays(30);

        $summary = [
            'total' => (int) $users->count(),
            'active' => (int) $users->where('active', true)->count(),
            'inactive' => (int) $users->where('active', false)->count(),
            'stale' => (int) $users->filter(fn (User $item) => $item->updated_at !== null && $item->updated_at->lt($staleSince))->count(),
        ];

        return view('users.index', [
            'users' => $users,
            'summary' => $summary,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReportsData(Request $request): array
    {
        $canViewFinancial = (bool) $request->user()?->canViewFinancial();

        $filters = [
            'period' => (string) $request->query('period', '30d'),
            'date_from' => $request->query('date_from'),
            'date_to' => $request->query('date_to'),
            'status' => (string) $request->query('status', ''),
            'category_id' => is_numeric($request->query('category_id')) ? (int) $request->query('category_id') : null,
        ];

        [$startDate, $endDate] = $this->resolvePeriodRange($filters['period'], $filters['date_from'], $filters['date_to']);

        $salesQuery = Sale::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->when(
                in_array($filters['status'], ['pendente', 'confirmada'], true),
                fn ($query) => $query->where('status', $filters['status']),
                fn ($query) => $query->notCanceled(),
            )
            ->when(is_int($filters['category_id']), function ($query) use ($filters) {
                $query->whereHas('items.catalogItem', fn ($itemQuery) => $itemQuery->where('category_id', $filters['category_id']));
            });

        $salesCount = (int) (clone $salesQuery)->count();
        // Sem filtro de status, faturamento e so o que foi confirmado.
        $revenue = (float) (clone $salesQuery)
            ->when($filters['status'] !== 'pendente', fn ($query) => $query->confirmed())
            ->sum('total');

        $quoteCount = (int) DB::table('quotes')->whereBetween('created_at', [$startDate, $endDate])->count();

        $convertedQuoteCount = (clone $salesQuery)->whereNotNull('quote_id')->count();

        $conversionRate = $quoteCount > 0
            ? (int) round(($convertedQuoteCount / $quoteCount) * 100)
            : 0;

        $lowStockCount = (int) CatalogItem::query()->whereColumn('stock', '<=', 'stock_minimum')->count();

        $activeProducts = (int) CatalogItem::query()->where('is_active', true)->count();

        $outOfStockCount = (int) CatalogItem::query()->where('stock', '<=', 0)->count();

        $categoriesCount = (int) Category::query()->where('active', true)->count();

        $topProducts = $canViewFinancial
            ? $this->topProducts($startDate, $endDate, $filters['status'], $filters['category_id'])
            : $this->criticalStockProducts($filters['category_id']);

        $statusSummary = $canViewFinancial
            ? $this->statusSummary($startDate, $endDate, $filters['category_id'])
            : collect();

        $categories = Category::query()->where('active', true)->orderBy('name')->get();

        return [
            'metrics' => [
                'revenue' => $revenue,
                'sales_count' => $salesCount,
                'conversion_rate' => $conversionRate,
                'low_stock_count' => $lowStockCount,
                'active_products' => $activeProducts,
                'out_of_stock_count' => $outOfStockCount,
                'categories_count' => $categoriesCount,
            ],
            'top_products' => $topProducts,
            'status_summary' => $statusSummary,
            'categories' => $categories,
            'report_mode' => $canViewFinancial ? 'management' : 'operational',
            'can_view_financial' => $canViewFinancial,
            'filters' => $filters,
        ];
    }

    /**
     * @return array<int, Carbon>
     */
    private function resolvePeriodRange(string $period, mixed $dateFrom, mixed $dateTo): array
    {
        return match ($period) {
            'this_month' => [Carbon::now()->startOfMonth(), Carbon::now()->endOfDay()],
            'last_month' => [Carbon::now()->subMonthNoOverflow()->startOfMonth(), Carbon::now()->subMonthNoOverflow()->endOfMonth()],
            'this_year' => [Carbon::now()->startOfYear(), Carbon::now()->endOfDay()],
            'custom' => [
                is_string($dateFrom) && $dateFrom !== '' ? Carbon::parse($dateFrom)->startOfDay() : Carbon::now()->subDays(30)->startOfDay(),
                is_string($dateTo) && $dateTo !== '' ? Carbon::parse($dateTo)->endOfDay() : Carbon::now()->endOfDay(),
            ],
            default => [Carbon::now()->subDays(30)->startOfDay(), Carbon::now()->endOfDay()],
        };
    }

    private function topProducts(Carbon $startDate, Carbon $endDate, string $status = '', ?int $categoryId = null): Collection
    {
        return DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('catalog_items', 'catalog_items.id', '=', 'sale_items.catalog_item_id')
            ->selectRaw('COALESCE(catalog_items.name, sale_items.item_name) as item_name')
            ->selectRaw('SUM(sale_items.line_total) as total_value')
            ->whereBetween('sales.created_at', [$startDate, $endDate])
            ->when(
                in_array($status, ['pendente', 'confirmada'], true),
                fn ($query) => $query->where('sales.status', $status),
                fn ($query) => $query->where('sales.status', '!=', Sale::STATUS_CANCELED),
            )
            ->when(is_int($categoryId), fn ($query) => $query->where('catalog_items.category_id', $categoryId))
            ->groupBy('catalog_items.name', 'sale_items.item_name')
            ->orderByDesc('total_value')
            ->limit(5)
            ->get();
    }

    private function statusSummary(Carbon $startDate, Carbon $endDate, ?int $categoryId = null): Collection
    {
        return Sale::query()
            ->selectRaw('status, COUNT(*) as count, SUM(total) as total_value')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->when(is_int($categoryId), function ($query) use ($categoryId) {
                $query->whereHas('items.catalogItem', fn ($itemQuery) => $itemQuery->where('category_id', $categoryId));
            })
            ->groupBy('status')
            ->orderByDesc('total_value')
            ->get();
    }

    private function criticalStockProducts(?int $categoryId = null): Collection
    {
        return CatalogItem::query()
            ->select('catalog_items.id', 'catalog_items.name', 'catalog_items.stock', 'catalog_items.stock_minimum')
            ->when(is_int($categoryId), fn ($query) => $query->where('category_id', $categoryId))
            ->where('is_active', true)
            ->orderByRaw('(stock - stock_minimum) asc')
            ->orderBy('stock')
            ->limit(8)
            ->get();
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:categories,name',
            'description' => 'nullable|string',
            'active' => 'boolean',
        ]);

        Category::create($validated);

        return back()->with('success', 'Categoria criada com sucesso!');
    }

    public function updateCategory(Request $request, Category $categoria): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:categories,name,'.$categoria->id,
            'description' => 'nullable|string',
            'active' => 'boolean',
        ]);

        $categoria->update($validated);

        return back()->with('success', 'Categoria atualizada com sucesso!');
    }

    public function destroyCategory(Category $categoria): RedirectResponse
    {
        $categoria->delete();

        return back()->with('success', 'Categoria removida com sucesso!');
    }
}
