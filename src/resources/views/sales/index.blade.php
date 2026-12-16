@extends('layouts.app')

@section('title', 'Vendas')
@section('page-title', 'Gerenciar Vendas')

@section('content')
<div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
    <div>
        <h1 class="text-2xl font-bold text-gray-900">Vendas</h1>
        <p class="mt-1 text-gray-600">Controle, edite itens e confirme para baixar estoque</p>
    </div>
    <div class="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center">
        <a href="{{ route('sales.exportCsv', request()->query()) }}" class="rounded-lg bg-emerald-100 px-4 py-2 text-center text-emerald-800 transition hover:bg-emerald-200">
            Exportar CSV
        </a>
        <a href="{{ route('sales.exportPdf', request()->query()) }}" target="_blank" class="rounded-lg bg-slate-100 px-4 py-2 text-center text-slate-800 transition hover:bg-slate-200">
            Exportar PDF
        </a>
        <a href="{{ route('sales.create') }}" class="rounded-lg bg-blue-600 px-4 py-2 text-center text-white transition hover:bg-blue-700">+ Nova Venda</a>
    </div>
</div>

@if (session('success'))
    <div class="mb-4 p-4 bg-green-100 border border-green-300 text-green-800 rounded-lg">{{ session('success') }}</div>
@endif
@if ($errors->any())
    <div class="mb-4 p-4 bg-red-100 border border-red-300 text-red-800 rounded-lg">{{ $errors->first() }}</div>
@endif

<form method="GET" action="{{ route('sales.index') }}" class="mb-4 bg-white rounded-lg shadow p-4">
    <div class="grid grid-cols-1 md:grid-cols-7 gap-3">
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Cliente ou número</label>
            <input type="text" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Nome ou número" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Status</label>
            <select name="status" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                <option value="">Todos</option>
                <option value="pendente" {{ ($filters['status'] ?? '') === 'pendente' ? 'selected' : '' }}>Pendente</option>
                <option value="confirmada" {{ ($filters['status'] ?? '') === 'confirmada' ? 'selected' : '' }}>Confirmada</option>
                <option value="cancelada" {{ ($filters['status'] ?? '') === 'cancelada' ? 'selected' : '' }}>Cancelada</option>
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Valor mínimo (R$)</label>
            <input type="number" step="0.01" min="0" name="min_total" value="{{ $filters['min_total'] ?? '' }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="0,00">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Valor máximo (R$)</label>
            <input type="number" step="0.01" min="0" name="max_total" value="{{ $filters['max_total'] ?? '' }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="0,00">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Ordenação</label>
            <select name="sort_by" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                <option value="created_at" {{ ($filters['sort_by'] ?? 'created_at') === 'created_at' ? 'selected' : '' }}>Data de criação</option>
                <option value="total" {{ ($filters['sort_by'] ?? '') === 'total' ? 'selected' : '' }}>Valor total</option>
                <option value="status" {{ ($filters['sort_by'] ?? '') === 'status' ? 'selected' : '' }}>Status</option>
                <option value="id" {{ ($filters['sort_by'] ?? '') === 'id' ? 'selected' : '' }}>Número da venda</option>
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Direção</label>
            <select name="sort_dir" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                <option value="desc" {{ ($filters['sort_dir'] ?? 'desc') === 'desc' ? 'selected' : '' }}>Decrescente</option>
                <option value="asc" {{ ($filters['sort_dir'] ?? '') === 'asc' ? 'selected' : '' }}>Crescente</option>
            </select>
        </div>
        <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-end">
            <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition">Filtrar</button>
            <a href="{{ route('sales.index') }}" class="bg-gray-200 text-gray-900 px-4 py-2 rounded-lg hover:bg-gray-300 transition">Limpar</a>
        </div>
    </div>
</form>

