<?php

use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Transactions\Account;
use App\Models\Transactions\Category;
use App\Models\Transactions\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->account = Account::query()->create([
        'user_id' => $this->user->id,
        'name' => 'Conta Teste',
        'slug' => 'conta-teste',
    ]);

    $this->category = Category::query()->create([
        'user_id' => $this->user->id,
        'name' => 'Moradia',
        'slug' => 'moradia',
        'icon' => 'home',
        'color' => '#3b82f6',
    ]);
});

test('transacao com id fora do formato uuid abre a visualizacao', function () {
    $transaction = Transaction::query()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $this->category->id,
        'transaction_type' => TransactionType::Expense,
        'amount' => 12000,
        'description' => 'Conta de Luz',
        'finished' => false,
        'recurrence' => false,
        'date' => '2026-12-23',
        'due_date' => '2026-12-23',
    ]);

    $legacyId = 'a144aea6-7bd3-411b-918a-663aa77b19hf';

    DB::table('transactions')->where('id', $transaction->id)->update(['id' => $legacyId]);

    $resolved = TransactionResource::resolveRecordRouteBinding($legacyId);

    expect($resolved)->not->toBeNull()
        ->and($resolved->getKey())->toBe($legacyId);

    $this->get(TransactionResource::getUrl('view', ['record' => $legacyId]))
        ->assertOk();
});

test('id ausente fora do formato uuid continua 404', function () {
    $this->get(TransactionResource::getUrl('view', ['record' => 'a144aea6-7bd3-411b-918a-663aa77b19zz']))
        ->assertNotFound();
});
