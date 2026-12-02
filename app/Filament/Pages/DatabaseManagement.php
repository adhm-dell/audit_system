<?php

namespace App\Filament\Pages;

use App\Models\BackupSetting;
use App\Services\BackupService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Storage;
use Throwable;

class DatabaseManagement extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-circle-stack';
    protected static ?string $navigationGroup = 'الإدارة';
    protected static ?string $navigationLabel = 'إدارة قاعدة البيانات والنسخ';
    protected static ?string $title = 'إدارة قاعدة البيانات والنسخ الاحتياطي';
    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.database-management';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->isOwnerAdmin() ?? false;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $setting = BackupSetting::current();

        $this->form->fill([
            'is_enabled' => $setting->is_enabled,
            'frequency' => $setting->frequency,
            'backup_time' => $setting->backup_time,
            'day_of_week' => $setting->day_of_week,
            'day_of_month' => $setting->day_of_month,
            'retention_days' => $setting->retention_days,
            'max_backups' => $setting->max_backups,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('إعدادات النسخ الاحتياطي التلقائي')
                    ->description('يتم تشغيل النسخ الاحتياطي التلقائي عبر خدمة الـ Scheduler في الخلفية حسب الجدول المحدد هنا.')
                    ->icon('heroicon-o-clock')
                    ->columns(2)
                    ->schema([
                        Forms\Components\Toggle::make('is_enabled')
                            ->label('تفعيل النسخ الاحتياطي التلقائي')
                            ->helperText('عند التفعيل سيتم أخذ نسخ احتياطية تلقائية لقاعدة البيانات وفقاً للجدول المحدد.')
                            ->live()
                            ->columnSpanFull(),

                        Forms\Components\Select::make('frequency')
                            ->label('معدل التكرار')
                            ->options(BackupSetting::frequencyOptions())
                            ->required()
                            ->live()
                            ->disabled(fn (Forms\Get $get): bool => ! $get('is_enabled')),

                        Forms\Components\TextInput::make('backup_time')
                            ->label('وقت التنفيذ (بتوقيت القاهرة)')
                            ->type('time')
                            ->required(fn (Forms\Get $get): bool => in_array($get('frequency'), ['daily', 'weekly', 'monthly'], true))
                            ->visible(fn (Forms\Get $get): bool => in_array($get('frequency'), ['daily', 'weekly', 'monthly'], true))
                            ->disabled(fn (Forms\Get $get): bool => ! $get('is_enabled')),

                        Forms\Components\Select::make('day_of_week')
                            ->label('يوم التنفيذ الأسبوعي')
                            ->options(BackupSetting::dayOfWeekOptions())
                            ->required(fn (Forms\Get $get): bool => $get('frequency') === 'weekly')
                            ->visible(fn (Forms\Get $get): bool => $get('frequency') === 'weekly')
                            ->disabled(fn (Forms\Get $get): bool => ! $get('is_enabled')),

                        Forms\Components\Select::make('day_of_month')
                            ->label('يوم التنفيذ الشهري')
                            ->options(collect(range(1, 28))->mapWithKeys(fn (int $day): array => [$day => "يوم {$day}"])->all())
                            ->required(fn (Forms\Get $get): bool => $get('frequency') === 'monthly')
                            ->visible(fn (Forms\Get $get): bool => $get('frequency') === 'monthly')
                            ->disabled(fn (Forms\Get $get): bool => ! $get('is_enabled')),

                        Forms\Components\TextInput::make('retention_days')
                            ->label('مدة الاحتفاظ بالنسخ (بالأيام)')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(3650)
                            ->required()
                            ->helperText('حذف النسخ الأقدم من هذا العدد من الأيام تلقائياً'),

                        Forms\Components\TextInput::make('max_backups')
                            ->label('الحد الأقصى لعدد النسخ المحفوظة')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(500)
                            ->required()
                            ->helperText('الاحتفاظ بآخر N نسخة احتياطية كحد أقصى'),
                    ]),
            ])
            ->statePath('data');
    }

    public function saveSettings(): void
    {
        abort_unless(static::canAccess(), 403);

        $state = $this->form->getState();
        $setting = BackupSetting::current();

        $setting->update([
            'is_enabled' => (bool) ($state['is_enabled'] ?? false),
            'frequency' => $state['frequency'] ?? 'daily',
            'backup_time' => $state['backup_time'] ?? $setting->backup_time ?? '02:00',
            'day_of_week' => (int) ($state['day_of_week'] ?? $setting->day_of_week ?? 5),
            'day_of_month' => (int) ($state['day_of_month'] ?? $setting->day_of_month ?? 1),
            'retention_days' => (int) ($state['retention_days'] ?? 30),
            'max_backups' => (int) ($state['max_backups'] ?? 30),
        ]);

        app(BackupService::class)->cleanupOldBackups($setting->retention_days, $setting->max_backups);

        Notification::make()
            ->title('تم حفظ إعدادات النسخ الاحتياطي')
            ->body('سيتم تطبيق الجدول الجديد تلقائياً بواسطة الـ Scheduler.')
            ->success()
            ->send();
    }

    protected function getViewData(): array
    {
        $service = app(BackupService::class);
        $setting = BackupSetting::current();
        $connectionName = config('database.default');
        $connection = config("database.connections.{$connectionName}", []);

        return [
            'backups' => $service->listBackups(),
            'setting' => $setting,
            'dbDriver' => strtoupper((string) ($connection['driver'] ?? $connectionName)),
            'dbName' => (string) ($connection['database'] ?? '-'),
            'dbHost' => (string) ($connection['host'] ?? 'local'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createBackup')
                ->label('إنشاء نسخة احتياطية الآن')
                ->icon('heroicon-o-plus-circle')
                ->color('primary')
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);

                    try {
                        $result = app(BackupService::class)->createBackup('manual');

                        Notification::make()
                            ->title('تم إنشاء النسخة الاحتياطية بنجاح')
                            ->body("الملف: {$result['filename']}")
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('فشل إنشاء النسخة الاحتياطية')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('downloadBackupNow')
                ->label('تحميل نسخة احتياطية فورية')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->action(function () {
                    abort_unless(static::canAccess(), 403);

                    try {
                        $result = app(BackupService::class)->createBackup('manual');
                        return response()->download($result['path'], $result['filename']);
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('خطأ في إنشاء أو تحميل النسخة')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('restore')
                ->label('استعادة من ملف')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('استعادة قاعدة البيانات')
                ->modalDescription('تحذير: سيتم استبدال البيانات الحالية بالنسخة المرفوعة (وسيتم أخذ نسخة أمان قبل الاستعادة). الصيغ المدعومة: .dump, .sql, .sql.gz')
                ->form([
                    Forms\Components\FileUpload::make('database_file')
                        ->label('ملف النسخة الاحتياطية (.dump / .sql / .sql.gz)')
                        ->disk('local')
                        ->directory('temp-backups')
                        ->preserveFilenames()
                        ->maxSize(512000)
                        ->required(),
                ])
                ->action(function (array $data) {
                    abort_unless(static::canAccess(), 403);

                    $uploadedPath = Storage::disk('local')->path($data['database_file']);

                    try {
                        app(BackupService::class)->restoreBackup($uploadedPath);
                        @unlink($uploadedPath);

                        Notification::make()
                            ->title('تمت الاستعادة بنجاح')
                            ->body('تم استعادة قاعدة البيانات بنجاح. سيتم تحديث الصفحة.')
                            ->success()
                            ->send();

                        return redirect('/admin');
                    } catch (Throwable $e) {
                        @unlink($uploadedPath);

                        Notification::make()
                            ->title('خطأ في الاستعادة')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    public function restoreExistingAction(): Action
    {
        return Action::make('restoreExisting')
            ->label('استعادة')
            ->requiresConfirmation()
            ->modalHeading('تأكيد استعادة النسخة الاحتياطية')
            ->modalDescription(fn (array $arguments): string => 'هل أنت متأكد من استعادة النسخة (' . ($arguments['filename'] ?? '') . ')؟ سيتم أخذ نسخة أمان تلقائية للبيانات الحالية قبل الاستعادة.')
            ->color('warning')
            ->action(function (array $arguments) {
                abort_unless(static::canAccess(), 403);

                $filename = (string) ($arguments['filename'] ?? '');
                $service = app(BackupService::class);
                $path = $service->resolveBackupPath($filename);

                if (! $path) {
                    Notification::make()
                        ->title('خطأ')
                        ->body('ملف النسخة الاحتياطية غير موجود.')
                        ->danger()
                        ->send();
                    return;
                }

                try {
                    $service->restoreBackup($path);

                    Notification::make()
                        ->title('تمت الاستعادة بنجاح')
                        ->body("تمت استعادة النسخة: {$filename}")
                        ->success()
                        ->send();

                    return redirect('/admin');
                } catch (Throwable $e) {
                    Notification::make()
                        ->title('فشل الاستعادة')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public function deleteBackupAction(): Action
    {
        return Action::make('deleteBackup')
            ->label('حذف')
            ->requiresConfirmation()
            ->modalHeading('تأكيد حذف النسخة الاحتياطية')
            ->modalDescription(fn (array $arguments): string => 'هل أنت متأكد من حذف الملف (' . ($arguments['filename'] ?? '') . ') نهائياً؟')
            ->color('danger')
            ->action(function (array $arguments): void {
                abort_unless(static::canAccess(), 403);

                $filename = (string) ($arguments['filename'] ?? '');
                if (app(BackupService::class)->deleteBackup($filename)) {
                    Notification::make()
                        ->title('تم الحذف')
                        ->body("تم حذف النسخة: {$filename}")
                        ->success()
                        ->send();
                } else {
                    Notification::make()
                        ->title('خطأ')
                        ->body('تعذر حذف ملف النسخة الاحتياطية.')
                        ->danger()
                        ->send();
                }
            });
    }

    public function downloadAutoBackup(string $filename)
    {
        abort_unless(static::canAccess(), 403);

        $path = app(BackupService::class)->resolveBackupPath($filename);
        if ($path) {
            return response()->download($path, basename($path));
        }

        Notification::make()
            ->title('خطأ')
            ->body('ملف النسخة الاحتياطية غير موجود.')
            ->danger()
            ->send();
    }
}
