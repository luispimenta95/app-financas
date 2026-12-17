<?php

use App\Enums\InvestmentRateType;
use App\Enums\InvestmentType;
use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\TransactionResource\Pages\CreateTransaction;
use App\Filament\Resources\Transactions\TransactionResource\Pages\EditTransaction;
use App\Filament\Resources\Transactions\TransactionResource\Pages\ListTransactions;
use App\Models\Investment;
use App\Models\Scopes\TenantScope;
use App\Models\Transactions\Category;
use App\Models\Transactions\Transaction;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->investmentCategory = Category::query()
        ->where('user_id', $this->user->id)
        ->where('slug', Category::INVESTMENTS_SLUG)
        ->firstOrFail();

    $this->otherCategory = Category::query()
        ->where('user_id', $this->user->id)
        ->where('slug', 'educacao')
        ->firstOrFail();

    $this->investment = Investment::query()->create([
        'type' => InvestmentType::FixedIncome,
        'name' => 'CDB Nubank',
        'institution' => 'Nubank',
        'amount' => 100000,
        'application_date' => '2026-07-01',
        'rate_type' => InvestmentRateType::Cdi,
        'interest_rate' => 100,
        'daily_liquidity' => true,
    ]);
});

function investmentTransactionForm(array $overrides = []): array
{
    $data = array_merge([
        'amount' => '250,00',
        'due_date' => '2026-12-03',
        'description' => 'Aporte CDB',
        'transaction_type' => TransactionType::Expense->value,
        'finished' => false,
        'recurrence' => false,
    ], $overrides);

    if (($data['finished'] ?? false) && blank($data['payment_date'] ?? null)) {
        $data['payment_date'] = $data['due_date'];
    }

    return $data;
}

test('lista de investimentos aparece somente na categoria Investimentos', function () {
    Livewire::test(CreateTransaction::class)
        ->assertFormFieldIsHidden('investment_id')
        ->fillForm([
            'category_id' => $this->investmentCategory->id,
        ])
        ->assertFormFieldIsVisible('investment_id')
        ->fillForm([
            'category_id' => $this->otherCategory->id,
        ])
        ->assertFormFieldIsHidden('investment_id');
});

test('criar transacao em Investimentos exige um investimento cadastrado', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
        ]))
        ->call('create')
        ->assertHasFormErrors(['investment_id']);

    expect(Transaction::query()->count())->toBe(0)
        ->and($this->investment->fresh()->amount)->toBe(100000);
});

test('criar transacao em aberto nao altera o investimento', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $this->investment->id,
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $transaction = Transaction::query()->sole();

    expect($transaction->finished)->toBeFalse()
        ->and($transaction->investment_id)->toBe($this->investment->id)
        ->and($this->investment->fresh()->amount)->toBe(100000);
});

test('criar transacao em Investimentos soma o valor ao investimento selecionado', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $this->investment->id,
            'finished' => true,
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $transaction = Transaction::query()->sole();

    expect($transaction->investment_id)->toBe($this->investment->id)
        ->and($transaction->category_id)->toBe($this->investmentCategory->id)
        ->and($transaction->amount)->toBe(25000)
        ->and($this->investment->fresh()->amount)->toBe(125000);
});

test('criar pela listagem tambem soma o valor ao investimento selecionado', function () {
    Livewire::test(ListTransactions::class)
        ->callTableAction('create', null, investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $this->investment->id,
            'finished' => true,
        ]))
        ->assertHasNoTableActionErrors();

    $transaction = Transaction::query()->sole();

    expect($transaction->investment_id)->toBe($this->investment->id)
        ->and($transaction->amount)->toBe(25000)
        ->and($this->investment->fresh()->amount)->toBe(125000);
});

test('outra categoria nao altera o investimento', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->otherCategory->id,
            'description' => 'Curso',
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Transaction::query()->sole()->investment_id)->toBeNull()
        ->and($this->investment->fresh()->amount)->toBe(100000);
});

test('recorrencia soma apenas o lancamento atual', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $this->investment->id,
            'amount' => '100,00',
            'finished' => true,
            'recurrence' => true,
            'recurrence_months' => 3,
            'is_installment' => false,
            'fixed_amount_recurrence' => true,
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Transaction::query()->count())->toBe(3)
        ->and(Transaction::query()->whereNotNull('investment_id')->count())->toBe(1)
        ->and($this->investment->fresh()->amount)->toBe(110000);
});

