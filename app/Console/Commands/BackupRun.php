<?php

namespace App\Console\Commands;

use App\Support\BackupManager;
use Illuminate\Console\Command;
use Throwable;

class BackupRun extends Command
{
    protected $signature = 'backup:run {--manual : สำรองเอง (ชุดจะเก็บตามกติกาของ "สำรองเอง")}';

    protected $description = 'สำรองฐานข้อมูลและไฟล์แนบเป็นชุดใหม่ แล้วลบชุดเก่าตามกติกาการเก็บ';

    public function handle(BackupManager $backups): int
    {
        try {
            $set = $backups->run((bool) $this->option('manual'));
        } catch (Throwable $e) {
            $this->error('สำรองข้อมูลไม่สำเร็จ: '.$e->getMessage());
            report($e);

            return self::FAILURE;
        }

        $this->info('สำรองข้อมูลสำเร็จ: ชุด '.$set['name']);

        foreach ($set['files'] as $file) {
            $this->line(sprintf('  %s (%s)', $file['name'], number_format($file['size'] / 1048576, 2).' MB'));
        }

        return self::SUCCESS;
    }
}
