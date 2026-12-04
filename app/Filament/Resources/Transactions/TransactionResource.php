<?php

namespace App\Filament\Resources\Transactions;

use App\Enums\TransactionType;
use App\Filament\Exports\Transactions\TransactionExporter;
use App\Filament\Resources\Transactions\TransactionResource\Pages;
use App\Filament\Resources\Transactions\TransactionResource\Widgets;
use App\Forms\Components\NativeFileUpload;
use App\Models\Investment;
use App\Models\Transactions\Category;
use App\Models\Transactions\Transaction;
use App\Support\PlanFeature;
use App\Tables\Columns\MoneyColumn;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn\TextColumnSize;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Leandrocfe\FilamentPtbrFormFields\Money;

class TransactionResource extends Resource
{
    protected static ?string $model = Transaction::class;

    protected static ?string $navigationIcon = 'heroicon-m-banknotes';

    protected static ?string $modelLabel = 'transação';

    protected static ?string $pluralModelLabel = 'transações';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Transação')
                    ->columns([
                        'default' => 1,
                        'md' => 2,
                    ])
                    ->schema([
                        Forms\Components\Hidden::make('account_id')
                            ->default(fn (): ?string => auth()->user()?->accounts()->value('id'))
                            ->required(),
                        Forms\Components\Select::make('category_id')
                            ->label('Categoria')
                            ->relationship(
                                name: 'category',
                                titleAttribute: 'name',
                            )
                            ->native(false)
                            ->live()
                            ->required(),

                        Forms\Components\Select::make('investment_id')
                            ->label('Investimento')
                            ->placeholder('Selecione o investimento')
                            ->options(fn (): array => static::investmentOptions())
                            ->searchable()
                            ->preload()
                            ->native(false)
                            ->live()
                            ->columnSpanFull()
                            ->visible(fn (Get $get): bool => static::shouldLinkInvestment($get('category_id')))
                            ->required(fn (Get $get, ?Transaction $record): bool => static::shouldLinkInvestment($get('category_id'))
                                && ($record === null || filled($record->investment_id)))
                            ->helperText(function (): string {
                                if (!Investment::query()->exists()) {
                                    return 'Nenhum investimento cadastrado. Cadastre um em Investimentos para selecionar aqui. O valor do lançamento será somado ao investimento escolhido.';
                                }

                                return 'O valor deste lançamento será somado ao valor aplicado do investimento selecionado.';
                            })
                            ->rule(function (Get $get) {
                                return function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                    if (!static::shouldLinkInvestment($get('category_id')) || blank($value)) {
                                        return;
                                    }

                                    if (!Investment::query()->whereKey($value)->exists()) {
                                        $fail('Selecione um investimento cadastrado.');
                                    }
                                };
                            }),

                        Money::make('amount')
                            ->label('Total')
                            ->required()
                            ->formatStateUsing(fn (?int $state) => number_format($state / 100, 2, ',', '.'))
                            ->dehydrateStateUsing(fn (?string $state): ?int => str($state)->replace(['.', ','], '')->toInteger()),
                        Forms\Components\DatePicker::make('due_date')
                            ->label('Data de vencimento')
                            ->displayFormat('d/m/Y')
                            ->format('Y-m-d')
                            ->native(false)
                            ->afterStateHydrated(function (Forms\Components\DatePicker $component, mixed $state): void {
                                $component->state(static::normalizeDateInput($state));
                            })
                            ->dehydrateStateUsing(fn (mixed $state): ?string => static::normalizeDateInput($state))
                            ->required(fn (?Transaction $record): bool => $record === null)
                            ->rule(function (?Transaction $record) {
                                return function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                                    if (blank($value)) {
                                        if ($record === null) {
                                            $fail('Informe a data de vencimento.');
                                        }

                                        return;
                                    }

                                    if (static::normalizeDateInput($value) === null) {
                                        $fail('Use o formato de data dd/mm/aaaa.');
                                    }
                                };
                            }),
                        Forms\Components\TextInput::make('description')
                            ->label('Descrição')
                            ->placeholder('Ex: Conta de Luz')
                            ->required()
                            ->live(onBlur: true)
                            ->maxLength(255)
                            ->columnSpanFull()
                            ->helperText(function (?Transaction $record): ?string {
                                if (!$record?->isInstallment()) {
                                    return null;
                                }

                                return 'Título exibido: ' . $record->displayTitle();
                            }),

