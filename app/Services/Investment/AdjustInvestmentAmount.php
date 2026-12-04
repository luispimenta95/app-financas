<?php

namespace App\Services\Investment;

use App\Models\Investment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdjustInvestmentAmount
{
    /**
     * Move o valor aplicado entre investimentos.
     * O mesmo investimento recebe só a diferença.
     */
    public function transfer(?string $fromId, int $fromAmount, ?string $toId, int $toAmount): void
    {
        $fromId = filled($fromId) ? $fromId : null;
        $toId = filled($toId) ? $toId : null;

        if ($fromId === null && $toId === null) {
            return;
        }

        if ($fromId === $toId && $fromAmount === $toAmount) {
            return;
        }

        DB::transaction(function () use ($fromId, $fromAmount, $toId, $toAmount): void {
            $ids = collect([$fromId, $toId])
                ->filter()
                ->unique()
                ->sort()
                ->values();

            $investments = [];

            foreach ($ids as $id) {
                $investments[$id] = Investment::query()
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->first();
            }

            $deltas = [];

            if ($fromId !== null && $fromId === $toId) {
                $deltas[$fromId] = $toAmount - $fromAmount;
            } else {
                if ($fromId !== null && $fromAmount !== 0) {
                    $deltas[$fromId] = -$fromAmount;
                }

                if ($toId !== null && $toAmount !== 0) {
                    $deltas[$toId] = ($deltas[$toId] ?? 0) + $toAmount;
                }
            }

            foreach ($deltas as $id => $delta) {
                $investment = $investments[$id] ?? null;

                if (!$investment instanceof Investment || $delta === 0) {
                    continue;
                }

                $next = $investment->amount + $delta;

                if ($next < 0) {
                    throw ValidationException::withMessages([
                        'amount' => 'Esse valor deixaria o saldo do investimento negativo.',
                    ]);
                }

                $investment->update(['amount' => $next]);
            }
        });
    }

    public function apply(string $investmentId, int $delta): void
    {
        if ($delta === 0 || blank($investmentId)) {
            return;
        }

        $this->transfer(null, 0, $investmentId, $delta);
    }
}
