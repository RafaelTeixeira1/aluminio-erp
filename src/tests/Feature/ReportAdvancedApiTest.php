<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CatalogItem;
use App\Models\Payable;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PayableService;
use App\Services\PurchaseOrderService;
use App\Services\SaleFacade;
use App\Services\SaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportAdvancedApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_get_dre(): void
    {
        $admin = User::factory()->create(['profile' => 'admin', 'active' => true]);

        Sale::factory()->count(2)->create(['subtotal' => 1000.00, 'discount' => 100.00, 'total' => 900.00]);
        Sale::factory()->create(['subtotal' => 500.00, 'discount' => 0, 'total' => 500.00, 'status' => 'pendente']);
        Sale::factory()->create(['subtotal' => 700.00, 'discount' => 0, 'total' => 700.00, 'status' => 'cancelada']);

        $response = $this->actingAs($admin)
            ->getJson('/api/relatorios/dre?start_date='.now()->toDateString().'&end_date='.now()->toDateString());

        $response->assertOk();
        $this->assertEquals(2000.0, (float) $response->json('revenue.gross'));
        $this->assertEquals(200.0, (float) $response->json('revenue.discount'));
        $this->assertEquals(1800.0, (float) $response->json('revenue.net'));
    }

    public function test_dre_uses_real_purchase_cost_and_paid_expenses(): void
    {
        $admin = User::factory()->create(['profile' => 'admin', 'active' => true]);
        $item = CatalogItem::query()->create([
            'name' => 'Perfil', 'item_type' => 'produto', 'price' => 100, 'stock' => 0, 'stock_minimum' => 0, 'is_active' => true,
        ]);

        // 10 un a R$ 40 e 10 un a R$ 60: custo medio R$ 50.
        $purchases = app(PurchaseOrderService::class);
        $order = $purchases->create([
            'supplier_id' => Supplier::factory()->create()->id,
            'items' => [['catalog_item_id' => $item->id, 'quantity' => 20, 'unit_cost' => 40]],
        ], $admin->id);
        $purchases->receiveItem($order, $order->items->first(), 10, $admin->id, 40);
        $purchases->receiveItem($order->fresh(), $order->items->first(), 10, $admin->id, 60);

        $payable = Payable::query()->where('purchase_order_id', $order->id)->firstOrFail();
        $this->assertEquals(1000.0, (float) $payable->amount_total);

        $sales = app(SaleService::class);
        $sale = $sales->create([], [['catalog_item_id' => $item->id, 'quantity' => 10, 'unit_price' => 100]], $admin->id);
        app(SaleFacade::class)->confirmarVenda($sale, $admin->id);

        // Pagar o fornecedor nao pode contar de novo como despesa; o aluguel sim.
        $payables = app(PayableService::class);
        $payables->settle($payable, 1000, $admin->id);
        $rent = $payables->create(['vendor_name' => 'Imobiliaria', 'description' => 'Aluguel', 'category' => 'aluguel', 'amount_total' => 100], $admin->id);
        $payables->settle($rent, 100, $admin->id);

        $today = now()->toDateString();
        $response = $this->actingAs($admin)->getJson("/api/relatorios/dre?start_date={$today}&end_date={$today}")->assertOk();

        $this->assertEquals(1000.0, $response->json('revenue.net'));
        $this->assertEquals(500.0, $response->json('costs.cogs_estimated'));
        $this->assertEquals(100.0, $response->json('costs.cost_coverage_pct'));
        $this->assertEquals(100.0, $response->json('expenses.operating'));
        $this->assertEquals(400.0, $response->json('profit.net'));
        $this->assertNull($response->json('warning'));
    }

    public function test_dre_warns_when_items_have_no_purchase_cost(): void
    {
        $admin = User::factory()->create(['profile' => 'admin', 'active' => true]);
        Sale::factory()->create(['subtotal' => 1000.00, 'discount' => 0, 'total' => 1000.00]);

        $today = now()->toDateString();
        $response = $this->actingAs($admin)->getJson("/api/relatorios/dre?start_date={$today}&end_date={$today}")->assertOk();

        $this->assertEquals(0.0, $response->json('costs.cost_coverage_pct'));
        $this->assertNotNull($response->json('warning'));
    }

    public function test_admin_can_get_margin_by_category(): void
    {
        $admin = User::factory()->create(['profile' => 'admin', 'active' => true]);

        $category = Category::query()->create(['name' => 'Categoria Teste', 'active' => true]);
        $item = CatalogItem::query()->create([
            'name' => 'Item Teste',
            'category_id' => $category->id,
            'item_type' => 'produto',
            'price' => 100,
            'stock' => 10,
            'stock_minimum' => 1,
            'is_active' => true,
        ]);

        $sale = Sale::factory()->create(['total' => 1000.00, 'subtotal' => 1000.00, 'created_at' => now()]);
        SaleItem::factory()->create([
            'sale_id' => $sale->id,
            'catalog_item_id' => $item->id,
            'item_name' => $item->name,
            'item_type' => $item->item_type,
            'quantity' => 2,
            'unit_price' => 100,
            'line_total' => 200,
        ]);

        $response = $this->actingAs($admin)
            ->getJson('/api/relatorios/margem-por-categoria?start_date='.now()->toDateString().'&end_date='.now()->toDateString());

        $response->assertOk();
        $this->assertGreaterThan(0, count($response->json()));
    }

    public function test_admin_can_get_profit_by_period(): void
    {
        $admin = User::factory()->create(['profile' => 'admin', 'active' => true]);

        Sale::factory()->count(2)->create(['total' => 1000.00, 'discount' => 50.00, 'created_at' => now()]);

        $response = $this->actingAs($admin)
            ->getJson('/api/relatorios/lucro-por-periodo?months_back=3');

        $response->assertOk();
        $this->assertGreaterThan(0, count($response->json()));
    }

    public function test_profit_by_period_includes_all_metrics(): void
    {
        $admin = User::factory()->create(['profile' => 'admin', 'active' => true]);

        Sale::factory()->create(['total' => 1000.00, 'discount' => 100.00, 'created_at' => now()]);

        $response = $this->actingAs($admin)
            ->getJson('/api/relatorios/lucro-por-periodo?months_back=1');

        $response->assertOk();
        $data = $response->json();
        $this->assertArrayHasKey('month', $data[0]);
        $this->assertArrayHasKey('sales_count', $data[0]);
        $this->assertArrayHasKey('revenue', $data[0]);
        $this->assertArrayHasKey('profit', $data[0]);
    }

    public function test_non_admin_cannot_access_dre(): void
    {
        $vendedor = User::factory()->create(['profile' => 'vendedor', 'active' => true]);

        $this->actingAs($vendedor)
            ->getJson('/api/relatorios/dre?start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertForbidden();
    }

    public function test_non_admin_cannot_access_margin_by_category(): void
    {
        $vendedor = User::factory()->create(['profile' => 'vendedor', 'active' => true]);

        $this->actingAs($vendedor)
            ->getJson('/api/relatorios/margem-por-categoria?start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertForbidden();
    }

    public function test_non_admin_cannot_access_profit_by_period(): void
    {
        $vendedor = User::factory()->create(['profile' => 'vendedor', 'active' => true]);

        $this->actingAs($vendedor)
            ->getJson('/api/relatorios/lucro-por-periodo')
            ->assertForbidden();
    }
}