<div class="bg-white rounded-lg shadow overflow-x-auto">
    <table class="w-full">
        <thead class="bg-gray-50 border-b border-gray-200">
            <tr>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">#</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Cliente</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Status</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase">Itens</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase">Total</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase">Acoes</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
            @forelse($sales as $sale)
                <tr class="hover:bg-gray-50">
                    <td class="px-6 py-4 text-sm text-gray-700 whitespace-nowrap">{{ $sale->display_number }}</td>
                    <td class="px-6 py-4 text-sm font-medium text-gray-900">{{ $sale->client->name ?? '-' }}</td>
                    <td class="px-6 py-4 text-sm">
                        <span class="px-2 py-1 rounded-full text-xs font-semibold {{ ['confirmada' => 'bg-green-100 text-green-800', 'cancelada' => 'bg-red-100 text-red-800'][$sale->status] ?? 'bg-yellow-100 text-yellow-800' }}">{{ ucfirst($sale->status) }}</span>
                        @if($sale->payment_label)
                            <div class="mt-1 text-xs text-gray-500">{{ $sale->payment_label }}</div>
                        @endif
                    </td>
                    <td class="px-6 py-4 text-sm text-right text-gray-700">{{ $sale->items->count() }}</td>
                    <td class="px-6 py-4 text-sm font-semibold text-right text-gray-900">R$ {{ number_format((float) $sale->total, 2, ',', '.') }}</td>
                    <td class="px-6 py-4 text-sm text-right table-actions">
                        <a href="{{ route('sales.printPreview', $sale) }}" target="_blank" class="text-slate-600 hover:text-slate-900">Impressao</a>
                        @if($sale->status === 'pendente')
                            <a href="{{ route('sales.edit', $sale) }}" class="text-blue-600 hover:text-blue-900">Editar Itens</a>
                            <button
                                type="button"
                                class="text-green-600 hover:text-green-900"
                                data-action="open-confirm-modal"
                                data-sale-id="{{ $sale->id }}"
                                data-sale-number="{{ $sale->display_number }}"
                                data-sale-total="{{ number_format((float) $sale->total, 2, ',', '.') }}"
                                data-sale-client="{{ $sale->client->name ?? 'Sem cliente' }}"
                                data-suggested-payment="{{ \App\Enums\PaymentMethod::fromQuote($sale->quote?->payment_method)?->value }}"
                            >
                                Confirmar
                            </button>
                        @endif
                        @if($sale->status !== 'cancelada' && auth()->user()?->profile === 'admin')
                            <button
                                type="button"
                                class="text-red-600 hover:text-red-900"
                                data-action="open-cancel-modal"
                                data-cancel-url="{{ route('sales.cancel', $sale) }}"
                                data-sale-number="{{ $sale->display_number }}"
                                data-sale-confirmed="{{ $sale->status === 'confirmada' ? '1' : '0' }}"
                            >
                                Cancelar
                            </button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="px-6 py-10 text-center text-gray-500">Nenhuma venda encontrada.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

@if($sales->hasPages())
    <div class="mt-4">{{ $sales->links() }}</div>
@endif

