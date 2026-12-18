<?php

namespace App\Support;

use CallbackFilterIterator;
use FilesystemIterator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Phar;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * สำรองข้อมูลของระบบเป็น "ชุด" ละ 2 ไฟล์ (ฐานข้อมูล + ไฟล์แนบ) เก็บใต้ config('backup.path')
 *
 *   {path}/20261215_020000/          ← ชุดอัตโนมัติ
 *   {path}/20261215_032234_manual/   ← ชุดที่แอดมินกดสำรองเอง
 *       db_<ชุด>.sql.gz              ← MySQL/MariaDB (SQLite จะเป็น .sqlite.gz)
 *       files_<ชุด>.tar.gz           ← ไฟล์แนบผู้สมัคร/คำตอบสอบ/รูปข้อสอบ
 */
class BackupManager
{
    public const SET_PATTERN = '/^\d{8}_\d{6}(_manual)?$/';

    public const FILE_PATTERN = '/^(db|files)_\d{8}_\d{6}(_manual)?\.(sql\.gz|sqlite\.gz|tar\.gz)$/';

    public function root(): string
    {
        return rtrim(str_replace('\\', '/', (string) config('backup.path')), '/');
    }

    /**
     * สำรองข้อมูลหนึ่งชุด แล้วลบชุดเก่าตามกติกาการเก็บ
     *
     * @return array<string, mixed> ข้อมูลชุดที่สร้าง (รูปแบบเดียวกับ sets())
     */
    public function run(bool $manual = false): array
    {
        $name = now()->format('Ymd_His').($manual ? '_manual' : '');
        $dir = $this->root().'/'.$name;

        File::ensureDirectoryExists($dir, 0775);

        try {
            $this->dumpDatabase($dir, $name);
            $this->archiveFiles($dir, $name);
        } catch (Throwable $e) {
            // ไม่เก็บชุดที่สำรองไม่สมบูรณ์ไว้ (กันเข้าใจผิดว่ากู้คืนได้)
            File::deleteDirectory($dir);

            throw $e;
        }

        $this->prune();

        return $this->find($name) ?? throw new RuntimeException('สร้างชุดสำรองแล้วแต่หาไม่พบ');
    }

    /**
     * ชุดสำรองทั้งหมด เรียงใหม่สุดก่อน
     *
     * @return list<array{name: string, type: string, created_at: Carbon, files: list<array{name: string, kind: string, size: int, modified_at: Carbon}>}>
     */
    public function sets(): array
    {
        if (! is_dir($this->root())) {
            return [];
        }

        $sets = [];

        foreach (scandir($this->root()) ?: [] as $entry) {
            if (! preg_match(self::SET_PATTERN, $entry) || ! is_dir($this->root().'/'.$entry)) {
                continue;
            }

            $files = [];
            foreach (scandir($this->root().'/'.$entry) ?: [] as $file) {
                if (! preg_match(self::FILE_PATTERN, $file)) {
                    continue;
                }

                $path = $this->root().'/'.$entry.'/'.$file;
                $files[] = [
                    'name' => $file,
                    'kind' => str_starts_with($file, 'db_') ? 'database' : 'files',
                    'size' => (int) filesize($path),
                    'modified_at' => Carbon::createFromTimestamp(filemtime($path), config('app.timezone')),
                ];
            }

            usort($files, fn ($a, $b) => strcmp($a['kind'], $b['kind']));

            $sets[] = [
                'name' => $entry,
                'type' => str_ends_with($entry, '_manual') ? 'manual' : 'auto',
                'created_at' => Carbon::createFromFormat('Ymd_His', substr($entry, 0, 15)),
                'files' => $files,
            ];
        }

        usort($sets, fn ($a, $b) => strcmp($b['name'], $a['name']));

        return $sets;
    }

    /** @return array<string, mixed>|null */
    public function find(string $set): ?array
    {
        foreach ($this->sets() as $candidate) {
            if ($candidate['name'] === $set) {
                return $candidate;
            }
        }

        return null;
    }

