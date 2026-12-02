<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_enabled')->default(true);
            $table->string('frequency', 32)->default('daily');
            $table->string('backup_time', 5)->default('02:00');
            $table->smallInteger('day_of_week')->default(5);
            $table->smallInteger('day_of_month')->default(1);
            $table->integer('retention_days')->default(30);
            $table->integer('max_backups')->default(30);
            $table->timestamp('last_backup_at')->nullable();
            $table->string('last_backup_status', 32)->nullable();
            $table->text('last_backup_message')->nullable();
            $table->string('last_backup_file')->nullable();
            $table->timestamps();
        });

        DB::table('backup_settings')->insert([
            'is_enabled' => true,
            'frequency' => 'daily',
            'backup_time' => '02:00',
            'day_of_week' => 5,
            'day_of_month' => 1,
            'retention_days' => 30,
            'max_backups' => 30,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_settings');
    }
};
