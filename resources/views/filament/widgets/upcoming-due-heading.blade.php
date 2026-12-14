@php
    $balanceColor = $projectedBalance >= 0
        ? 'text-success-600 dark:text-success-400'
        : 'text-danger-600 dark:text-danger-400';
@endphp

<span class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-baseline sm:gap-x-4 sm:gap-y-1">
    <span class="shrink-0">Vencem nos próximos {{ $interval }} dias</span>

    <span class="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-sm font-normal text-gray-600 dark:text-gray-400">
        <span>
            Entradas
            <span class="ms-1 font-medium text-success-600 dark:text-success-400">{{ $incomeLabel }}</span>
        </span>
        <span>
            Saídas
            <span class="ms-1 font-medium text-danger-600 dark:text-danger-400">{{ $expenseLabel }}</span>
        </span>
        <span>
            Saldo final projetado
            <span @class(['ms-1 font-medium', $balanceColor])>{{ $projectedBalanceLabel }}</span>
        </span>
    </span>
</span>
