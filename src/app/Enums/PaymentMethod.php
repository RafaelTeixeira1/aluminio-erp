<?php

namespace App\Enums;

/**
 * Formas de pagamento da venda e o que cada uma gera no financeiro.
 */
enum PaymentMethod: string
{
    case Dinheiro = 'dinheiro';
    case Pix = 'pix';
    case Debito = 'cartao_debito';
    case Credito = 'cartao_credito';
    case Boleto = 'boleto';
    case Prazo = 'a_prazo';

    public function label(): string
    {
        return match ($this) {
            self::Dinheiro => 'Dinheiro',
            self::Pix => 'Pix',
            self::Debito => 'Cartão de débito',
            self::Credito => 'Cartão de crédito',
            self::Boleto => 'Boleto',
            self::Prazo => 'A prazo (crediário)',
        };
    }

    /**
     * Pagamento no ato, sempre em uma vez: pode ser baixado e entrar no caixa na confirmacao.
     */
    public function isImmediate(): bool
    {
        return in_array($this, [self::Dinheiro, self::Pix, self::Debito], true);
    }

    /**
     * Sugestao para a tela de venda, a partir do meio de pagamento do orcamento.
     */
    public static function fromQuote(?string $quoteMethod): ?self
    {
        return match ($quoteMethod) {
            'pix' => self::Pix,
            'boleto' => self::Boleto,
            default => null,
        };
    }
}
