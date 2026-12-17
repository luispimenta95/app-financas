<?php

namespace App\Observers;

use App\Models\Transactions\Category;
use App\Models\Transactions\Transaction;
use App\Services\Investment\AdjustInvestmentAmount;

class TransactionInvestmentObserver
{
    public function __construct(private readonly AdjustInvestmentAmount $adjustInvestmentAmount) {}

    public function created(Transaction $transaction): void
    {
        if (!$this->isApplied($transaction)) {
            return;
        }

        $this->adjustInvestmentAmount->apply(
            (string) $transaction->investment_id,
            (int) $transaction->amount,
        );
    }

    public function updating(Transaction $transaction): void
    {
        if (!$transaction->isDirty(['amount', 'investment_id', 'category_id', 'finished'])) {
            return;
        }

        $fromId = $this->wasApplied($transaction) ? $transaction->getOriginal('investment_id') : null;
        $toId = $this->isApplied($transaction) ? $transaction->investment_id : null;

        $this->adjustInvestmentAmount->transfer(
            is_string($fromId) ? $fromId : null,
            $this->wasApplied($transaction) ? (int) $transaction->getOriginal('amount') : 0,
            is_string($toId) ? $toId : null,
            $this->isApplied($transaction) ? (int) $transaction->amount : 0,
        );
    }

    public function deleting(Transaction $transaction): void
    {
        if (!$this->isApplied($transaction)) {
            return;
        }

        $this->adjustInvestmentAmount->apply(
            (string) $transaction->investment_id,
            -1 * (int) $transaction->amount,
        );
    }

    /**
     * Só o lançamento pago entra no saldo. Uma transação em aberto
     * pode ficar vinculada sem mover o investimento.
     */
    private function isApplied(Transaction $transaction): bool
    {
        return $this->isLinked($transaction) && (bool) $transaction->finished;
    }

    private function wasApplied(Transaction $transaction): bool
    {
        return $this->wasLinked($transaction) && (bool) $transaction->getOriginal('finished');
    }

    private function isLinked(Transaction $transaction): bool
    {
        return filled($transaction->investment_id)
            && Category::isInvestmentsId($transaction->category_id);
    }

    private function wasLinked(Transaction $transaction): bool
    {
        $investmentId = $transaction->getOriginal('investment_id');
        $categoryId = $transaction->getOriginal('category_id');

        return filled($investmentId) && Category::isInvestmentsId($categoryId);
    }
}
