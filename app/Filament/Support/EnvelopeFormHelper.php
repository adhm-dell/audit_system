<?php

namespace App\Filament\Support;

use App\Models\Employee;
use Filament\Forms;
use Filament\Tables;

class EnvelopeFormHelper
{
    public static function adjustmentSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('العجز والزيادة')
            ->icon('heroicon-o-scale')
            ->description('في حالة وجود عجز يُخصم من صافي الخزنة (كاش أو شبكة)، وفي حالة الزيادة تُضاف تلقائياً إلى الخزنة.')
            ->columns(3)
            ->schema([
                Forms\Components\TextInput::make('shortage_amount')
                    ->label('قيمة العجز')
                    ->numeric()
                    ->minValue(0)
                    ->default(0)
                    ->prefix('ج.م')
                    ->live(onBlur: true),

                Forms\Components\Select::make('shortage_source')
                    ->label('مصدر العجز')
                    ->options([
                        'cash' => 'كاش',
                        'digital' => 'شبكة',
                    ])
                    ->default('cash')
                    ->required(fn (Forms\Get $get): bool => floatval($get('shortage_amount') ?? 0) > 0)
                    ->visible(fn (Forms\Get $get): bool => floatval($get('shortage_amount') ?? 0) > 0)
                    ->live(),

                Forms\Components\Select::make('shortage_employee_id')
                    ->label('خصم العجز على موظف (اختياري)')
                    ->options(fn () => Employee::orderBy('name')->pluck('name', 'id'))
                    ->searchable()
                    ->preload()
                    ->nullable()
                    ->placeholder('بدون تحديد موظف')
                    ->helperText('اختياري: عند اختيار موظف يتم تسجيل العجز تلقائياً كخصم عليه.')
                    ->visible(fn (Forms\Get $get): bool => floatval($get('shortage_amount') ?? 0) > 0),

                Forms\Components\TextInput::make('surplus_amount')
                    ->label('قيمة الزيادة')
                    ->numeric()
                    ->minValue(0)
                    ->default(0)
                    ->prefix('ج.م')
                    ->live(onBlur: true),

                Forms\Components\Select::make('surplus_source')
                    ->label('مصدر الزيادة')
                    ->options([
                        'cash' => 'كاش',
                        'digital' => 'شبكة',
                    ])
                    ->default('cash')
                    ->required(fn (Forms\Get $get): bool => floatval($get('surplus_amount') ?? 0) > 0)
                    ->visible(fn (Forms\Get $get): bool => floatval($get('surplus_amount') ?? 0) > 0)
                    ->live(),
            ]);
    }

    /**
     * @return array{cash: float, digital: float}
     */
    public static function computePreviewTotals(
        Forms\Get $get,
        float $expenses = 0,
        bool $expensesAlreadyDeducted = true,
        string $expensesPaidFrom = 'cash',
    ): array {
        $cash = floatval($get('cash_total') ?? 0);
        $digital = floatval($get('network_instapay_total') ?? 0)
            + floatval($get('network_wallet_total') ?? 0)
            + floatval($get('network_fawry_total') ?? 0);

        if (! $expensesAlreadyDeducted) {
            if ($expensesPaidFrom === 'cash') {
                $cash -= $expenses;
            } else {
                $digital -= $expenses;
            }
        }

        $shortage = floatval($get('shortage_amount') ?? 0);
        if ($shortage > 0) {
            if (($get('shortage_source') ?? 'cash') === 'digital') {
                $digital -= $shortage;
            } else {
                $cash -= $shortage;
            }
        }

        $surplus = floatval($get('surplus_amount') ?? 0);
        if ($surplus > 0) {
            if (($get('surplus_source') ?? 'cash') === 'digital') {
                $digital += $surplus;
            } else {
                $cash += $surplus;
            }
        }

        return [
            'cash' => round($cash, 2),
            'digital' => round($digital, 2),
        ];
    }

    /**
     * @return array<int, Tables\Columns\Column>
     */
    public static function adjustmentTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('shortage_amount')
                ->label('العجز')
                ->money('EGP')
                ->color(fn ($state): string => floatval($state ?? 0) > 0 ? 'danger' : 'gray')
                ->description(function ($record): ?string {
                    if (floatval($record->shortage_amount ?? 0) <= 0) {
                        return null;
                    }
                    $src = $record->shortage_source === 'digital' ? 'شبكة' : 'كاش';
                    $emp = $record->shortageEmployee?->name;

                    return $emp ? "{$src} — {$emp}" : $src;
                })
                ->sortable(),

            Tables\Columns\TextColumn::make('surplus_amount')
                ->label('الزيادة')
                ->money('EGP')
                ->color(fn ($state): string => floatval($state ?? 0) > 0 ? 'success' : 'gray')
                ->description(function ($record): ?string {
                    if (floatval($record->surplus_amount ?? 0) <= 0) {
                        return null;
                    }

                    return $record->surplus_source === 'digital' ? 'شبكة' : 'كاش';
                })
                ->sortable(),
        ];
    }
}