<div id="confirmSaleModal" class="fixed inset-0 z-50 grid place-items-center bg-black/50 p-4" style="display: none;">
    <div class="w-full max-w-xl bg-white rounded-xl shadow-xl overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
            <h3 class="text-lg font-semibold text-gray-900">Confirmar Venda</h3>
            <button type="button" id="closeConfirmSaleModal" class="text-gray-500 hover:text-gray-700">Fechar</button>
        </div>

        <form id="confirmSaleForm" method="POST" class="p-5 space-y-4">
            @csrf

            <div class="rounded-lg bg-slate-50 border border-slate-200 p-3 text-sm">
                <div class="flex items-center justify-between">
                    <span class="text-gray-600">Venda</span>
                    <strong id="confirmSaleNumber" class="text-gray-900">-</strong>
                </div>
                <div class="flex items-center justify-between mt-1">
                    <span class="text-gray-600">Cliente</span>
                    <strong id="confirmSaleClient" class="text-gray-900">-</strong>
                </div>
                <div class="flex items-center justify-between mt-1">
                    <span class="text-gray-600">Total</span>
                    <strong id="confirmSaleTotal" class="text-gray-900">-</strong>
                </div>
            </div>

            <fieldset>
                <legend class="block text-sm font-semibold text-gray-700 mb-2">Forma de pagamento</legend>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                    @foreach(\App\Enums\PaymentMethod::cases() as $method)
                        <label class="flex items-center gap-2 rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-800 cursor-pointer hover:bg-gray-50 has-checked:border-green-600 has-checked:bg-green-50">
                            <input type="radio" name="payment_method" value="{{ $method->value }}" data-immediate="{{ $method->isImmediate() ? '1' : '0' }}" required>
                            {{ $method->label() }}
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <label id="receivedNowField" class="flex items-start gap-2 text-sm text-gray-700">
                <input id="receivedNow" type="checkbox" name="received_now" value="1" class="mt-1" checked>
                <span>O valor já foi recebido (entra no caixa agora)</span>
            </label>

            <div id="dueFields" class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div data-installment-field>
                    <label for="confirmInstallments" class="block text-xs font-semibold text-gray-600 mb-1">Parcelas</label>
                    <input id="confirmInstallments" type="number" name="installments" min="1" max="24" value="1" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                </div>
                <div>
                    <label for="confirmFirstDueDate" id="firstDueLabel" class="block text-xs font-semibold text-gray-600 mb-1">Vencimento</label>
                    <input id="confirmFirstDueDate" type="date" name="first_due_date" class="w-full px-3 py-2 border border-gray-300 rounded-lg" required>
                </div>
                <div id="intervalField">
                    <label for="confirmIntervalDays" class="block text-xs font-semibold text-gray-600 mb-1">Intervalo (dias)</label>
                    <input id="confirmIntervalDays" type="number" name="interval_days" min="1" max="90" value="30" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                </div>
            </div>

            <p id="confirmHint" class="text-sm text-gray-600" aria-live="polite"></p>

            <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-200">
                <button type="button" id="cancelConfirmSale" class="px-4 py-2 rounded-lg bg-gray-200 text-gray-800 hover:bg-gray-300">Cancelar</button>
                <button type="submit" class="px-4 py-2 rounded-lg bg-green-600 text-white hover:bg-green-700">Confirmar venda</button>
            </div>
        </form>
    </div>
</div>

<div id="cancelSaleModal" class="fixed inset-0 z-50 grid place-items-center bg-black/50 p-4" style="display: none;">
    <form id="cancelSaleForm" method="POST" class="w-full max-w-lg bg-white rounded-xl shadow-xl p-5 space-y-4">
        @csrf
        <h3 class="text-lg font-semibold text-gray-900">Cancelar venda <span id="cancelSaleNumber"></span></h3>
        <p id="cancelSaleEffects" class="text-sm text-gray-600">O estoque volta, os títulos a receber são cancelados e o orçamento de origem volta para aprovado.</p>

        <div>
            <label for="cancelReason" class="block text-sm font-medium text-gray-700 mb-1">Motivo</label>
            <textarea id="cancelReason" name="reason" rows="2" maxlength="500" required class="w-full px-3 py-2 border border-gray-300 rounded-lg"></textarea>
        </div>

        <label id="cancelRefundField" class="flex items-start gap-2 text-sm text-gray-700">
            <input type="checkbox" name="refund_confirmed" value="1" class="mt-1">
            <span>Se já houve recebimento, confirmo que o valor foi devolvido ao cliente. A saída será lançada no caixa.</span>
        </label>

        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-200">
            <button type="button" id="closeCancelSaleModal" class="px-4 py-2 rounded-lg bg-gray-200 text-gray-800 hover:bg-gray-300">Voltar</button>
            <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white hover:bg-red-700">Cancelar venda</button>
        </div>
    </form>
</div>

<script>
const cancelSaleModal = document.getElementById('cancelSaleModal');
const cancelSaleForm = document.getElementById('cancelSaleForm');

document.querySelectorAll('[data-action="open-cancel-modal"]').forEach((button) => {
    button.addEventListener('click', () => {
        const confirmed = button.dataset.saleConfirmed === '1';
        cancelSaleForm.reset();
        cancelSaleForm.action = button.dataset.cancelUrl;
        document.getElementById('cancelSaleNumber').textContent = button.dataset.saleNumber;
        document.getElementById('cancelSaleEffects').style.display = confirmed ? '' : 'none';
        document.getElementById('cancelRefundField').style.display = confirmed ? '' : 'none';
        cancelSaleModal.style.display = 'grid';
        document.getElementById('cancelReason').focus();
    });
});

document.getElementById('closeCancelSaleModal')?.addEventListener('click', () => {
    cancelSaleModal.style.display = 'none';
});

