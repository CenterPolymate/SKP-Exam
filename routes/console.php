<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// สำรองข้อมูลอัตโนมัติทุกคืน (เวลาไทย) — ต้องมี cron เรียก "php artisan schedule:run" ทุกนาที (ดู document/DEPLOYMENT_GUIDE.md)
Schedule::command('backup:run')
    ->dailyAt(config('backup.schedule_time'))
    ->timezone(config('backup.schedule_timezone'))
    ->withoutOverlapping(120)
    ->name('backup-nightly');

// บันทึกว่า cron ทำงานล่าสุดเมื่อไร ให้หน้า "สำรองข้อมูล" ของแอดมินตรวจได้ว่า cron ยังเดินอยู่ไหม
Schedule::call(fn () => Cache::forever('scheduler:last_heartbeat', now()->timestamp))
    ->everyMinute()
    ->name('scheduler-heartbeat');
