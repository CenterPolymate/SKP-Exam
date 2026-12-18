<?php

use App\Models\BackupAuditLog;
use App\Models\User;
use App\Support\BackupManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Livewire\Volt\Volt;

/**
 * เตรียมสภาพแวดล้อมทดสอบ: โฟลเดอร์ชั่วคราวสำหรับชุดสำรอง/ไฟล์แนบ และฐานข้อมูล SQLite จริง 1 ไฟล์
 * (ฐานข้อมูลของเทสต์เป็น :memory: ซึ่งสำรองไม่ได้)
 */
function backupSandbox(): string
{
    $root = sys_get_temp_dir().'/skp-backup-test-'.uniqid();

    File::ensureDirectoryExists($root.'/storage/private/applicant-documents/1');
    File::ensureDirectoryExists($root.'/storage/private/livewire-tmp');
    File::ensureDirectoryExists($root.'/storage/private/backups/old');
    File::ensureDirectoryExists($root.'/storage/public/exam-questions');
    File::put($root.'/storage/private/applicant-documents/1/id-card.jpg', 'ID-CARD-BYTES');
    File::put($root.'/storage/private/livewire-tmp/temp.tmp', 'TEMP');
    File::put($root.'/storage/private/backups/old/should-not-be-archived.txt', 'NESTED');
    File::put($root.'/storage/public/exam-questions/q1.png', 'IMG');

    $pdo = new PDO('sqlite:'.$root.'/app.sqlite');
    $pdo->exec('create table notes (id integer primary key, body text)');
    $pdo->exec("insert into notes (body) values ('hello backup')");
    $pdo = null;

    config([
        'backup.path' => $root.'/backups',
        'backup.files_base' => $root.'/storage',
        'backup.files_sources' => ['private', 'public'],
        'backup.files_excluded' => ['private/backups', 'private/livewire-tmp'],
        'backup.connection' => 'backup_test',
        'database.connections.backup_test' => ['driver' => 'sqlite', 'database' => $root.'/app.sqlite', 'prefix' => '', 'foreign_key_constraints' => false],
    ]);

    return $root;
}

function makeBackupSet(string $name, ?string $mtimeDate = null): void
{
    $dir = config('backup.path').'/'.$name;
    File::ensureDirectoryExists($dir);
    File::put($dir.'/db_'.$name.'.sql.gz', 'x');
    File::put($dir.'/files_'.$name.'.tar.gz', 'y');
}

afterEach(function () {
    if (isset($this->backupRoot)) {
        File::deleteDirectory($this->backupRoot);
    }
});

test('a backup run creates a database file and an attachments archive without nested backups or temp uploads', function () {
    $this->backupRoot = backupSandbox();

    $set = app(BackupManager::class)->run();

    expect($set['type'])->toBe('auto')
        ->and(array_column($set['files'], 'kind'))->toBe(['database', 'files']);

    $dbFile = config('backup.path').'/'.$set['name'].'/db_'.$set['name'].'.sqlite.gz';
    $archive = config('backup.path').'/'.$set['name'].'/files_'.$set['name'].'.tar.gz';

    expect(gzdecode(file_get_contents($dbFile)))->toStartWith('SQLite format 3');

    // แตกไฟล์สำรองกลับ แล้วตรวจว่าไฟล์แนบครบ และไม่มีชุดสำรอง/ไฟล์ชั่วคราวติดมา
    $extract = $this->backupRoot.'/restore';
    $tar = new PharData($archive);
    $tar->extractTo($extract);

    expect(file_get_contents($extract.'/private/applicant-documents/1/id-card.jpg'))->toBe('ID-CARD-BYTES')
        ->and(file_get_contents($extract.'/public/exam-questions/q1.png'))->toBe('IMG')
        ->and(file_exists($extract.'/private/livewire-tmp/temp.tmp'))->toBeFalse()
        ->and(file_exists($extract.'/private/backups/old/should-not-be-archived.txt'))->toBeFalse();
});

