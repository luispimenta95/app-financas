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
        if (!$this->isLinked($transaction)) {
            return;
        }

        $this->adjustInvestmentAmount->apply(
            (string) $transaction->investment_id,
            (int) $transaction->amount,
        );
    }

    public function updating(Transaction $transaction): void
    {
        if (!$transaction->isDirty(['amount', 'investment_id', 'category_id'])) {
            return;
        }

        $fromId = $this->wasLinked($transaction) ? $transaction->getOriginal('investment_id') : null;
        $toId = $this->isLinked($transaction) ? $transaction->investment_id : null;

        $this->adjustInvestmentAmount->transfer(
            is_string($fromId) ? $fromId : null,
            (int) $transaction->getOriginal('amount'),
            is_string($toId) ? $toId : null,
            (int) $transaction->amount,
        );
    }

    public function deleting(Transaction $transaction): void
    {
        if (!$this->isLinked($transaction)) {
            return;
        }

        $this->adjustInvestmentAmount->apply(
            (string) $transaction->investment_id,
            -1 * (int) $transaction->amount,
        );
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
