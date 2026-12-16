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
        $service = app(SaleService::class);
        $sale = $service->create([], [['catalog_item_id' => $item->id, 'quantity' => 2, 'unit_price' => 100]], null);
        $stale = Sale::query()->findOrFail($sale->id);

        $service->confirmSale($sale, null);
        $this->assertDomainError(fn () => $service->confirmSale($stale, null));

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
        $service = app(SaleService::class);

        foreach (['cancelado', 'expirado'] as $status) {
            $quote = $this->quote($this->item());
            $quote->update(['status' => $status]);
            $this->assertDomainError(fn () => $service->createFromQuote($quote, null));
        }

        $pastDue = $this->quote($this->item(), ['valid_until' => today()->subDay()]);
        $this->assertDomainError(fn () => $service->createFromQuote($pastDue, null));

        $lastDay = $this->quote($this->item(), ['valid_until' => today()]);
        $this->assertSame('pendente', $service->createFromQuote($lastDay, null)->status);
    }

    public function test_converted_quote_is_locked(): void
    {
        $item = $this->item();
        $quote = $this->quote($item);
        app(SaleService::class)->createFromQuote($quote, null);

        $this->actingAs($this->user('vendedor'))->put(route('quotes.update', $quote), $this->quoteForm($item))->assertSessionHasErrors('quote');
        $this->delete(route('quotes.destroy', $quote))->assertSessionHasErrors('quote');
        $this->putJson("/api/orcamentos/{$quote->id}/itens", ['items' => [['catalog_item_id' => $item->id, 'quantity' => 9]]])->assertStatus(422);
        $this->get(route('quotes.edit', $quote))->assertRedirect(route('quotes.index'));

        $this->assertSame('convertido', $quote->fresh()->status);
        $this->assertEquals(200.0, (float) $quote->fresh()->total);
    }

    public function test_reopening_expired_quote_needs_new_date_and_uses_current_price(): void
    {
        $item = $this->item();
        $quote = $this->quote($item, ['valid_until' => today()->subDay()]);
        $quote->update(['status' => 'expirado']);
        $item->update(['price' => 150]);
        $this->actingAs($this->user('vendedor'));

        $this->put(route('quotes.update', $quote), $this->quoteForm($item, ['valid_until' => today()->subDay()->toDateString()]))->assertSessionHasErrors('quote');
        $this->put(route('quotes.update', $quote), $this->quoteForm($item, ['valid_until' => today()->addWeek()->toDateString()]))->assertSessionHasNoErrors();

        $this->assertSame('aberto', $quote->fresh()->status);
        $this->assertEquals(300.0, (float) $quote->fresh()->total);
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
        $sales = app(SaleService::class);
        $sale = $sales->createFromQuote($quote, null);
        $sales->confirmSale($sale, null, ['installments' => 2, 'first_due_date' => today()->toDateString()]);
        app(ReceivableService::class)->settle(Receivable::query()->firstOrFail(), 100, null);

        $this->actingAs($this->user('vendedor'))->post(route('sales.cancel', $sale), ['reason' => 'x'])->assertSessionHasErrors('sale');

        // Ja recebeu R$ 100: sem confirmar a devolucao, nada muda.
        $this->actingAs($this->user('admin'))->post(route('sales.cancel', $sale), ['reason' => 'Desistiu'])->assertSessionHasErrors('sale');
        $this->assertSame('confirmada', $sale->fresh()->status);
        $this->assertSame(0, Receivable::query()->where('status', 'cancelado')->count());

        $this->post(route('sales.cancel', $sale), ['reason' => 'Desistiu', 'refund_confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame('cancelada', $sale->fresh()->status);
        $this->assertSame('Desistiu', $sale->fresh()->cancel_reason);
        $this->assertEquals(10.0, (float) $item->fresh()->stock);
        $this->assertSame(2, Receivable::query()->where('status', 'cancelado')->count());
        $this->assertEquals(0.0, (float) CashEntry::query()->where('type', 'entrada')->sum('amount') - (float) CashEntry::query()->where('type', 'saida')->sum('amount'));

        $this->assertDomainError(fn () => $sales->cancel($sale, null));
        $this->assertSame('pendente', $sales->createFromQuote($quote->fresh(), null)->status);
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
