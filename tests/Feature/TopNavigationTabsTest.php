<?php

use App\Filament\Resources\Transactions\AccountResource;
use App\Models\User;

it('renders top tab navigation instead of sidebar menu', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(financas_panel_url());

    $response->assertOk();
    $response->assertSee('app-tabs', false);
    $response->assertSee('app-tab', false);
    $response->assertSee('Dashboard');
    $response->assertSee('Transações');
    // Conta é sempre única: não vira aba, mas o recurso continua acessível por URL.
    $response->assertDontSee(AccountResource::getUrl('index'), false);
    $this->actingAs($user)->get(AccountResource::getUrl('index'))->assertOk();
});