test('editar o valor da transacao ajusta o investimento pela diferenca', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $this->investment->id,
            'finished' => true,
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $transaction = Transaction::query()->sole();

    Livewire::test(EditTransaction::class, [
        'record' => $transaction->getRouteKey(),
    ])
        ->fillForm([
            'amount' => '50,00',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($transaction->fresh()->amount)->toBe(5000)
        ->and($this->investment->fresh()->amount)->toBe(105000);
});

test('excluir a transacao devolve o valor ao investimento', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $this->investment->id,
            'finished' => true,
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    Transaction::query()->sole()->delete();

    expect(Transaction::query()->count())->toBe(0)
        ->and($this->investment->fresh()->amount)->toBe(100000);
});

test('trocar a categoria desfaz o valor somado ao investimento', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $this->investment->id,
            'finished' => true,
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $transaction = Transaction::query()->sole();

    Livewire::test(EditTransaction::class, [
        'record' => $transaction->getRouteKey(),
    ])
        ->fillForm([
            'category_id' => $this->otherCategory->id,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($transaction->fresh()->investment_id)->toBeNull()
        ->and($transaction->fresh()->category_id)->toBe($this->otherCategory->id)
        ->and($this->investment->fresh()->amount)->toBe(100000);
});

test('nao aceita investimento de outro usuario', function () {
    auth()->logout();
    $other = User::factory()->create();
    $this->actingAs($this->user);

    $foreignInvestment = Investment::withoutEvents(fn () => Investment::query()->create([
        'user_id' => $other->id,
        'type' => InvestmentType::FixedIncome,
        'name' => 'CDB de outro',
        'institution' => 'XP',
        'amount' => 50000,
        'application_date' => '2026-07-01',
        'rate_type' => InvestmentRateType::Cdi,
        'interest_rate' => 100,
        'daily_liquidity' => true,
    ]));

    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $foreignInvestment->id,
        ]))
        ->call('create')
        ->assertHasFormErrors(['investment_id']);

    expect(Transaction::query()->count())->toBe(0)
        ->and($this->investment->fresh()->amount)->toBe(100000)
        ->and(Investment::query()->withoutGlobalScope(TenantScope::class)->find($foreignInvestment->id)->amount)->toBe(50000);
});

test('edicao que deixaria o investimento negativo nao altera os saldos', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $this->investment->id,
            'amount' => '800,00',
            'finished' => true,
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $transaction = Transaction::query()->sole();
    $this->investment->update(['amount' => 10000]);

    try {
        Livewire::test(EditTransaction::class, [
            'record' => $transaction->getRouteKey(),
        ])
            ->fillForm([
                'amount' => '10,00',
            ])
            ->call('save');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('amount');
    }

    expect($transaction->fresh()->amount)->toBe(80000)
        ->and($this->investment->fresh()->amount)->toBe(10000);
});

test('marcar a transacao como paga soma o valor e desmarcar devolve', function () {
    Livewire::test(CreateTransaction::class)
        ->fillForm(investmentTransactionForm([
            'category_id' => $this->investmentCategory->id,
            'investment_id' => $this->investment->id,
            'amount' => '80,00',
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $transaction = Transaction::query()->sole();

    expect($this->investment->fresh()->amount)->toBe(100000);

    Livewire::test(EditTransaction::class, [
        'record' => $transaction->getRouteKey(),
    ])
        ->fillForm([
            'amount' => '40,00',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($transaction->fresh()->amount)->toBe(4000)
        ->and($this->investment->fresh()->amount)->toBe(100000);

    $transaction->refresh();
    $transaction->finished = true;
    $transaction->payment_date = $transaction->due_date;
    $transaction->save();

    expect($this->investment->fresh()->amount)->toBe(104000);

    $transaction->refresh();
    $transaction->finished = false;
    $transaction->payment_date = null;
    $transaction->save();

    expect($transaction->fresh()->finished)->toBeFalse()
        ->and($this->investment->fresh()->amount)->toBe(100000);
});