const confirmSaleModal = document.getElementById('confirmSaleModal');
const confirmSaleForm = document.getElementById('confirmSaleForm');
const confirmInstallments = document.getElementById('confirmInstallments');
const confirmFirstDueDate = document.getElementById('confirmFirstDueDate');
const confirmIntervalDays = document.getElementById('confirmIntervalDays');
const confirmHint = document.getElementById('confirmHint');
const confirmSaleNumber = document.getElementById('confirmSaleNumber');
const confirmSaleClient = document.getElementById('confirmSaleClient');
const confirmSaleTotal = document.getElementById('confirmSaleTotal');

const receivedNow = document.getElementById('receivedNow');
const receivedNowField = document.getElementById('receivedNowField');
const dueFields = document.getElementById('dueFields');
const intervalField = document.getElementById('intervalField');
const installmentField = document.querySelector('[data-installment-field]');
const TODAY = @json(today()->toDateString());
const IN_30_DAYS = @json(today()->addDays(30)->toDateString());

// Campo escondido tambem fica desabilitado, para nao ser enviado.
function toggleField(element, visible) {
    element.style.display = visible ? '' : 'none';
    element.querySelectorAll('input').forEach((input) => { input.disabled = !visible; });
}

function selectedMethod() {
    return confirmSaleForm.querySelector('[name="payment_method"]:checked');
}

function syncFinancialFields() {
    const method = selectedMethod();
    const immediate = method?.dataset.immediate === '1';
    const paid = immediate && receivedNow.checked;
    const installments = Math.max(1, Number(confirmInstallments.value || 1));

    toggleField(receivedNowField, Boolean(method) && immediate);
    toggleField(dueFields, Boolean(method) && !paid);
    if (method && !paid) {
        toggleField(installmentField, !immediate);
        toggleField(intervalField, !immediate && installments > 1);
    }
    document.getElementById('firstDueLabel').textContent = !immediate && installments > 1 ? 'Primeiro vencimento' : 'Vencimento';

    if (!method) {
        confirmHint.textContent = '';
    } else if (paid) {
        confirmHint.textContent = 'À vista: o valor entra no caixa e o título já fica quitado.';
    } else if (immediate) {
        confirmHint.textContent = 'Fica em contas a receber até você dar baixa.';
    } else {
        confirmHint.textContent = installments > 1
            ? `Serão criados ${installments} títulos em contas a receber.`
            : 'Será criado um título em contas a receber.';
    }
}

confirmSaleForm.querySelectorAll('[name="payment_method"]').forEach((radio) => {
    radio.addEventListener('change', () => {
        confirmFirstDueDate.value = radio.dataset.immediate === '1' ? TODAY : IN_30_DAYS;
        syncFinancialFields();
    });
});
receivedNow.addEventListener('change', syncFinancialFields);

function openConfirmModal(button) {
    const saleId = button.getAttribute('data-sale-id');
    const client = button.getAttribute('data-sale-client') || '-';
    const total = button.getAttribute('data-sale-total') || '-';

    confirmSaleForm.action = `/vendas/${saleId}/confirmar`;
    confirmSaleNumber.textContent = button.getAttribute('data-sale-number') || `#${saleId}`;
    confirmSaleClient.textContent = client;
    confirmSaleTotal.textContent = `R$ ${total}`;

    confirmSaleForm.reset();
    const suggested = confirmSaleForm.querySelector(`[name="payment_method"][value="${button.dataset.suggestedPayment}"]`);
    if (suggested) {
        suggested.checked = true;
        suggested.dispatchEvent(new Event('change'));
    }
    syncFinancialFields();

    confirmSaleModal.style.display = 'grid';
}

function closeConfirmModal() {
    confirmSaleModal.style.display = 'none';
}

document.querySelectorAll('[data-action="open-confirm-modal"]').forEach((button) => {
    button.addEventListener('click', () => openConfirmModal(button));
});

document.getElementById('closeConfirmSaleModal')?.addEventListener('click', closeConfirmModal);
document.getElementById('cancelConfirmSale')?.addEventListener('click', closeConfirmModal);

confirmSaleModal?.addEventListener('click', (event) => {
    if (event.target === confirmSaleModal) {
        closeConfirmModal();
    }
});

confirmInstallments?.addEventListener('input', syncFinancialFields);
</script>
@endsection
