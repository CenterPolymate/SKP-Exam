<?php

namespace App\Http\Controllers;

use App\Models\BackupAuditLog;
use App\Support\BackupManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * ดาวน์โหลดไฟล์สำรอง (ไฟล์ไบนารี จึงใช้ controller ได้ตามกฎของโปรเจกต์)
 * route ต้องผ่าน auth + admin + password.confirm และทุกครั้งที่ดาวน์โหลดจะถูกบันทึกลง backup_audit_logs
 */
class BackupDownloadController extends Controller
{
    public function __invoke(Request $request, BackupManager $backups, string $set, string $file): BinaryFileResponse
    {
        $path = $backups->filePath($set, $file);

        abort_if($path === null, 404);

        BackupAuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'download',
            'set_name' => $set,
            'file_name' => $file,
            'ip_address' => $request->ip(),
        ]);

        return response()->download($path, $file);
    }
}
