<?php

namespace Tests\Feature;

use App\Models\CashEntry;
use App\Models\CatalogItem;
use App\Models\Receivable;
use App\Models\Sale;
use App\Models\User;
use App\Services\SaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SalePaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['profile' => 'vendedor', 'active' => true]));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function immediateMethods(): array
    {
        return ['dinheiro' => ['dinheiro'], 'pix' => ['pix'], 'debito' => ['cartao_debito']];
    }

    #[DataProvider('immediateMethods')]
    public function test_payment_received_on_the_spot_goes_straight_to_cash(string $method): void
    {
        $sale = $this->sale();

        $this->confirm($sale, ['payment_method' => $method, 'received_now' => 1])->assertSessionHasNoErrors();

        $receivable = Receivable::query()->sole();
        $this->assertSame('quitado', $receivable->status);
        $this->assertEquals(0.0, (float) $receivable->balance);
        $this->assertEquals(300.0, (float) CashEntry::query()->where('type', 'entrada')->sole()->amount);
        $this->assertSame($method, $sale->fresh()->payment_method->value);
    }

    public function test_pix_not_received_yet_stays_open(): void
    {
        $this->confirm($this->sale(), ['payment_method' => 'pix', 'first_due_date' => today()->addDays(2)->toDateString()]);

        $receivable = Receivable::query()->sole();
        $this->assertSame('aberto', $receivable->status);
        $this->assertSame(today()->addDays(2)->toDateString(), $receivable->due_date->toDateString());
        $this->assertSame(0, CashEntry::query()->count());
    }

    public function test_credit_card_creates_installments_without_touching_cash(): void
    {
        $sale = $this->sale();
        // "received_now" nao vale para credito: a operadora paga depois.
        $this->confirm($sale, ['payment_method' => 'cartao_credito', 'installments' => 3, 'first_due_date' => today()->addDays(30)->toDateString(), 'received_now' => 1]);

        $this->assertSame(3, Receivable::query()->where('status', 'aberto')->count());
        $this->assertEquals(300.0, (float) Receivable::query()->sum('amount_total'));
        $this->assertSame(0, CashEntry::query()->count());
        $this->assertSame('Cartão de crédito em 3x', $sale->fresh()->payment_label);
        $this->get(route('sales.index'))->assertSee('Cartão de crédito em 3x');
    }

    public function test_single_boleto_respects_due_date(): void
    {
        $this->confirm($this->sale(), ['payment_method' => 'boleto', 'first_due_date' => today()->addDays(15)->toDateString()]);

        $this->assertSame(today()->addDays(15)->toDateString(), Receivable::query()->sole()->due_date->toDateString());
    }

    public function test_invalid_choices_change_nothing(): void
    {
        $sale = $this->sale();

        $this->confirm($sale, [])->assertSessionHasErrors('payment_method');
        $this->confirm($sale, ['payment_method' => 'cheque'])->assertSessionHasErrors('payment_method');
        $this->confirm($sale, ['payment_method' => 'boleto'])->assertSessionHasErrors('first_due_date');
        $this->confirm($sale, ['payment_method' => 'pix', 'installments' => 2])->assertSessionHasErrors('installments');

        $this->assertSame('pendente', $sale->fresh()->status);
        $this->assertSame(0, Receivable::query()->count());
    }

    public function test_api_accepts_payment_method_and_still_works_without_it(): void
    {
        $this->postJson('/api/vendas/'.$this->sale()->id.'/confirmar', ['payment_method' => 'pix', 'received_now' => true])
            ->assertOk()->assertJsonPath('payment_method', 'pix');
        $this->postJson('/api/vendas/'.$this->sale()->id.'/confirmar')->assertOk()->assertJsonPath('payment_method', null);
    }

    public function test_pages_do_not_inspect_the_schema_nor_recalculate_alerts_on_every_click(): void
    {
        $this->get('/vendas')->assertOk();

        DB::enableQueryLog();
        $this->get('/vendas')->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');

        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'sqlite_master') || str_contains($sql, 'information_schema'))));
        $this->assertCount(1, array_filter($queries, fn (string $sql): bool => str_contains($sql, 'user_notifications')));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function confirm(Sale $sale, array $data): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('sales.confirm', $sale), $data);
    }

    private function sale(): Sale
    {
        $item = CatalogItem::query()->create([
            'name' => 'Perfil '.uniqid(), 'item_type' => 'produto', 'price' => 100, 'stock' => 10, 'stock_minimum' => 1, 'is_active' => true,
        ]);

        return app(SaleService::class)->create([], [['catalog_item_id' => $item->id, 'quantity' => 3, 'unit_price' => 100]], null);
    }
}
