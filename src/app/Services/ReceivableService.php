<?php

namespace App\Services;

use App\Models\Receivable;
use App\Models\Sale;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReceivableService
{
    public function __construct(
        private readonly CashFlowService $cashFlowService,
        private readonly AuditLogService $auditLogService,
    )
    {
    }

    public function createFromSale(Sale $sale, ?int $userId, ?Carbon $dueDate = null): Receivable
    {
        $existing = Receivable::query()
            ->where('sale_id', $sale->id)
            ->orderBy('installment_number')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $total = (float) $sale->total;

        $receivable = Receivable::query()->create([
            'sale_id' => $sale->id,
            'installment_number' => 1,
            'installment_count' => 1,
            'client_id' => $sale->client_id,
            'created_by_user_id' => $userId,
            'settled_by_user_id' => null,
            'status' => 'aberto',
            'amount_total' => $total,
            'amount_paid' => 0,
            'balance' => $total,
            'due_date' => ($dueDate ?? now())->toDateString(),
            'settled_at' => null,
            'notes' => 'Gerado automaticamente na confirmacao da venda '.$sale->display_number,
        ]);

        $this->auditLogService->record(
            action: 'receivable.created_from_sale',
            userId: $userId,
            entityType: Receivable::class,
            entityId: $receivable->id,
            payload: [
                'sale_id' => $sale->id,
                'amount_total' => (float) $receivable->amount_total,
            ],
        );

        return $receivable;
    }

    public function settle(Receivable $receivable, float $amount, ?int $userId, ?Carbon $paidAt = null, ?string $notes = null): Receivable
    {
        $amount = round($amount, 2);

        return DB::transaction(function () use ($receivable, $amount, $userId, $paidAt, $notes): Receivable {
            // Trava e rele o titulo: duas baixas simultaneas nao podem usar o mesmo saldo.
            $receivable = Receivable::query()->whereKey($receivable->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($receivable->status, ['quitado', 'cancelado'], true)) {
                throw new DomainException('Titulo nao pode receber baixa nesse status.');
            }

            if ($amount <= 0) {
                throw new DomainException('Valor da baixa deve ser maior que zero.');
            }

            $currentBalance = (float) $receivable->balance;
            if ($amount > $currentBalance) {
                throw new DomainException('Valor da baixa maior que o saldo em aberto.');
            }

            $newPaid = round((float) $receivable->amount_paid + $amount, 2);
            $newBalance = max(0, round((float) $receivable->amount_total - $newPaid, 2));
            $fullySettled = $newBalance <= 0;

            $effectivePaidAt = $paidAt ?? now();

            $receivable->update([
                'amount_paid' => $newPaid,
                'balance' => $newBalance,
                'status' => $fullySettled ? 'quitado' : 'parcial',
                'settled_by_user_id' => $userId,
                'settled_at' => $fullySettled ? $effectivePaidAt : null,
                'notes' => $notes !== null && trim($notes) !== '' ? $notes : $receivable->notes,
            ]);

            $this->cashFlowService->registerEntry(
                type: 'entrada',
                amount: $amount,
                description: 'Baixa conta a receber #'.$receivable->id,
                originType: 'receivable',
                originId: $receivable->id,
                userId: $userId,
                occurredAt: $effectivePaidAt,
                notes: $notes,
            );

            $this->auditLogService->record(
                action: 'receivable.settled',
                userId: $userId,
                entityType: Receivable::class,
                entityId: $receivable->id,
                payload: [
                    'amount' => $amount,
                    'amount_paid' => $newPaid,
                    'balance' => $newBalance,
                    'status' => $fullySettled ? 'quitado' : 'parcial',
                ],
            );

            return $receivable->fresh(['client', 'sale', 'settledBy']);
        });
    }

    /**
     * @return Collection<int, Receivable>
     */
    public function splitIntoInstallments(
        Receivable $receivable,
        int $installments,
        Carbon $firstDueDate,
        int $intervalDays,
        ?int $userId,
    ): Collection {
        if ($installments < 2) {
            throw new DomainException('Informe ao menos 2 parcelas.');
        }

        if ($intervalDays < 1) {
            throw new DomainException('Intervalo de parcelas deve ser maior que zero.');
        }

        return DB::transaction(function () use ($receivable, $installments, $firstDueDate, $intervalDays, $userId) {
            $receivable = Receivable::query()->whereKey($receivable->getKey())->lockForUpdate()->first();
            if ($receivable === null) {
                throw new DomainException('Titulo ja esta parcelado.');
            }

            if ((float) $receivable->amount_paid > 0 || (float) $receivable->balance < (float) $receivable->amount_total) {
                throw new DomainException('Nao e possivel parcelar titulo com baixa parcial.');
            }

            if (!in_array($receivable->status, ['aberto'], true)) {
                throw new DomainException('Apenas titulos em aberto podem ser parcelados.');
            }

            if ((int) $receivable->installment_count > 1) {
                throw new DomainException('Titulo ja esta parcelado.');
            }

            $totalCents = (int) round(((float) $receivable->amount_total) * 100);
            $baseCents = intdiv($totalCents, $installments);
            $remainder = $totalCents % $installments;

            $now = now();
            $payloads = [];
            for ($i = 1; $i <= $installments; $i++) {
                $installmentCents = $baseCents + ($i <= $remainder ? 1 : 0);
                $amount = $installmentCents / 100;

                $payloads[] = [
                    'sale_id' => $receivable->sale_id,
                    'installment_number' => $i,
                    'installment_count' => $installments,
                    'client_id' => $receivable->client_id,
                    'created_by_user_id' => $userId,
                    'settled_by_user_id' => null,
                    'status' => 'aberto',
                    'amount_total' => $amount,
                    'amount_paid' => 0,
                    'balance' => $amount,
                    'due_date' => $firstDueDate->copy()->addDays(($i - 1) * $intervalDays)->toDateString(),
                    'settled_at' => null,
                    'notes' => $receivable->notes,
                    // insert() em lote nao preenche os timestamps.
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $receivable->delete();

            Receivable::query()->insert($payloads);

            $this->auditLogService->record(
                action: 'receivable.split_installments',
                userId: $userId,
                entityType: Receivable::class,
                entityId: $receivable->id,
                payload: [
                    'installments' => $installments,
                    'interval_days' => $intervalDays,
                    'first_due_date' => $firstDueDate->toDateString(),
                ],
            );

            return Receivable::query()
                ->where('sale_id', $receivable->sale_id)
                ->orderBy('installment_number')
                ->get();
        });
    }

    /**
     * Cancela os titulos de uma venda que esta sendo cancelada.
     * Se ja houve recebimento, so continua com a devolucao ao cliente confirmada, que sai do caixa.
     *
     * @return float valor devolvido
     */
    public function cancelForSale(Sale $sale, ?int $userId, bool $refundConfirmed = false): float
    {
        return DB::transaction(function () use ($sale, $userId, $refundConfirmed): float {
            $receivables = Receivable::query()
                ->where('sale_id', $sale->id)
                ->where('status', '!=', 'cancelado')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $received = round((float) $receivables->sum(fn (Receivable $r): float => (float) $r->amount_paid), 2);

            if ($received > 0 && !$refundConfirmed) {
                throw new DomainException(
                    'Venda com recebimento registrado (R$ '.number_format($received, 2, ',', '.').'). Confirme a devolucao ao cliente para cancelar.'
                );
            }

            foreach ($receivables as $receivable) {
                $receivable->update(['status' => 'cancelado', 'balance' => 0]);

                $this->auditLogService->record(
                    action: 'receivable.cancelled_by_sale',
                    userId: $userId,
                    entityType: Receivable::class,
                    entityId: $receivable->id,
                    payload: [
                        'sale_id' => $sale->id,
                        'amount_total' => (float) $receivable->amount_total,
                        'amount_paid' => (float) $receivable->amount_paid,
                    ],
                );
            }

            if ($received > 0) {
                $this->cashFlowService->registerEntry(
                    type: 'saida',
                    amount: $received,
                    description: 'Devolucao ao cliente - venda '.$sale->display_number.' cancelada',
                    originType: 'venda_cancelada',
                    originId: $sale->id,
                    userId: $userId,
                );
            }

            return $received;
        });
    }
}