test('a failed run leaves no partial set behind', function () {
    $this->backupRoot = backupSandbox();
    config(['database.connections.backup_test.database' => $this->backupRoot.'/missing.sqlite']);

    expect(fn () => app(BackupManager::class)->run())->toThrow(RuntimeException::class)
        ->and(app(BackupManager::class)->sets())->toBe([]);
});

test('prune keeps recent automatic sets, the latest manual sets, and never the newest set', function () {
    $this->backupRoot = backupSandbox();
    config(['backup.keep_auto_days' => 7, 'backup.keep_manual_sets' => 2]);

    $old = now()->subDays(10)->format('Ymd_His');
    $recent = now()->subDays(2)->format('Ymd_His');
    $manuals = [now()->subDays(20)->format('Ymd_His'), now()->subDays(15)->format('Ymd_His'), now()->subDays(1)->format('Ymd_His')];

    makeBackupSet($old);
    makeBackupSet($recent);
    foreach ($manuals as $m) {
        makeBackupSet($m.'_manual');
    }

    $deleted = app(BackupManager::class)->prune();
    $remaining = array_column(app(BackupManager::class)->sets(), 'name');

    expect($deleted)->toContain($old)->toContain($manuals[0].'_manual')
        ->and($remaining)->toContain($recent)->toContain($manuals[1].'_manual')->toContain($manuals[2].'_manual')
        ->not->toContain($old);

    // ถ้าทุกชุดเก่าเกินกำหนด ชุดใหม่สุดต้องยังอยู่
    foreach (array_column(app(BackupManager::class)->sets(), 'name') as $name) {
        File::deleteDirectory(config('backup.path').'/'.$name);
    }
    $only = now()->subDays(30)->format('Ymd_His');
    makeBackupSet($only);
    app(BackupManager::class)->prune();

    expect(array_column(app(BackupManager::class)->sets(), 'name'))->toBe([$only]);
});

test('the latest set cannot be deleted but older sets can, and actions are audited', function () {
    $this->backupRoot = backupSandbox();
    $older = now()->subDays(2)->format('Ymd_His');
    $newest = now()->subDay()->format('Ymd_His');
    makeBackupSet($older);
    makeBackupSet($newest);
    $admin = User::factory()->create(['role' => 'admin']);

    Volt::actingAs($admin)->test('pages.admin.backups')
        ->assertSee($newest)->assertSee('ชุดล่าสุด · ลบไม่ได้')
        ->call('confirmDelete', $newest)->call('deleteSet')
        ->assertSee('ลบชุดสำรองล่าสุดไม่ได้')
        ->call('confirmDelete', $older)->call('deleteSet')
        ->assertSee("ลบชุดสำรอง {$older} แล้ว");

    expect(array_column(app(BackupManager::class)->sets(), 'name'))->toBe([$newest])
        ->and(BackupAuditLog::where('action', 'delete')->where('set_name', $older)->where('user_id', $admin->id)->exists())->toBeTrue();
});

test('the manual backup button creates a manual set and logs who pressed it', function () {
    $this->backupRoot = backupSandbox();
    $admin = User::factory()->create(['role' => 'admin']);

    Volt::actingAs($admin)->test('pages.admin.backups')->call('backupNow')->assertSee('สำรองข้อมูลสำเร็จ');

    $sets = app(BackupManager::class)->sets();
    expect($sets)->toHaveCount(1)->and($sets[0]['type'])->toBe('manual')
        ->and(BackupAuditLog::where('action', 'run_manual')->where('user_id', $admin->id)->exists())->toBeTrue();
});

