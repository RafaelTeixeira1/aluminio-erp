<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Models\Concerns\HasDisplayNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Sale extends Model
{
    use HasDisplayNumber, HasFactory;

    public const STATUS_PENDING = 'pendente';
    public const STATUS_CONFIRMED = 'confirmada';
    public const STATUS_CANCELED = 'cancelada';

    protected $fillable = [
        'sale_number',
        'client_id',
        'quote_id',
        'created_by_user_id',
        'status',
        'subtotal',
        'discount',
        'total',
        'payment_method',
        'payment_installments',
        'confirmed_at',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'total' => 'decimal:2',
            'payment_method' => PaymentMethod::class,
            'payment_installments' => 'integer',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected function documentNumberColumn(): string
    {
        return 'sale_number';
    }

    /**
     * Ex.: "Pix", "Cartão de crédito em 3x". Vendas antigas nao tem a informacao.
     */
    public function getPaymentLabelAttribute(): ?string
    {
        if ($this->payment_method === null) {
            return null;
        }

        return $this->payment_method->label().($this->payment_installments > 1 ? " em {$this->payment_installments}x" : '');
    }

    /**
     * So venda confirmada e receita.
     */
    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('status'), self::STATUS_CONFIRMED);
    }

    public function scopeNotCanceled(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('status'), '!=', self::STATUS_CANCELED);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function receivable(): HasOne
    {
        return $this->hasOne(Receivable::class)->latestOfMany('id');
    }

    public function receivables(): HasMany
    {
        return $this->hasMany(Receivable::class);
    }
}