    public function latestSetName(): ?string
    {
        return $this->sets()[0]['name'] ?? null;
    }

    /**
     * ไฟล์สำรองของชุดตามประเภท (database | files) หรือ null ถ้าไม่ถูกต้อง/ไม่มีไฟล์
     * ชื่อไฟล์มาจากการสแกนโฟลเดอร์ของชุดและตรวจรูปแบบแล้ว ไม่รับชื่อไฟล์จากผู้ใช้ (กัน path traversal)
     *
     * @return array{path: string, name: string}|null
     */
    public function fileOfKind(string $set, string $kind): ?array
    {
        foreach ($this->find($set)['files'] ?? [] as $file) {
            if ($file['kind'] === $kind) {
                return ['path' => $this->root().'/'.$set.'/'.$file['name'], 'name' => $file['name']];
            }
        }

        return null;
    }

    /** ลบทั้งชุด — ไม่อนุญาตให้ลบชุดล่าสุด */
    public function delete(string $set): void
    {
        if (! preg_match(self::SET_PATTERN, $set) || ! is_dir($this->root().'/'.$set)) {
            throw new RuntimeException('ไม่พบชุดสำรองนี้');
        }

        if ($set === $this->latestSetName()) {
            throw new RuntimeException('ลบชุดสำรองล่าสุดไม่ได้ เพื่อให้มีชุดสำรองเหลืออย่างน้อยหนึ่งชุดเสมอ');
        }

        File::deleteDirectory($this->root().'/'.$set);
    }

    /** ลบชุดเก่าตามกติกา: อัตโนมัติเกินกำหนดวัน, สำรองเองเกินจำนวนชุด (ชุดล่าสุดไม่ถูกลบ) @return list<string> ชื่อชุดที่ลบ */
    public function prune(): array
    {
        $sets = $this->sets();
        $latest = $sets[0]['name'] ?? null;
        $deleted = [];

        $manualKept = 0;
        foreach ($sets as $set) {
            $remove = false;

            if ($set['type'] === 'auto') {
                $remove = $set['created_at']->lt(now()->subDays((int) config('backup.keep_auto_days')));
            } else {
                $manualKept++;
                $remove = $manualKept > (int) config('backup.keep_manual_sets');
            }

            if ($remove && $set['name'] !== $latest) {
                File::deleteDirectory($this->root().'/'.$set['name']);
                $deleted[] = $set['name'];
            }
        }

        return $deleted;
    }

    private function dumpDatabase(string $dir, string $name): void
    {
        $connection = config('backup.connection') ?: config('database.default');
        $config = config("database.connections.{$connection}");

        if (! is_array($config)) {
            throw new RuntimeException("ไม่พบการตั้งค่าฐานข้อมูล '{$connection}'");
        }

        match ($config['driver']) {
            'mysql', 'mariadb' => $this->dumpMysql($config, $dir.'/db_'.$name.'.sql.gz'),
            'sqlite' => $this->dumpSqlite($connection, $config, $dir.'/db_'.$name.'.sqlite.gz'),
            default => throw new RuntimeException("ยังไม่รองรับการสำรองฐานข้อมูลแบบ {$config['driver']}"),
        };
    }

    /** @param  array<string, mixed>  $config */
    private function dumpMysql(array $config, string $target): void
    {
        $base = [config('backup.mysqldump_binary'), '--default-character-set=utf8mb4', '--single-transaction', '--quick', '--routines'];

        if (! empty($config['unix_socket'])) {
            $base[] = '--socket='.$config['unix_socket'];
        } else {
            $base[] = '--host='.($config['host'] ?? '127.0.0.1');
            $base[] = '--port='.($config['port'] ?? 3306);
        }

        $base[] = '--user='.$config['username'];

        try {
            $this->runMysqldump([...$base, $config['database']], (string) $config['password'], $target);
        } catch (RuntimeException $e) {
            // MySQL 8 ต้องมีสิทธิ์ PROCESS จึงจะ dump tablespaces ได้ — ถ้าไม่มีให้ข้ามส่วนนั้น (ไม่กระทบข้อมูลตาราง)
            if (! str_contains($e->getMessage(), 'PROCESS')) {
                throw $e;
            }

            $this->runMysqldump([...$base, '--no-tablespaces', $config['database']], (string) $config['password'], $target);
        }
    }