test('downloads need an admin who confirmed their password, reject bad input, and are logged', function () {
    $this->backupRoot = backupSandbox();
    $set = app(BackupManager::class)->run();
    $file = $set['files'][0]['name'];
    $url = route('admin.backups.download', ['set' => $set['name'], 'kind' => 'database']);
    $admin = User::factory()->create(['role' => 'admin']);

    // URL ต้องไม่ลงท้ายด้วยนามสกุลไฟล์ (nginx จะตอบ 404 เองถ้าเป็นนามสกุลไฟล์)
    expect($url)->not->toMatch('/\.(gz|sql|tar|zip)$/');

    // ยังไม่ล็อกอิน
    $this->get($url)->assertRedirect(route('login'));

    // ผู้ใช้ที่ไม่ใช่แอดมิน (ระบบพากลับหน้าล็อกอิน)
    $this->actingAs(User::factory()->create(['role' => 'user']))->get($url)->assertRedirect(route('login'));

    // แอดมินที่ยังไม่ยืนยันรหัสผ่านซ้ำ
    $this->actingAs($admin)->get($url)->assertRedirect(route('password.confirm'));
    expect(BackupAuditLog::count())->toBe(0);

    // ยืนยันรหัสผ่านแล้ว: ได้ไฟล์ฐานข้อมูลและไฟล์แนบ พร้อมชื่อไฟล์ที่ถูกต้อง
    $session = ['auth.password_confirmed_at' => time()];
    $this->actingAs($admin)->withSession($session)->get($url)->assertOk()->assertDownload($file);
    $filesName = $set['files'][1]['name'];
    $this->actingAs($admin)->withSession($session)
        ->get(route('admin.backups.download', ['set' => $set['name'], 'kind' => 'files']))->assertOk()->assertDownload($filesName);
    expect(BackupAuditLog::where('action', 'download')->where('file_name', $file)->where('user_id', $admin->id)->exists())->toBeTrue()
        ->and(BackupAuditLog::where('action', 'download')->where('file_name', $filesName)->exists())->toBeTrue();

    // ประเภทที่ไม่รู้จัก / ชื่อชุดผิดรูปแบบ / ชุดที่ไม่มีอยู่
    $this->actingAs($admin)->withSession($session)->get('/admin/backups/'.$set['name'].'/download/.env')->assertNotFound();
    $this->actingAs($admin)->withSession($session)->get('/admin/backups/'.$set['name'].'/download/other')->assertNotFound();
    $this->actingAs($admin)->withSession($session)->get('/admin/backups/..%2F..%2Fetc/download/database')->assertNotFound();
    $this->actingAs($admin)->withSession($session)->get('/admin/backups/20200101_000000/download/database')->assertNotFound();
});

test('the backup page is admin only and shows the cron status', function () {
    $this->backupRoot = backupSandbox();

    $this->actingAs(User::factory()->create(['role' => 'user']))->get(route('admin.backups.index'))->assertRedirect(route('login'));

    Cache::forget('scheduler:last_heartbeat');
    $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('admin.backups.index'))
        ->assertOk()->assertSee('cron ไม่ทำงาน')->assertSee('ยังไม่มีชุดสำรอง');

    // เวลาตรวจล่าสุดต้องแสดงเป็นเวลาไทย (ไม่ใช่ UTC): ตรึงเวลาเป็น 08:46 น. เวลาไทย แล้วหน้าต้องเขียน 08:46 ไม่ใช่ 01:46
    $this->travelTo(Carbon::create(2026, 12, 18, 8, 46, 30, 'Asia/Bangkok'));
    Cache::forever('scheduler:last_heartbeat', now()->timestamp);
    $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('admin.backups.index'))
        ->assertOk()->assertSee('cron ทำงานปกติ')->assertSee('18/12/2569 08:46:30')->assertDontSee('01:46:30');
});

test('the nightly backup and the cron heartbeat are scheduled', function () {
    $events = collect(app(Schedule::class)->events());

    $backup = $events->first(fn ($e) => str_contains($e->command ?? '', 'backup:run'));
    $heartbeat = $events->first(fn ($e) => $e->description === 'scheduler-heartbeat');

    expect($backup)->not->toBeNull()
        ->and($backup->expression)->toBe('0 9 * * *')
        ->and($backup->timezone)->toBe('Asia/Bangkok')
        ->and($heartbeat)->not->toBeNull();
});