                        Forms\Components\Placeholder::make('installment_label')
                            ->label('Parcela')
                            ->content(fn (?Transaction $record): string => $record?->installmentLabel() ?? '')
                            ->visible(fn (?Transaction $record): bool => (bool) $record?->isInstallment()),

                        Forms\Components\ToggleButtons::make('transaction_type')
                            ->label('Tipo de transação')
                            ->required()
                            ->inline()
                            ->options(TransactionType::class),

                        Forms\Components\ToggleButtons::make('finished')
                            ->label('Recebida/Paga')
                            ->required()
                            ->live()
                            ->inline()
                            ->boolean(),

                        Forms\Components\DatePicker::make('payment_date')
                            ->label('Data de pagamento')
                            ->displayFormat('d/m/Y')
                            ->format('Y-m-d')
                            ->native(false)
                            ->afterStateHydrated(function (Forms\Components\DatePicker $component, mixed $state): void {
                                $component->state(static::normalizeDateInput($state));
                            })
                            ->dehydrateStateUsing(fn (mixed $state): ?string => static::normalizeDateInput($state))
                            ->helperText('Usada nos widgets de receitas, despesas e saldo. A listagem e o somatório usam o mês de vencimento.')
                            ->visible(fn (Get $get): bool => (bool) $get('finished'))
                            ->required(fn (Get $get): bool => (bool) $get('finished'))
                            ->default(fn (Get $get): ?string => $get('due_date'))
                            ->rule(function () {
                                return function (string $attribute, mixed $value, \Closure $fail): void {
                                    if (blank($value)) {
                                        return;
                                    }

                                    if (static::normalizeDateInput($value) === null) {
                                        $fail('Use o formato de data dd/mm/aaaa.');
                                    }
                                };
                            })
                            ->columnSpanFull(),

                        Forms\Components\Toggle::make('recurrence')
                            ->label('Recorrencia mensal')
                            ->live()
                            ->default(false),

                        Forms\Components\ToggleButtons::make('is_installment')
                            ->label('Parcela')
                            ->required()
                            ->live()
                            ->inline()
                            ->boolean()
                            ->default(false)
                            ->helperText('Apenas parcelas recebem o título Parcela X de Y. Recorrências comuns ficam sem numeração.')
                            ->visible(fn (Get $get): bool => (bool) $get('recurrence'))
                            ->disabled(fn (?Transaction $record): bool => $record !== null),

                        Forms\Components\TextInput::make('recurrence_months')
                            ->label('Cadastrar por quantos meses')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(120)
                            ->default(1)
                            ->helperText(fn (Get $get): ?string => (bool) $get('is_installment')
                                ? 'Cada parcela ficará como Parcela 1 de Y, Parcela 2 de Y, etc.'
                                : null)
                            ->visible(fn (Get $get, ?Transaction $record): bool => (bool) $get('recurrence') && $record === null),

                        Forms\Components\Toggle::make('fixed_amount_recurrence')
                            ->label('Valor fixo nas recorrencias')
                            ->helperText('Marcado: repete o valor atual em todos os meses. Desmarcado: cria meses futuros com valor 0 para editar depois.')
                            ->default(false)
                            ->visible(fn (Get $get, ?Transaction $record): bool => (bool) $get('recurrence') && $record === null),

