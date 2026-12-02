<x-filament-panels::page>
    <div class="space-y-6">
        {{-- Status Summary --}}
        <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
            <x-filament::section>
                <div class="text-xs text-gray-500 dark:text-gray-400">محرك قاعدة البيانات</div>
                <div class="mt-1 text-lg font-bold text-primary-600 dark:text-primary-400">{{ $dbDriver }}</div>
                <div class="mt-1 text-xs text-gray-500">{{ $dbHost }} / {{ $dbName }}</div>
            </x-filament::section>

            <x-filament::section>
                <div class="text-xs text-gray-500 dark:text-gray-400">حالة النسخ التلقائي</div>
                <div class="mt-1 text-lg font-bold {{ $setting->is_enabled ? 'text-success-600 dark:text-success-400' : 'text-gray-500' }}">
                    {{ $setting->is_enabled ? 'مفعّل' : 'متوقف' }}
                </div>
                <div class="mt-1 text-xs text-gray-500">
                    {{ \App\Models\BackupSetting::frequencyOptions()[$setting->frequency] ?? $setting->frequency }}
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="text-xs text-gray-500 dark:text-gray-400">آخر نسخة احتياطية</div>
                <div class="mt-1 text-sm font-bold {{ $setting->last_backup_status === 'failed' ? 'text-danger-600 dark:text-danger-400' : 'text-gray-900 dark:text-white' }}">
                    {{ $setting->last_backup_at ? $setting->last_backup_at->format('Y-m-d H:i') : 'لم يتم التنفيذ بعد' }}
                </div>
                @if ($setting->last_backup_status)
                    <div class="mt-1 text-xs {{ $setting->last_backup_status === 'success' ? 'text-success-600' : 'text-danger-600' }}">
                        {{ $setting->last_backup_status === 'success' ? 'نجحت العملية' : 'فشلت العملية' }}
                    </div>
                @endif
            </x-filament::section>

            <x-filament::section>
                <div class="text-xs text-gray-500 dark:text-gray-400">النسخ المتاحة</div>
                <div class="mt-1 text-lg font-bold text-gray-900 dark:text-white">{{ count($backups) }}</div>
                <div class="mt-1 text-xs text-gray-500">
                    الحد الأقصى: {{ $setting->max_backups }} نسخة / {{ $setting->retention_days }} يوم
                </div>
            </x-filament::section>
        </div>

        @if ($setting->last_backup_status === 'failed' && $setting->last_backup_message)
            <x-filament::section icon="heroicon-o-exclamation-triangle" heading="تفاصيل آخر خطأ في النسخ الاحتياطي">
                <p class="text-sm text-danger-600 dark:text-danger-400">{{ $setting->last_backup_message }}</p>
            </x-filament::section>
        @endif

        {{-- Auto Backup Settings Form --}}
        <form wire:submit="saveSettings" class="space-y-4">
            {{ $this->form }}

            <div>
                <x-filament::button type="submit" icon="heroicon-o-check">
                    حفظ إعدادات النسخ الاحتياطي
                </x-filament::button>
            </div>
        </form>

        {{-- Backups Table --}}
        <x-filament::section icon="heroicon-o-archive-box" heading="النسخ الاحتياطية المحفوظة">
            <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">
                يتم حفظ النسخ في وحدة التخزين الدائمة داخل Docker (<code>storage/app/private/backups</code>) ويمكنك تحميلها أو استعادتها أو حذفها من هنا.
            </p>

            @if (count($backups) > 0)
                <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                    <table class="w-full text-right text-sm">
                        <thead class="bg-gray-50 text-gray-700 dark:bg-gray-800 dark:text-gray-300">
                            <tr>
                                <th class="px-4 py-3">اسم الملف</th>
                                <th class="px-4 py-3">النوع</th>
                                <th class="px-4 py-3">الصيغة</th>
                                <th class="px-4 py-3">التاريخ</th>
                                <th class="px-4 py-3">الحجم</th>
                                <th class="px-4 py-3">إجراءات</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            @foreach ($backups as $backup)
                                <tr class="bg-white dark:bg-gray-900">
                                    <td class="px-4 py-3 font-mono text-xs font-medium">{{ $backup['name'] }}</td>
                                    <td class="px-4 py-3 text-gray-600 dark:text-gray-300">{{ $backup['type'] }}</td>
                                    <td class="px-4 py-3 text-gray-500">{{ $backup['format'] }}</td>
                                    <td class="px-4 py-3 text-gray-500">{{ $backup['date'] }}</td>
                                    <td class="px-4 py-3 text-gray-500">{{ $backup['size'] }}</td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-3">
                                            <button
                                                wire:click="downloadAutoBackup({{ \Illuminate\Support\Js::from($backup['name']) }})"
                                                type="button"
                                                class="font-semibold text-primary-600 hover:text-primary-800 dark:text-primary-400"
                                            >
                                                تحميل
                                            </button>

                                            @if ($backup['format'] !== 'SQLITE')
                                                <button
                                                    wire:click="mountAction('restoreExisting', {{ \Illuminate\Support\Js::from(['filename' => $backup['name']]) }})"
                                                    type="button"
                                                    class="font-semibold text-warning-600 hover:text-warning-800 dark:text-warning-400"
                                                >
                                                    استعادة
                                                </button>
                                            @endif

                                            <button
                                                wire:click="mountAction('deleteBackup', {{ \Illuminate\Support\Js::from(['filename' => $backup['name']]) }})"
                                                type="button"
                                                class="font-semibold text-danger-600 hover:text-danger-800 dark:text-danger-400"
                                            >
                                                حذف
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400">لا توجد نسخ احتياطية محفوظة حتى الآن.</p>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
