<?php

use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\TransactionResource\Pages\ListTransactions;
use App\Models\Transactions\Account;
use App\Models\Transactions\Category;
use App\Models\Transactions\Transaction;
use App\Models\User;
use Filament\Tables\Actions\ActionGroup;
use Livewire\Livewire;

it('defaults transactions to list layout with grouped row actions', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $account = Account::query()->create([
        'user_id' => $user->id,
        'name' => 'Conta',
        'slug' => 'conta',
    ]);

    $category = Category::query()->create([
        'user_id' => $user->id,
        'name' => 'Moradia',
        'slug' => 'moradia',
        'icon' => 'fas-home',
        'color' => '#3b82f6',
    ]);

    Transaction::query()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'transaction_type' => TransactionType::Expense,
        'amount' => 1500,
        'description' => 'Conta de luz',
        'finished' => false,
        'recurrence' => false,
        'date' => now()->toDateString(),
        'due_date' => now()->toDateString(),
        'payment_date' => null,
    ]);

    $component = Livewire::test(ListTransactions::class)
        ->assertSuccessful()
        ->assertSee('Conta de luz');

    expect($component->instance()->isGridLayout())->toBeFalse()
        ->and($component->instance()->isListLayout())->toBeTrue()
        ->and($component->instance()->getTable()->getActions())
        ->toHaveCount(1)
        ->and($component->instance()->getTable()->getActions()[0])
        ->toBeInstanceOf(ActionGroup::class);
});
