<?php

namespace App\States\Quote;

use App\Models\Quote;

/**
 * O orcamento ja originou uma venda e nao aceita alteracoes.
 * So volta a valer se essa venda for cancelada.
 */
class ConvertedQuoteState extends QuoteState
{
    public function status(): string
    {
        return 'convertido';
    }

    public function assertCanDelete(Quote $quote): void
    {
        throw $this->refuse('removido');
    }

    public function releaseFromSale(Quote $quote): void
    {
        $quote->changeState(new ApprovedQuoteState());
    }

    public function assertCanConvert(Quote $quote): void
    {
        throw new InvalidQuoteTransition('Este orcamento ja foi convertido em venda.');
    }
}
