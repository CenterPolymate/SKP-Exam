<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * บันทึกการใช้งานชุดสำรอง (สำรองเอง / ดาวน์โหลด / ลบ) เพื่อตรวจย้อนหลังว่าใครเข้าถึงข้อมูลสำรอง
     */
    public function up(): void
    {
        Schema::create('backup_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 20); // run_manual | download | delete
            $table->string('set_name')->nullable();
            $table->string('file_name')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_audit_logs');
    }
};
