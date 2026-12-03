<?php

namespace App\Filament\Pages;

use App\Models\Expense;
use App\Models\FawryMachine;
use App\Models\FawryTransaction;
use App\Services\FawryService;
use App\Services\SafeBalanceService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class FawryManagement extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-cpu-chip';
    protected static ?string $navigationGroup = 'العمليات اليومية';
    protected static ?string $navigationLabel = 'ماكينات فوري';
    protected static ?string $title = 'إدارة ماكينات فوري';
    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.fawry-management';

    protected function getViewData(): array
    {
        $machines = FawryMachine::where('is_active', true)->orderBy('id')->get();

        return [
            'machines' => $machines,
            'totalCashout' => $machines->sum(fn (FawryMachine $m) => $m->cashout_balance),
            'totalMain' => $machines->sum(fn (FawryMachine $m) => $m->main_balance),
        ];
    }

    protected function getMachineOptionsWithBalance(string $wallet): array
    {
        $label = $wallet === 'cashout' ? 'كاش أوت' : 'رئيسي';

        return FawryMachine::where('is_active', true)
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (FawryMachine $m): array => [
                $m->id => "{$m->name} ({$label}: " . number_format($m->computeWalletBalance($wallet), 2) . ' ج.م)',
            ])
            ->all();
    }

    protected function getHeaderActions(): array
    {
        $canEdit = fn (): bool => auth()->user()?->canEdit() ?? false;

        return [
            Action::make('machineExpense')
                ->label('شحن كهرباء / مصروف من الماكينة')
                ->icon('heroicon-o-bolt')
                ->color('danger')
                ->visible($canEdit)
                ->form([
                    Forms\Components\Select::make('fawry_machine_id')
                        ->label('الماكينة')
                        ->options(fn () => $this->getMachineOptionsWithBalance('main'))
                        ->default(fn () => FawryMachine::where('code', 'reception')->value('id'))
                        ->required()
                        ->live(),

                    Forms\Components\Select::make('category')
                        ->label('التصنيف')
                        ->options([
                            'electricity' => 'شحن كهرباء',
                            'utilities' => 'مرافق',
                            'maintenance' => 'صيانة',
                            'operational' => 'مصروفات تشغيل',
                            'other' => 'أخرى',
                        ])
                        ->default('electricity')
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (?string $state, Forms\Set $set): void {
                            if ($state === 'electricity') {
                                $set('title', 'شحن كهرباء');
                            }
                        }),

                    Forms\Components\TextInput::make('title')
                        ->label('البيان / العنوان')
                        ->default('شحن كهرباء')
                        ->required()
                        ->maxLength(255),

                    Forms\Components\TextInput::make('amount')
                        ->label('المبلغ')
                        ->numeric()
                        ->minValue(0.01)
                        ->prefix('ج.م')
                        ->required(),

                    Forms\Components\DatePicker::make('expense_date')
                        ->label('التاريخ')
                        ->default(now())
                        ->required()
                        ->native(false),

                    Forms\Components\FileUpload::make('attachment_path')
                        ->label('إيصال / مرفق (اختياري)')
                        ->directory('capital-expenses')
                        ->acceptedFileTypes(['image/*', 'application/pdf'])
                        ->maxSize(5120),

                    Forms\Components\Textarea::make('notes')
                        ->label('ملاحظات')
                        ->rows(2),
                ])
                ->action(function (array $data): void {
                    try {
                        app(FawryService::class)->recordMachineExpense(
                            (int) $data['fawry_machine_id'],
                            (string) $data['category'],
                            (string) $data['title'],
                            (float) $data['amount'],
                            $data['expense_date'],
                            $data['attachment_path'] ?? null,
                            $data['notes'] ?? null,
                        );

                        Notification::make()
                            ->title('تم تسجيل المصروف وخصمه من الرصيد الرئيسي')
                            ->body('تمت إضافته أيضاً في سجل المصاريف والتقرير الشهري.')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('تعذر تسجيل المصروف')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('transferCashoutToMain')
                ->label('تحويل كاش أوت ← الرئيسي')
                ->icon('heroicon-o-arrows-right-left')
                ->color('success')
                ->visible($canEdit)
                ->form([
                    Forms\Components\Select::make('from_machine_id')
                        ->label('من كاش أوت ماكينة')
                        ->options(fn () => $this->getMachineOptionsWithBalance('cashout'))
                        ->default(fn () => FawryMachine::where('code', 'reception')->value('id'))
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn ($state, Forms\Set $set) => $set('to_machine_id', $state)),

                    Forms\Components\Select::make('to_machine_id')
                        ->label('إلى الرصيد الرئيسي لماكينة')
                        ->options(fn () => $this->getMachineOptionsWithBalance('main'))
                        ->default(fn () => FawryMachine::where('code', 'reception')->value('id'))
                        ->required(),

                    Forms\Components\TextInput::make('amount')
                        ->label('المبلغ')
                        ->numeric()
                        ->minValue(0.01)
                        ->prefix('ج.م')
                        ->required(),

                    Forms\Components\DatePicker::make('transaction_date')
                        ->label('التاريخ')
                        ->default(now())
                        ->required()
                        ->native(false),

                    Forms\Components\Textarea::make('notes')
                        ->label('ملاحظات')
                        ->rows(2),
                ])
                ->action(function (array $data): void {
                    try {
                        app(FawryService::class)->transferCashoutToMain(
                            (int) $data['from_machine_id'],
                            (int) $data['to_machine_id'],
                            (float) $data['amount'],
                            $data['transaction_date'],
                            $data['notes'] ?? null,
                        );

                        Notification::make()
                            ->title('تم التحويل إلى الرصيد الرئيسي بنجاح')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('فشل التحويل')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('topupMain')
                ->label('شحن الرصيد الرئيسي')
                ->icon('heroicon-o-plus-circle')
                ->color('warning')
                ->visible($canEdit)
                ->form([
                    Forms\Components\Select::make('machine_id')
                        ->label('الماكينة')
                        ->options(fn () => $this->getMachineOptionsWithBalance('main'))
                        ->default(fn () => FawryMachine::where('code', 'reception')->value('id'))
                        ->required(),

                    Forms\Components\Select::make('funding_source')
                        ->label('مصدر الشحن')
                        ->options(function () {
                            $safe = app(SafeBalanceService::class);
                            return [
                                'cash' => 'الخزنة النقدية (متاح: ' . number_format($safe->getCashBalance(), 2) . ' ج.م)',
                                'instapay' => 'إنستاباي (متاح: ' . number_format($safe->getInstapayBalance(), 2) . ' ج.م)',
                                'wallet' => 'محفظة إلكترونية (متاح: ' . number_format($safe->getWalletBalance(), 2) . ' ج.م)',
                                'external' => 'تمويل خارجي / رصيد افتتاحي',
                            ];
                        })
                        ->default('cash')
                        ->required(),

                    Forms\Components\TextInput::make('amount')
                        ->label('المبلغ')
                        ->numeric()
                        ->minValue(0.01)
                        ->prefix('ج.م')
                        ->required(),

                    Forms\Components\DatePicker::make('transaction_date')
                        ->label('التاريخ')
                        ->default(now())
                        ->required()
                        ->native(false),

                    Forms\Components\Textarea::make('notes')
                        ->label('ملاحظات')
                        ->rows(2),
                ])
                ->action(function (array $data): void {
                    try {
                        app(FawryService::class)->topupMainBalance(
                            (int) $data['machine_id'],
                            (float) $data['amount'],
                            (string) $data['funding_source'],
                            $data['transaction_date'],
                            $data['notes'] ?? null,
                        );

                        Notification::make()
                            ->title('تم شحن الرصيد الرئيسي بنجاح')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('فشل شحن الرصيد')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('withdrawCashout')
                ->label('تصفية كاش أوت للخزنة')
                ->icon('heroicon-o-banknotes')
                ->color('info')
                ->visible($canEdit)
                ->form([
                    Forms\Components\Select::make('machine_id')
                        ->label('من كاش أوت ماكينة')
                        ->options(fn () => $this->getMachineOptionsWithBalance('cashout'))
                        ->default(fn () => FawryMachine::where('code', 'reception')->value('id'))
                        ->required(),

                    Forms\Components\Select::make('destination')
                        ->label('تُضاف إلى')
                        ->options([
                            'cash' => 'الخزنة النقدية (كاش)',
                            'instapay' => 'إنستاباي',
                            'wallet' => 'محفظة إلكترونية',
                        ])
                        ->default('cash')
                        ->required(),

                    Forms\Components\TextInput::make('amount')
                        ->label('المبلغ')
                        ->numeric()
                        ->minValue(0.01)
                        ->prefix('ج.م')
                        ->required(),

                    Forms\Components\DatePicker::make('transaction_date')
                        ->label('التاريخ')
                        ->default(now())
                        ->required()
                        ->native(false),

                    Forms\Components\Textarea::make('notes')
                        ->label('ملاحظات')
                        ->rows(2),
                ])
                ->action(function (array $data): void {
                    try {
                        app(FawryService::class)->withdrawCashoutToSafe(
                            (int) $data['machine_id'],
                            (float) $data['amount'],
                            (string) $data['destination'],
                            $data['transaction_date'],
                            $data['notes'] ?? null,
                        );

                        Notification::make()
                            ->title('تمت تصفية الكاش أوت وإضافته للخزنة')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('فشل التصفية')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('transferMainBetweenMachines')
                ->label('تحويل رئيسي بين الماكينتين')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible($canEdit)
                ->form([
                    Forms\Components\Select::make('from_machine_id')
                        ->label('من الماكينة')
                        ->options(fn () => $this->getMachineOptionsWithBalance('main'))
                        ->default(fn () => FawryMachine::where('code', 'reception')->value('id'))
                        ->required(),

                    Forms\Components\Select::make('to_machine_id')
                        ->label('إلى الماكينة')
                        ->options(fn () => $this->getMachineOptionsWithBalance('main'))
                        ->default(fn () => FawryMachine::where('code', 'bar')->value('id'))
                        ->required(),

                    Forms\Components\TextInput::make('amount')
                        ->label('المبلغ')
                        ->numeric()
                        ->minValue(0.01)
                        ->prefix('ج.م')
                        ->required(),

                    Forms\Components\DatePicker::make('transaction_date')
                        ->label('التاريخ')
                        ->default(now())
                        ->required()
                        ->native(false),

                    Forms\Components\Textarea::make('notes')
                        ->label('ملاحظات')
                        ->rows(2),
                ])
                ->action(function (array $data): void {
                    try {
                        app(FawryService::class)->transferMainBetweenMachines(
                            (int) $data['from_machine_id'],
                            (int) $data['to_machine_id'],
                            (float) $data['amount'],
                            $data['transaction_date'],
                            $data['notes'] ?? null,
                        );

                        Notification::make()
                            ->title('تم التحويل بين الماكينتين بنجاح')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('فشل التحويل')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(FawryTransaction::query()->with('machine')->latest('transaction_date')->latest('id'))
            ->columns([
                Tables\Columns\TextColumn::make('transaction_date')
                    ->label('التاريخ')
                    ->date('Y-m-d')
                    ->sortable(),

                Tables\Columns\TextColumn::make('machine.name')
                    ->label('الماكينة')
                    ->sortable(),

                Tables\Columns\TextColumn::make('type')
                    ->label('النوع')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => FawryTransaction::typeLabels()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'collection', 'owner_deposit' => 'success',
                        'cashout_to_main' => 'info',
                        'cashout_withdraw', 'owner_withdrawal' => 'warning',
                        'main_topup', 'debt_payment' => 'primary',
                        'machine_expense', 'envelope_expense' => 'danger',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('wallet_type')
                    ->label('الرصيد')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => FawryTransaction::walletLabels()[$state] ?? $state)
                    ->color(fn (string $state): string => $state === 'main' ? 'primary' : 'warning'),

                Tables\Columns\TextColumn::make('direction')
                    ->label('الاتجاه')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'in' ? '↗️ وارد' : '↘️ صادر')
                    ->color(fn (string $state): string => $state === 'in' ? 'success' : 'danger'),

                Tables\Columns\TextColumn::make('amount')
                    ->label('المبلغ')
                    ->money('EGP')
                    ->sortable(),

                Tables\Columns\TextColumn::make('funding_source')
                    ->label('المصدر / الجهة')
                    ->formatStateUsing(fn (?string $state): string => $state ? (FawryTransaction::fundingSourceLabels()[$state] ?? $state) : '-')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('notes')
                    ->label('ملاحظات')
                    ->limit(40)
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('fawry_machine_id')
                    ->label('الماكينة')
                    ->options(fn () => FawryMachine::pluck('name', 'id')),

                Tables\Filters\SelectFilter::make('wallet_type')
                    ->label('الرصيد')
                    ->options(FawryTransaction::walletLabels()),

                Tables\Filters\SelectFilter::make('type')
                    ->label('النوع')
                    ->options(FawryTransaction::typeLabels()),

                Tables\Filters\Filter::make('date_range')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('من تاريخ'),
                        Forms\Components\DatePicker::make('until')->label('إلى تاريخ'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'], fn ($q, $d) => $q->where('transaction_date', '>=', $d))
                            ->when($data['until'], fn ($q, $d) => $q->where('transaction_date', '<=', $d));
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('deleteTransaction')
                    ->label('حذف')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (FawryTransaction $record): bool => (auth()->user()?->isOwnerAdmin() ?? false)
                        && ! in_array($record->type, ['collection', 'machine_expense', 'owner_deposit', 'owner_withdrawal', 'debt_payment', 'envelope_expense'], true))
                    ->action(function (FawryTransaction $record): void {
                        try {
                            app(FawryService::class)->deleteManualTransaction($record);
                            Notification::make()->title('تم حذف الحركة بنجاح')->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title('تعذر الحذف')->body($e->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->bulkActions([]);
    }
}
