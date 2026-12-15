<?php

namespace App\Console\Commands;

use App\Support\BackupManager;
use Illuminate\Console\Command;

class BackupPrune extends Command
{
    protected $signature = 'backup:prune';

    protected $description = 'ลบชุดสำรองที่เก่าเกินกำหนด (ชุดล่าสุดจะไม่ถูกลบ)';

    public function handle(BackupManager $backups): int
    {
        $deleted = $backups->prune();

        $this->info($deleted === [] ? 'ไม่มีชุดสำรองที่ต้องลบ' : 'ลบชุดสำรอง: '.implode(', ', $deleted));

        return self::SUCCESS;
    }
}
