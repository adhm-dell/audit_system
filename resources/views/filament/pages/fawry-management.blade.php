<x-filament-panels::page>
    <div class="space-y-6">
        {{-- Summary across both machines --}}
        <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
            <x-filament::section>
                <div class="text-xs text-gray-500 dark:text-gray-400">إجمالي الكاش أوت (جميع الماكينات)</div>
                <div class="mt-1 text-2xl font-bold text-warning-600 dark:text-warning-400">
                    {{ number_format($totalCashout, 2) }} ج.م
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="text-xs text-gray-500 dark:text-gray-400">إجمالي الرصيد الرئيسي (للشحن والمصاريف)</div>
                <div class="mt-1 text-2xl font-bold text-primary-600 dark:text-primary-400">
                    {{ number_format($totalMain, 2) }} ج.م
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="text-xs text-gray-500 dark:text-gray-400">إجمالي أرصدة فوري الكلي</div>
                <div class="mt-1 text-2xl font-bold text-success-600 dark:text-success-400">
                    {{ number_format($totalCashout + $totalMain, 2) }} ج.م
                </div>
            </x-filament::section>
        </div>

        {{-- Per-Machine Balances --}}
        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
            @foreach ($machines as $machine)
                <x-filament::section icon="heroicon-o-cpu-chip" :heading="$machine->name">
                    <div class="space-y-3">
                        <div class="flex items-center justify-between border-b border-gray-100 pb-2 dark:border-gray-800">
                            <span class="text-sm text-gray-500 dark:text-gray-400">رصيد الكاش أوت (تحصيلات العملاء)</span>
                            <span class="text-lg font-bold text-warning-600 dark:text-warning-400">
                                {{ number_format($machine->cashout_balance, 2) }} ج.م
                            </span>
                        </div>
                        <div class="flex items-center justify-between border-b border-gray-100 pb-2 dark:border-gray-800">
                            <span class="text-sm text-gray-500 dark:text-gray-400">الرصيد الرئيسي (شحن كهرباء / مصاريف)</span>
                            <span class="text-lg font-bold text-primary-600 dark:text-primary-400">
                                {{ number_format($machine->main_balance, 2) }} ج.م
                            </span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span class="text-sm font-medium text-gray-700 dark:text-gray-300">إجمالي الماكينة</span>
                            <span class="text-lg font-bold text-success-600 dark:text-success-400">
                                {{ number_format($machine->total_balance, 2) }} ج.م
                            </span>
                        </div>
                    </div>
                </x-filament::section>
            @endforeach
        </div>

        {{-- Transactions History Table --}}
        <x-filament::section icon="heroicon-o-list-bullet" heading="سجل حركات ماكينات فوري">
            {{ $this->table }}
        </x-filament::section>
    </div>
</x-filament-panels::page>