    /** @param  list<string>  $command */
    private function runMysqldump(array $command, string $password, string $target): void
    {
        $gz = gzopen($target, 'wb6');
        if ($gz === false) {
            throw new RuntimeException('เขียนไฟล์สำรองฐานข้อมูลไม่ได้');
        }

        $errors = '';

        // ส่งรหัสผ่านทาง environment (MYSQL_PWD) ไม่ใส่ใน command line เพื่อไม่ให้ปรากฏใน process list
        $process = new Process($command, null, ['MYSQL_PWD' => $password], null, (float) config('backup.timeout'));

        try {
            $process->run(function (string $type, string $buffer) use ($gz, &$errors): void {
                if ($type === Process::OUT) {
                    gzwrite($gz, $buffer);
                } else {
                    $errors .= $buffer;
                }
            });
        } finally {
            gzclose($gz);
        }

        if (! $process->isSuccessful()) {
            @unlink($target);

            throw new RuntimeException('mysqldump ล้มเหลว: '.trim($errors));
        }
    }

    /** @param  array<string, mixed>  $config */
    private function dumpSqlite(string $connection, array $config, string $target): void
    {
        $source = (string) $config['database'];

        if ($source === ':memory:' || ! is_file($source)) {
            throw new RuntimeException('ไม่พบไฟล์ฐานข้อมูล SQLite สำหรับสำรอง');
        }

        $snapshot = $target.'.tmp';
        @unlink($snapshot);

        // VACUUM INTO ได้สำเนาที่สอดคล้องกันแม้ระบบกำลังเขียนข้อมูล
        DB::connection($connection)->statement('VACUUM INTO '.DB::connection($connection)->getPdo()->quote($snapshot));

        $this->gzipFile($snapshot, $target);
        @unlink($snapshot);
    }

    private function gzipFile(string $source, string $target): void
    {
        $in = fopen($source, 'rb');
        $out = gzopen($target, 'wb6');

        if ($in === false || $out === false) {
            throw new RuntimeException('บีบอัดไฟล์สำรองไม่ได้');
        }

        while (! feof($in)) {
            gzwrite($out, (string) fread($in, 1024 * 1024));
        }

        fclose($in);
        gzclose($out);
    }

    private function archiveFiles(string $dir, string $name): void
    {
        $base = rtrim(str_replace('\\', '/', (string) config('backup.files_base')), '/');
        $excluded = array_map(fn ($path) => trim(str_replace('\\', '/', $path), '/'), (array) config('backup.files_excluded'));
        $tar = $dir.'/files_'.$name.'.tar';

        $phar = new PharData($tar);
        $phar->addFromString('README.txt', "สำรองเมื่อ ".now()->toDateTimeString()." (ชุด {$name})\nแตกไฟล์นี้ลงในโฟลเดอร์ storage/app ของโปรเจกต์ (ดู document/DEPLOYMENT_GUIDE.md หัวข้อสำรองข้อมูล)\n");

        foreach ((array) config('backup.files_sources') as $source) {
            $sourceDir = $base.'/'.trim($source, '/');

            if (! is_dir($sourceDir)) {
                continue;
            }

            $iterator = new CallbackFilterIterator(
                new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS)),
                function (SplFileInfo $file) use ($base, $excluded): bool {
                    if (! $file->isFile()) {
                        return false;
                    }

                    $relative = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($base)), '/');

                    foreach ($excluded as $skip) {
                        if ($relative === $skip || str_starts_with($relative, $skip.'/')) {
                            return false;
                        }
                    }

                    return true;
                },
            );

            $phar->buildFromIterator($iterator, $base);
        }

        $phar->compress(Phar::GZ);
        unset($phar);
        Phar::unlinkArchive($tar);
    }
}
