<?php

namespace Tests\Feature;

use App\Models\CashEntry;
use App\Models\CatalogItem;
use App\Models\Payable;
use App\Models\Quote;
use App\Models\Receivable;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Services\OperationsBackupService;
use App\Services\PurchaseOrderService;
use App\Services\QuoteService;
use App\Services\ReceivableService;
use App\Services\SaleFacade;
use App\Services\SaleService;
use App\Services\SequenceService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MoneyAndStockSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_stale_copy_cannot_settle_the_same_balance_twice(): void
    {
        $receivable = Receivable::query()->create(['status' => 'aberto', 'amount_total' => 100, 'amount_paid' => 0, 'balance' => 100]);
        $first = Receivable::query()->findOrFail($receivable->id);
        $second = Receivable::query()->findOrFail($receivable->id);
        $service = app(ReceivableService::class);

        $service->settle($first, 100, null);
        $this->assertDomainError(fn () => $service->settle($second, 100, null));

        $this->assertEquals(100.0, (float) CashEntry::query()->sum('amount'));
    }

    public function test_stale_copy_cannot_confirm_the_same_sale_twice(): void
    {
        $item = $this->item();
        $service = app(SaleFacade::class);
        $sale = app(SaleService::class)->create([], [['catalog_item_id' => $item->id, 'quantity' => 2, 'unit_price' => 100]], null);
        $stale = Sale::query()->findOrFail($sale->id);

        $service->confirmarVenda($sale, null);
        $this->assertDomainError(fn () => $service->confirmarVenda($stale, null));

        $this->assertEquals(8.0, (float) $item->fresh()->stock);
    }

    public function test_editing_notes_keeps_agreed_price(): void
    {
        $item = $this->item();
        $quote = $this->quote($item, ['status' => 'aprovado']);
        $item->update(['price' => 150]);

        $this->actingAs($this->user('vendedor'))->put(route('quotes.update', $quote), $this->quoteForm($item, ['status' => 'aprovado', 'notes' => 'Nova obs']))
            ->assertSessionHasNoErrors();
        $this->assertEquals(200.0, (float) $quote->fresh()->total);

        $this->put(route('quotes.update', $quote), $this->quoteForm($item, ['status' => 'aprovado', 'refresh_prices' => 1]));
        $this->assertEquals(300.0, (float) $quote->fresh()->total);
    }

    public function test_only_open_and_valid_quotes_can_be_converted(): void
    {
        $service = app(SaleFacade::class);

        foreach (['cancelado', 'expirado'] as $status) {
            $quote = $this->quote($this->item());
            $quote->update(['status' => $status]);
            $this->assertDomainError(fn () => $service->converterOrcamentoEmVenda($quote, null));
        }

        $pastDue = $this->quote($this->item(), ['valid_until' => today()->subDay()]);
        $this->assertDomainError(fn () => $service->converterOrcamentoEmVenda($pastDue, null));

        $lastDay = $this->quote($this->item(), ['valid_until' => today()]);
        $this->assertSame('pendente', $service->converterOrcamentoEmVenda($lastDay, null)->status);
    }

    public function test_converted_quote_is_locked(): void
    {
        $item = $this->item();
        $quote = $this->quote($item);
        app(SaleFacade::class)->converterOrcamentoEmVenda($quote, null);

        $this->actingAs($this->user('vendedor'))->put(route('quotes.update', $quote), $this->quoteForm($item))->assertSessionHasErrors('quote');
        $this->delete(route('quotes.destroy', $quote))->assertSessionHasErrors('quote');
        $this->putJson("/api/orcamentos/{$quote->id}/itens", ['items' => [['catalog_item_id' => $item->id, 'quantity' => 9]]])->assertStatus(422);
        $this->get(route('quotes.edit', $quote))->assertRedirect(route('quotes.index'));

        $this->assertSame('convertido', $quote->fresh()->status);
        $this->assertEquals(200.0, (float) $quote->fresh()->total);
    }

    public function test_expired_and_canceled_quotes_are_final_but_can_be_duplicated_at_current_price(): void
    {
        $item = $this->item();
        $this->actingAs($this->user('vendedor'));

        foreach (['expirado', 'cancelado'] as $status) {
            $quote = $this->quote($item);
            $quote->update(['status' => $status]);
            $item->update(['price' => 150]);

            $this->put(route('quotes.update', $quote), $this->quoteForm($item))->assertSessionHasErrors('quote');
            $this->get(route('quotes.edit', $quote))->assertRedirect(route('quotes.index'));
            $this->assertSame($status, $quote->fresh()->status);

            $this->post(route('quotes.duplicate', $quote))->assertSessionHasNoErrors();
            $copy = Quote::query()->latest('id')->firstOrFail();
            $this->assertSame('aberto', $copy->status);
            $this->assertEquals(300.0, (float) $copy->total);
            $item->update(['price' => 100]);
        }
    }

    public function test_past_due_quote_needs_new_date_to_be_approved(): void
    {
        $item = $this->item();
        $quote = $this->quote($item, ['valid_until' => today()->subDay()]);
        $this->actingAs($this->user('vendedor'));

        $this->put(route('quotes.update', $quote), $this->quoteForm($item, ['status' => 'aprovado', 'valid_until' => today()->subDay()->toDateString()]))->assertSessionHasErrors('quote');
        $this->assertSame('aberto', $quote->fresh()->status);

        $this->put(route('quotes.update', $quote), $this->quoteForm($item, ['status' => 'aprovado', 'valid_until' => today()->addWeek()->toDateString()]))->assertSessionHasNoErrors();
        $this->assertSame('aprovado', $quote->fresh()->status);
    }

    public function test_glass_keeps_area_price_when_sale_items_are_edited(): void
    {
        $glass = $this->item();
        $glass->update(['sale_unit' => 'm2', 'price' => 200]);
        $service = app(QuoteService::class);
        $quote = $service->replaceItems($service->create([], null), [['catalog_item_id' => $glass->id, 'quantity' => 2, 'width_mm' => 1000, 'height_mm' => 500]]);
        $sale = app(SaleFacade::class)->converterOrcamentoEmVenda($quote, null);
        $this->assertEquals(200.0, (float) $sale->total);

        $measures = $sale->items->firstOrFail()->metadata;
        $row = ['catalog_item_id' => $glass->id, 'quantity' => 3, 'unit_price' => 200];
        $this->actingAs($this->user('vendedor'));

        // 3 pecas x 0,5 m2 x R$ 200; antes a edicao cobrava 3 x R$ 200.
        $this->put(route('sales.updateItems', $sale), ['items' => [[...$row, 'width_mm' => $measures['width_mm'], 'height_mm' => $measures['height_mm']]]])->assertSessionHasNoErrors();
        $this->assertEquals(300.0, (float) $sale->fresh()->total);

        $this->put(route('sales.updateItems', $sale), ['items' => [$row]])->assertSessionHasErrors('sale');
        $this->post(route('sales.store'), ['items' => [$row]])->assertSessionHasErrors('sale');
        $this->assertSame(1, Sale::query()->count());
    }

    public function test_agreed_price_also_holds_for_glass(): void
    {
        $glass = $this->item();
        $glass->update(['sale_unit' => 'm2', 'price' => 200]);
        $row = ['catalog_item_id' => $glass->id, 'quantity' => 2, 'width_mm' => 1000, 'height_mm' => 500];
        $service = app(QuoteService::class);
        $quote = $service->replaceItems($service->create([], null), [$row]);

        $glass->update(['price' => 400]);

        $this->assertEquals(200.0, (float) $service->replaceItems($quote, [$row])->total);
        $this->assertEquals(400.0, (float) $service->replaceItems($quote, [$row], refreshPrices: true)->total);
    }

    public function test_duplicating_expired_quote_gets_a_future_date(): void
    {
        $quote = $this->quote($this->item(), ['valid_until' => today()->subDays(5)]);
        $this->actingAs($this->user('vendedor'))->post(route('quotes.duplicate', $quote));

        app(QuoteService::class)->expireOverdueQuotes();
        $this->assertSame('aberto', Quote::query()->latest('id')->firstOrFail()->status);
    }

    public function test_documents_created_on_web_and_api_get_numbers(): void
    {
        $item = $this->item();
        $this->actingAs($this->user('vendedor'));

        $this->post(route('quotes.store'), $this->quoteForm($item))->assertSessionHasNoErrors();
        $this->post(route('sales.store'), ['items' => [['catalog_item_id' => $item->id, 'quantity' => 1, 'unit_price' => 10], ['quantity' => '']]])->assertSessionHasNoErrors();
        $this->postJson('/api/vendas', [])->assertCreated();

        $this->assertNotNull(Quote::query()->sole()->quote_number);
        $numbers = Sale::query()->pluck('sale_number');
        $this->assertCount(2, $numbers->filter()->unique());
    }

    public function test_numbering_survives_manual_reset_and_year_change(): void
    {
        $sequences = app(SequenceService::class);
        $first = $sequences->generateNext('VD_VENDA');
        $second = $sequences->generateNext('VD_VENDA');
        $sequences->resetSequence('VD_VENDA');
        $third = $sequences->generateNext('VD_VENDA');
        $fourth = $sequences->generateNext('VD_VENDA');
        $this->assertCount(4, array_unique([$first, $second, $third, $fourth]));

        $sequences->getOrCreateSequence('ANUAL', 'Anual', 'A-', 'P%Y%06d', 'annual');
        $this->travelTo('2026-12-30');
        $sequences->generateNext('ANUAL');
        $this->travelTo('2027-01-02');
        $this->assertSame('A-2027000001', $sequences->generateNext('ANUAL'));
    }

    public function test_canceling_confirmed_sale_reverses_everything(): void
    {
        $item = $this->item();
        $quote = $this->quote($item);
        $sales = app(SaleFacade::class);
        $sale = $sales->converterOrcamentoEmVenda($quote, null);
        $sales->confirmarVenda($sale, null, ['installments' => 2, 'first_due_date' => today()->toDateString()]);
        app(ReceivableService::class)->settle(Receivable::query()->firstOrFail(), 100, null);

        $this->actingAs($this->user('vendedor'))->post(route('sales.cancel', $sale), ['reason' => 'x'])->assertForbidden();

        // Ja recebeu R$ 100: sem confirmar a devolucao, nada muda.
        $this->actingAs($this->user('admin'))->post(route('sales.cancel', $sale), ['reason' => 'Desistiu'])->assertSessionHasErrors('sale');
        $this->assertSame('confirmada', $sale->fresh()->status);
        $this->assertSame(0, Receivable::query()->where('status', 'cancelado')->count());

        $this->post(route('sales.cancel', $sale), ['reason' => 'Desistiu', 'refund_confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame('cancelada', $sale->fresh()->status);
        $this->assertSame('Desistiu', $sale->fresh()->cancellation_reason);
        $this->assertEquals(10.0, (float) $item->fresh()->stock);
        $this->assertSame(2, Receivable::query()->where('status', 'cancelado')->count());
        $this->assertEquals(0.0, (float) CashEntry::query()->where('type', 'entrada')->sum('amount') - (float) CashEntry::query()->where('type', 'saida')->sum('amount'));

        $this->assertSame('aprovado', $quote->fresh()->status);
        $this->assertDomainError(fn () => $sales->cancelarVenda($sale, null));
        $this->assertSame('pendente', $sales->converterOrcamentoEmVenda($quote->fresh(), null)->status);
    }

    public function test_canceling_partially_received_purchase_keeps_debt_for_received_goods(): void
    {
        $item = $this->item();
        $service = app(PurchaseOrderService::class);
        $order = $service->create([
            'supplier_id' => Supplier::factory()->create()->id,
            'items' => [['catalog_item_id' => $item->id, 'quantity' => 10, 'unit_cost' => 5]],
        ], null);

        $service->receiveItem($order, $order->items->first(), 4, null);
        $service->cancel($order->fresh());

        $this->assertEquals(20.0, (float) Payable::query()->where('purchase_order_id', $order->id)->sole()->amount_total);
    }

    public function test_backup_covers_every_business_table_and_can_be_downloaded(): void
    {
        $covered = array_keys(json_decode($this->backupContents(), true)['tables']);
        $infrastructure = ['api_tokens', 'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'password_reset_tokens', 'sessions'];
        $tables = array_column(\Illuminate\Support\Facades\Schema::getTables(), 'name');

        $this->assertSame([], array_values(array_diff($tables, $covered, $infrastructure)));

        $this->actingAs($this->user('vendedor'))->get(route('settings.backup.download'))->assertForbidden();
        $this->actingAs($this->user('admin'))->get(route('settings.backup.download'))->assertOk()->assertDownload();
    }

    private function backupContents(): string
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $path = app(OperationsBackupService::class)->createBackup('teste')['path'];

        return (string) \Illuminate\Support\Facades\Storage::disk('local')->get($path);
    }

    private function assertDomainError(callable $callback): void
    {
        try {
            $callback();
        } catch (DomainException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('A operacao deveria ter sido recusada.');
    }

    private function user(string $profile): User
    {
        return User::factory()->create(['profile' => $profile, 'active' => true]);
    }

    private function item(): CatalogItem
    {
        return CatalogItem::query()->create([
            'name' => 'Perfil '.uniqid(), 'item_type' => 'produto', 'price' => 100, 'stock' => 10, 'stock_minimum' => 1, 'is_active' => true,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function quote(CatalogItem $item, array $data = []): Quote
    {
        $service = app(QuoteService::class);

        return $service->replaceItems($service->create($data, null), [['catalog_item_id' => $item->id, 'quantity' => 2]]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function quoteForm(CatalogItem $item, array $data = []): array
    {
        return ['status' => 'aberto', 'items' => [['catalog_item_id' => $item->id, 'quantity' => 2]], ...$data];
    }
}