                        Forms\Components\Fieldset::make('Informações Adicionais')
                            ->columnSpanFull()
                            ->hidden(fn (?Transaction $record): bool => $record === null)
                            ->columns([
                                'default' => 1,
                                'md' => 2,
                            ])
                            ->schema([
                                Forms\Components\Placeholder::make('created_at')
                                    ->label('Criado em')
                                    ->content(fn ($record) => $record->created_at->format('d/m/Y H:i')),

                                Forms\Components\Placeholder::make('updated_at')
                                    ->label('Atualizado em')
                                    ->content(fn ($record) => $record->updated_at->format('d/m/Y H:i')),
                            ]),
                    ]),

                Forms\Components\Section::make('Boleto')
                    ->description('Dados lidos do PDF. Use “Enviar boleto PDF” no topo para cadastrar ou atualizar.')
                    ->visible(fn (?Transaction $record): bool => $record?->hasBoleto() ?? false)
                    ->schema([
                        Forms\Components\Placeholder::make('boleto_beneficiary')
                            ->label('Beneficiário')
                            ->content(fn (?Transaction $record): string => $record?->boleto?->beneficiary ?: '—'),
                        Forms\Components\Placeholder::make('boleto_amount')
                            ->label('Valor lido')
                            ->content(fn (?Transaction $record): string => 'R$ '.number_format(($record?->boleto?->amount ?? 0) / 100, 2, ',', '.')),
                        Forms\Components\Placeholder::make('boleto_due')
                            ->label('Vencimento lido')
                            ->content(fn (?Transaction $record): string => $record?->boleto?->due_date?->format('d/m/Y') ?: '—'),
                        Forms\Components\Placeholder::make('boleto_line')
                            ->label('Linha digitável')
                            ->content(fn (?Transaction $record): string => $record?->boleto?->formattedDigitableLine() ?: '—')
                            ->columnSpanFull(),
                        Forms\Components\Placeholder::make('boleto_document')
                            ->label('Documento')
                            ->content(fn (?Transaction $record): string => $record?->boleto?->document_number ?: '—'),
                        Forms\Components\Placeholder::make('boleto_our_number')
                            ->label('Nosso número')
                            ->content(fn (?Transaction $record): string => $record?->boleto?->our_number ?: '—'),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Anexo')
                    ->schema([
                        NativeFileUpload::make('attachment')
                            ->label('Anexo')
                            ->disk(\App\Support\PrivateAttachments::disk())
                            ->directory('transactions')
                            ->visibility('private')
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png']),

                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        $livewire = $table->getLivewire();

        return $table
            ->defaultSort(
                fn (Builder $query, string $direction): Builder => $query->orderByRaw(
                    Transaction::dueDateExpression() . ' ' . ($direction === 'desc' ? 'DESC' : 'ASC')
                ),
                'asc',
            )
            ->defaultGroup('due_date')
            ->striped()
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['category', 'account', 'creditCardPurchases', 'creditCardStatement', 'payslip.items', 'boleto'])
                ->withCount('creditCardPurchases')
                ->orderByRaw(Transaction::dueDateExpression() . ' ASC')
                ->orderByRaw("case when transaction_type = 'income' then 0 else 1 end")
                ->orderBy('created_at'))
            ->columns(
                $livewire->isGridLayout()
                    ? static::getGridTableColumns()
                    : static::getTableColumns()
            )
            ->contentGrid(
                fn () => $livewire->isListLayout()
                    ? null
                    : [
                        'md' => 2,
                        'lg' => 3,
                        'xl' => 3,
                    ]
            )
            ->filters([
                Tables\Filters\Filter::make('date')
                    ->label('Mes')
                    ->form([
                        Forms\Components\Select::make('monthReference')
                            ->label('Mes de referencia')
                            ->native(false)
                            ->searchable()
                            ->placeholder('Selecione um mes')
                            ->options(
                                collect(range(-12, 24))
                                    ->mapWithKeys(function (int $offset): array {
                                        $month = Carbon::now()->startOfMonth()->addMonths($offset);

                                        return [$month->format('Y-m') => $month->format('m/Y')];
                                    })
                                    ->prepend('Todos', 'all')
                                    ->toArray()
                            )
                            ->default(now()->format('Y-m'))
                            ->live(),
                    ])
                    ->columns(1)
                    ->query(function (Builder $query, array $data): Builder {
                        $monthReference = $data['monthReference'] ?? null;

                        // Backward compatibility for previously persisted filter URLs.
                        if (blank($monthReference) && filled($data['startDate'] ?? null)) {
                            $monthReference = Carbon::parse($data['startDate'])->format('Y-m');
                        }

                        if (blank($monthReference) || $monthReference === 'all') {
                            return $query;
                        }

                        $baseDate = static::resolveMonthReference($monthReference);

                        if (is_null($baseDate)) {
                            return $query;
                        }

                        return $query->forDuePeriod(
                            $baseDate->copy()->startOfMonth()->toDateString(),
                            $baseDate->copy()->endOfMonth()->toDateString(),
                        );
                    })
                    ->indicateUsing(function (array $data): ?string {
                        $monthReference = $data['monthReference'] ?? null;

                        if (blank($monthReference) && filled($data['startDate'] ?? null)) {
                            $monthReference = Carbon::parse($data['startDate'])->format('Y-m');
                        }

                        if (blank($monthReference) || $monthReference === 'all') {
                            return 'Mes: Todos';
                        }

                        $baseDate = static::resolveMonthReference($monthReference);

                        if (is_null($baseDate)) {
                            return null;
                        }

                        return 'Mes: ' . $baseDate->format('m/Y');
                    }),

                Tables\Filters\SelectFilter::make('category_id')
                    ->label('Categorias')
                    ->relationship(name: 'category', titleAttribute: 'name')
                    ->multiple()
                    ->preload(),

                Tables\Filters\SelectFilter::make('account_id')
                    ->label('Contas')
                    ->relationship(name: 'account', titleAttribute: 'name')
                    ->multiple()
                    ->preload(),

                Tables\Filters\Filter::make('finished')
                    ->label('Finalizada')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->where('finished', true)),
            ])
            ->groups([
                Tables\Grouping\Group::make('due_date')
                    ->label('Vencimento')
                    ->getTitleFromRecordUsing(fn (Transaction $record): ?string => $record->displayDueDate()?->format('d/m/Y'))
                    ->getKeyFromRecordUsing(fn (Transaction $record): ?string => $record->displayDueDate()?->toDateString())
                    ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query->orderByRaw(
                        Transaction::dueDateExpression() . ' ' . ($direction === 'desc' ? 'DESC' : 'ASC')
                    )),
                Tables\Grouping\Group::make('category_id')
                    ->label('Categoria')
                    ->getTitleFromRecordUsing(fn (Transaction $record): ?string => $record->category?->name),
                Tables\Grouping\Group::make('account_id')
                    ->label('Conta')
                    ->getTitleFromRecordUsing(fn (Transaction $record): ?string => $record->account?->name),
            ])
            ->actionsAlignment('right')
            ->actions([
                Tables\Actions\Action::make('uploadStatement')
                    ->label('Enviar fatura')
                    ->icon('heroicon-m-document-arrow-up')
                    ->color('info')
                    ->iconButton()
                    ->tooltip('Enviar fatura')
                    ->visible(fn (Transaction $record): bool => financas_user_can(PlanFeature::CREDIT_CARD_PDF)
                        && $record->isCreditCardBill()
                        && ! $record->hasCreditCardStatement())
                    ->url(fn (Transaction $record): string => static::getUrl('uploadStatement', ['record' => $record])),
                Tables\Actions\Action::make('uploadPayslip')
                    ->label('Enviar contracheque')
                    ->icon('heroicon-m-document-currency-dollar')
                    ->color('success')
                    ->iconButton()
                    ->tooltip('Enviar contracheque')
                    ->visible(fn (Transaction $record): bool => financas_user_can(PlanFeature::PAYSLIP_PDF)
                        && $record->isPayslip()
                        && ! $record->hasPayslip())
                    ->url(fn (Transaction $record): string => static::getUrl('uploadPayslip', ['record' => $record])),
                Tables\Actions\Action::make('uploadBoleto')
                    ->label(fn (Transaction $record): string => $record->hasBoleto() ? 'Atualizar boleto' : 'Enviar boleto')
                    ->icon('heroicon-m-qr-code')
                    ->color('warning')
                    ->iconButton()
                    ->tooltip(fn (Transaction $record): string => $record->hasBoleto() ? 'Atualizar boleto' : 'Enviar boleto')
                    ->visible(fn (Transaction $record): bool => financas_user_can(PlanFeature::BOLETO_PDF)
                        && $record->isExpense())
                    ->url(fn (Transaction $record): string => static::getUrl('uploadBoleto', ['record' => $record])),
                Tables\Actions\Action::make('statement')
                    ->label('Gastos')
                    ->icon('heroicon-m-receipt-percent')
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Gastos da fatura')
                    ->url(fn (Transaction $record): string => static::getUrl('statement', ['record' => $record]))
                    ->visible(fn (Transaction $record): bool => $record->hasCreditCardStatement()),
                Tables\Actions\ViewAction::make()
                    ->label('Visualizar')
                    ->iconButton()
                    ->tooltip('Visualizar'),
                Tables\Actions\EditAction::make()
                    ->label('Editar')
                    ->iconButton()
                    ->tooltip('Editar'),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
                Tables\Actions\ExportBulkAction::make()
                    ->label('Exportar')
                    ->visible(fn (): bool => financas_user_can(PlanFeature::EXPORT_TRANSACTIONS))
                    ->exporter(TransactionExporter::class)
                    ->icon('heroicon-s-document-arrow-up')
                    ->color('primary'),
            ])
            ->headerActions([
                Tables\Actions\Action::make('uploadBoleto')
                    ->label('Enviar boleto')
                    ->icon('heroicon-m-qr-code')
                    ->color('warning')
                    ->visible(fn (): bool => financas_user_can(PlanFeature::BOLETO_PDF))
                    ->url(fn (): string => static::getUrl('uploadBoleto')),
                Tables\Actions\CreateAction::make()
                    ->mutateFormDataUsing(function (array $data): array {
                        $dueDate = static::normalizeDateInput($data['due_date'] ?? ($data['date'] ?? null));
                        $data['due_date'] = $dueDate;
                        $data['date'] = $dueDate;

                        if (!($data['finished'] ?? false)) {
                            $data['payment_date'] = null;
                        } else {
                            $data['payment_date'] = static::normalizeDateInput($data['payment_date'] ?? $dueDate) ?? $dueDate;
                        }

                        unset($data['recurrence_months'], $data['fixed_amount_recurrence']);

                        return static::normalizeInvestmentId($data);
                    }),
            ]);
    }

    public static function shouldLinkInvestment(mixed $categoryId): bool
    {
        return Category::isInvestmentsId($categoryId)
            && financas_user_can(PlanFeature::INVESTMENTS);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeInvestmentId(array $data): array
    {
        if (!Category::isInvestmentsId($data['category_id'] ?? null)) {
            $data['investment_id'] = null;

            return $data;
        }

        if (array_key_exists('investment_id', $data) && blank($data['investment_id'])) {
            $data['investment_id'] = null;
        }

        return $data;
    }

    /**
     * @return array<string, string>
     */
    public static function investmentOptions(): array
    {
        return Investment::query()
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Investment $investment): array => [
                $investment->getKey() => $investment->name
                    . (filled($investment->institution) ? ' · ' . $investment->institution : '')
                    . ' · R$ ' . number_format($investment->amount / 100, 2, ',', '.'),
            ])
            ->all();
    }

    public static function getGridTableColumns(): array
    {
        return [
            Tables\Columns\Layout\Stack::make([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\TextColumn::make('due_date')
                        ->label('Vencimento')
                        ->getStateUsing(fn (Transaction $record) => $record->displayDueDate())
                        ->date('d/m/Y')
                        ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw(
                            Transaction::dueDateExpression() . ' ' . ($direction === 'desc' ? 'DESC' : 'ASC')
                        ))
                        ->badge()
                        ->color('gray'),
                    Tables\Columns\TextColumn::make('transaction_type')
                        ->label('Tipo')
                        ->badge()
                        ->iconPosition(IconPosition::After)
                        ->grow(false),
                ]),

                Tables\Columns\TextColumn::make('payment_date')
                    ->label('Pagamento')
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->sortable()
                    ->badge()
                    ->color('gray'),

                static::getDescriptionColumn(),

                Tables\Columns\Layout\Split::make([
                    Tables\Columns\TextColumn::make('category.name')
                        ->label('Categoria')
                        ->searchable()
                        ->badge()
                        ->icon(fn (Transaction $record): ?string => $record->category?->icon)
                        ->color(fn (Transaction $record) => $record->category?->color
                            ? Color::hex($record->category->color)
                            : 'gray'),
                    Tables\Columns\TextColumn::make('account.name')
                        ->label('Conta')
                        ->searchable()
                        ->color('gray')
                        ->icon('heroicon-m-wallet')
                        ->grow(false),
                ]),

                Tables\Columns\Layout\Split::make([
                    MoneyColumn::make('amount')
                        ->label('Total')
                        ->sortable()
                        ->weight(FontWeight::Bold)
                        ->size(TextColumnSize::Large)
                        ->color(fn (Transaction $record): string => match ($record->transaction_type) {
                            TransactionType::Income => 'success',
                            TransactionType::Expense => 'danger',
                            default => 'gray',
                        }),
                    Tables\Columns\IconColumn::make('finished')
                        ->label('Finalizada')
                        ->boolean()
                        ->trueIcon('heroicon-m-check-circle')
                        ->falseIcon('heroicon-m-clock')
                        ->trueColor('success')
                        ->falseColor('warning')
                        ->grow(false),
                ]),
            ])->space(3),
        ];
    }

    public static function getTableColumns(): array
    {
        return [
            Tables\Columns\ToggleColumn::make('finished')
                ->label('Finalizada')
                ->alignCenter()
                ->updateStateUsing(function (Transaction $record, bool $state): bool {
                    $record->finished = $state;
                    $record->payment_date = $state
                        ? ($record->payment_date ?? now()->toDateString())
                        : null;
                    $record->save();

                    return $state;
                }),
            Tables\Columns\TextColumn::make('due_date')
                ->label('Vencimento')
                ->getStateUsing(fn (Transaction $record) => $record->displayDueDate())
                ->date('d/m/Y')
                ->badge()
                ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw(
                    Transaction::dueDateExpression() . ' ' . ($direction === 'desc' ? 'DESC' : 'ASC')
                )),
            Tables\Columns\TextColumn::make('payment_date')
                ->label('Pagamento')
                ->date('d/m/Y')
                ->placeholder('—')
                ->badge()
                ->color('gray')
                ->sortable()
                ->visibleFrom('md'),
            Tables\Columns\TextColumn::make('description')
                ->label('Descrição')
                ->searchable()
                ->weight(FontWeight::Medium)
                ->wrap()
                ->limit(48)
                ->getStateUsing(fn (Transaction $record): string => $record->displayTitle())
                ->tooltip(fn (Transaction $record): string => $record->displayTitle())
                ->description(fn (Transaction $record): ?string => $record->account?->name),
            Tables\Columns\TextColumn::make('category.name')
                ->label('Categoria')
                ->searchable()
                ->badge()
                ->icon(fn (Transaction $record): ?string => $record->category?->icon)
                ->color(fn (Transaction $record) => $record->category?->color
                    ? Color::hex($record->category->color)
                    : 'gray')
                ->toggleable()
                ->visibleFrom('md'),
            Tables\Columns\TextColumn::make('transaction_type')
                ->label('Tipo')
                ->badge()
                ->iconPosition(IconPosition::After)
                ->alignCenter()
                ->toggleable()
                ->visibleFrom('lg'),
            Tables\Columns\TextColumn::make('account.name')
                ->label('Conta')
                ->searchable()
                ->toggleable(isToggledHiddenByDefault: true),
            MoneyColumn::make('amount')
                ->label('Total')
                ->sortable()
                ->alignEnd()
                ->weight(FontWeight::SemiBold)
                ->color(fn (Transaction $record): string => match ($record->transaction_type) {
                    TransactionType::Income => 'success',
                    TransactionType::Expense => 'danger',
                    default => 'gray',
                }),
            Tables\Columns\TextColumn::make('created_at')
                ->label('Criado em')
                ->dateTime('d/m/Y H:i')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('updated_at')
                ->label('Atualizado em')
                ->dateTime('d/m/Y H:i')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    public static function getDescriptionColumn(): Tables\Columns\ViewColumn
    {
        return Tables\Columns\ViewColumn::make('description')
            ->label('Descrição')
            ->searchable()
            ->view('filament.tables.columns.transaction-description');
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTransactions::route('/'),
            'create' => Pages\CreateTransaction::route('/create'),
            'uploadStatement' => Pages\UploadCreditCardStatement::route('/{record}/enviar-fatura'),
            'uploadPayslip' => Pages\UploadPayslip::route('/{record}/enviar-contracheque'),
            'uploadBoleto' => Pages\UploadBoleto::route('/enviar-boleto/{record?}'),
            'view' => Pages\ViewTransaction::route('/{record}'),
            'statement' => Pages\ListCreditCardPurchases::route('/{record}/fatura'),
            'edit' => Pages\EditTransaction::route('/{record}/edit'),
        ];
    }

    public static function getWidgets(): array
    {
        return [
            Widgets\TransactionsOverview::class,
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::count();
    }

    public static function acceptsCreditCardStatement(mixed $categoryId, mixed $description): bool
    {
        if (!is_string($categoryId) || $categoryId === '') {
            return false;
        }

        $category = Category::query()->find($categoryId);

        if (!$category?->isCreditCard()) {
            return false;
        }

        return !str((string) $description)->lower()->contains('adiantamento');
    }

    public static function normalizeDateInput(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->toDateString();
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $value, $matches)) {
            $day = (int) $matches[1];
            $month = (int) $matches[2];
            $year = (int) $matches[3];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches)) {
            $year = (int) $matches[1];
            $month = (int) $matches[2];
            $day = (int) $matches[3];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T\s]/', $value)) {
            // Eloquent/Filament serializam casts date como ISO (ex.: 2026-12-30T03:00:00.000000Z)
            try {
                return Carbon::parse($value)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        } else {
            return null;
        }

        if ($year < 1 || $month < 1 || $month > 12) {
            return null;
        }

        if (!checkdate($month, $day, $year)) {
            $day = max(1, min($day, cal_days_in_month(CAL_GREGORIAN, $month, $year)));
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private static function resolveMonthReference(mixed $value): ?Carbon
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})$/', $value, $matches)) {
            return Carbon::createFromDate((int) $matches[1], (int) $matches[2], 1);
        }

        if (preg_match('/^(\d{2})\/(\d{4})$/', $value, $matches)) {
            return Carbon::createFromDate((int) $matches[2], (int) $matches[1], 1);
        }

        return null;
    }
}
