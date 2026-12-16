<?php

namespace App\Enums;

/**
 * Estados do orcamento e o que cada um permite (State enxuto, com enum no lugar de classes).
 */
enum QuoteStatus: string
{
    case Aberto = 'aberto';
    case Aprovado = 'aprovado';
    case Convertido = 'convertido';
    case Cancelado = 'cancelado';
    case Expirado = 'expirado';

    /**
     * Transicoes que o usuario pode fazer. "Convertido" so e alcancado pela conversao em venda.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Aberto => [self::Aprovado, self::Cancelado, self::Expirado],
            self::Aprovado => [self::Aberto, self::Cancelado, self::Expirado],
            self::Cancelado, self::Expirado => [self::Aberto],
            self::Convertido => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return $this === $target || in_array($target, $this->allowedTransitions(), true);
    }

    public function isEditable(): bool
    {
        return $this !== self::Convertido;
    }

    public function isConvertible(): bool
    {
        return in_array($this, [self::Aberto, self::Aprovado], true);
    }

    /**
     * Enquanto a proposta esta valendo, o preco combinado com o cliente nao muda sozinho.
     */
    public function keepsAgreedPrices(): bool
    {
        return in_array($this, [self::Aberto, self::Aprovado], true);
    }
}
