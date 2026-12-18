<?php

use App\Livewire\Actions\Logout;
use App\Models\BackupAuditLog;
use App\Support\BackupManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.admin')] class extends Component
{
    public ?string $deletingSet = null;

    public string $message = '';

    public string $error = '';

    #[Computed]
    public function sets(): array
    {
        return app(BackupManager::class)->sets();
    }

    #[Computed]
    public function auditLogs()
    {
        return BackupAuditLog::with('user')->latest('id')->limit(15)->get();
    }

    /** cron ยังทำงานอยู่ไหม: heartbeat ถูกบันทึกทุกนาทีโดย schedule:run */
    #[Computed]
    public function scheduler(): array
    {
        $timestamp = Cache::get('scheduler:last_heartbeat');
        // Carbon 3: createFromTimestamp() ให้เวลาแบบ UTC ถ้าไม่ระบุเขตเวลา (จะช้ากว่าเวลาไทย 7 ชั่วโมง)
        $last = $timestamp ? Carbon::createFromTimestamp($timestamp, config('app.timezone')) : null;

        return [
            'last' => $last,
            'healthy' => $last !== null && $last->gt(now()->subMinutes(3)),
        ];
    }

    public function nextAutoRun(): Carbon
    {
        $timezone = config('backup.schedule_timezone');
        $next = Carbon::parse(now($timezone)->format('Y-m-d').' '.config('backup.schedule_time'), $timezone);

        return ($next->isPast() ? $next->addDay() : $next)->setTimezone(config('app.timezone'));
    }

    public function backupNow(): void
    {
        $this->reset('message', 'error');
        set_time_limit((int) config('backup.timeout') + 60);

        try {
            $set = app(BackupManager::class)->run(manual: true);

            BackupAuditLog::create([
                'user_id' => auth()->id(),
                'action' => 'run_manual',
                'set_name' => $set['name'],
                'ip_address' => request()->ip(),
            ]);

            $this->message = "สำรองข้อมูลสำเร็จ ชุด {$set['name']}";
        } catch (Throwable $e) {
            report($e);
            $this->error = 'สำรองข้อมูลไม่สำเร็จ: '.$e->getMessage();
        }

        unset($this->sets, $this->auditLogs);
    }

    public function confirmDelete(string $set): void
    {
        $this->reset('message', 'error');
        $this->deletingSet = $set;
    }

    public function cancelDelete(): void
    {
        $this->deletingSet = null;
    }

    public function deleteSet(): void
    {
        $set = $this->deletingSet;
        $this->deletingSet = null;
        $this->reset('message', 'error');

        if ($set === null) {
            return;
        }

        try {
            app(BackupManager::class)->delete($set);

            BackupAuditLog::create([
                'user_id' => auth()->id(),
                'action' => 'delete',
                'set_name' => $set,
                'ip_address' => request()->ip(),
            ]);

            $this->message = "ลบชุดสำรอง {$set} แล้ว";
        } catch (Throwable $e) {
            $this->error = $e->getMessage();
        }

        unset($this->sets, $this->auditLogs);
    }

    public function logout(Logout $logout): void
    {
        $logout();

        $this->redirect(route('login'), navigate: true);
    }
}; ?>

<div class="flex min-h-screen bg-[#FAF8F3]">
    <x-admin.sidebar />

    <main class="min-w-0 flex-1 p-6 lg:p-10">
        <div class="flex flex-col items-start justify-between gap-4 sm:flex-row sm:items-center">
            <div>
                <h1 class="text-2xl font-bold text-stone-900">สำรองข้อมูล</h1>
                <p class="mt-1 text-sm text-stone-500">สำรองฐานข้อมูลและไฟล์แนบของผู้สมัคร เพื่อกู้คืนเมื่อเกิดปัญหา</p>
            </div>

            <button wire:click="backupNow" wire:loading.attr="disabled" wire:target="backupNow" type="button"
                    class="inline-flex items-center gap-2 whitespace-nowrap rounded-lg bg-[#BA772A] px-5 py-2.5 text-sm font-semibold text-white hover:bg-[#a6661f] disabled:cursor-wait disabled:opacity-60">
                <span wire:loading.remove wire:target="backupNow">สำรองข้อมูลตอนนี้</span>
                <span wire:loading wire:target="backupNow">กำลังสำรองข้อมูล... (อย่าปิดหน้านี้)</span>
            </button>
        </div>

        @if ($message)
            <div class="mt-4 rounded-lg bg-green-50 px-4 py-3 text-sm font-medium text-green-700">{{ $message }}</div>
        @endif
        @if ($error)
            <div class="mt-4 rounded-lg bg-red-50 px-4 py-3 text-sm font-medium text-red-700">{{ $error }}</div>
        @endif

        <div class="mt-6 rounded-xl border border-stone-200 bg-white p-4 text-sm text-stone-600">
            ตั้งเวลา <span class="font-semibold text-stone-900">ทุกวัน {{ config('backup.schedule_time') }} น.</span>
            &middot; เก็บชุดอัตโนมัติ {{ config('backup.keep_auto_days') }} วัน
            &middot; ชุดที่สำรองเองเก็บ {{ config('backup.keep_manual_sets') }} ชุดล่าสุด
            &middot; รอบถัดไป {{ $this->nextAutoRun()->format('d/m/') }}{{ $this->nextAutoRun()->year + 543 }} {{ $this->nextAutoRun()->format('H:i') }}
            <p class="mt-2">
                @if ($this->scheduler['healthy'])
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-green-50 px-2.5 py-0.5 text-xs font-semibold text-green-700">cron ทำงานปกติ</span>
                    <span class="text-xs text-stone-400">ตรวจล่าสุด {{ $this->scheduler['last']->format('d/m/') }}{{ $this->scheduler['last']->year + 543 }} {{ $this->scheduler['last']->format('H:i:s') }}</span>
                @else
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-red-50 px-2.5 py-0.5 text-xs font-semibold text-red-700">cron ไม่ทำงาน</span>
                    <span class="text-xs text-red-600">
                        {{ $this->scheduler['last'] ? 'ตรวจล่าสุด '.$this->scheduler['last']->format('d/m/').($this->scheduler['last']->year + 543).' '.$this->scheduler['last']->format('H:i:s').' — ' : '' }}ระบบจะไม่สำรองอัตโนมัติจนกว่าจะตั้ง cron ตามคู่มือ (document/DEPLOYMENT_GUIDE.md หัวข้อสำรองข้อมูล)
                    </span>
                @endif
            </p>
        </div>

        <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            ไฟล์สำรองมีข้อมูลทั้งระบบ (ข้อมูลส่วนบุคคลและเอกสารของผู้สมัคร) กรุณาเก็บในที่ปลอดภัย ห้ามส่งต่อทางอีเมลหรือแชต
            ทุกการดาวน์โหลดถูกบันทึกไว้ (ดูด้านล่าง) และต้องยืนยันรหัสผ่านก่อนดาวน์โหลด การกู้คืนต้องใช้ไฟล์ฐานข้อมูลและไฟล์แนบของชุดเดียวกันคู่กัน
        </div>

        <div class="mt-6 space-y-4">
            @forelse ($this->sets as $index => $set)
                <div class="rounded-xl border border-stone-200 bg-white p-4" wire:key="set-{{ $set['name'] }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="font-mono text-sm font-semibold text-stone-900">ชุด {{ $set['name'] }}</p>
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-medium {{ $set['type'] === 'manual' ? 'bg-amber-100 text-amber-800' : 'bg-stone-100 text-stone-600' }}">
                            {{ $set['type'] === 'manual' ? 'สำรองเอง' : 'อัตโนมัติ' }}
                        </span>
                        <span class="text-xs text-stone-400">{{ $set['created_at']->format('d/m/') }}{{ $set['created_at']->year + 543 }} {{ $set['created_at']->format('H:i:s') }}</span>

                        <span class="ml-auto">
                            @if ($index === 0)
                                <span class="text-xs text-stone-400">ชุดล่าสุด · ลบไม่ได้</span>
                            @else
                                <button wire:click="confirmDelete('{{ $set['name'] }}')" type="button"
                                        class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-semibold text-red-600 hover:bg-red-50">ลบชุดนี้</button>
                            @endif
                        </span>
                    </div>

                    <div class="mt-3 divide-y divide-stone-100">
                        @foreach ($set['files'] as $file)
                            <div class="flex flex-wrap items-center justify-between gap-3 py-2">
                                <div class="min-w-0">
                                    <p class="break-all font-mono text-sm font-semibold text-stone-800">{{ $file['name'] }}</p>
                                    <p class="text-xs text-stone-400">
                                        {{ $file['kind'] === 'database' ? 'ฐานข้อมูล' : 'ไฟล์แนบ (เอกสารผู้สมัคร/คำตอบสอบ/รูปข้อสอบ)' }}
                                        &middot; {{ number_format($file['size'] / 1048576, 2) }} MB
                                    </p>
                                </div>
                                <a href="{{ route('admin.backups.download', ['set' => $set['name'], 'kind' => $file['kind']]) }}"
                                   class="whitespace-nowrap rounded-lg border border-stone-300 px-4 py-1.5 text-sm font-medium text-stone-700 hover:bg-stone-50">ดาวน์โหลด</a>
                            </div>
                        @endforeach
                    </div>
                </div>
            @empty
                <div class="rounded-xl border border-dashed border-stone-300 bg-white p-8 text-center text-sm text-stone-500">
                    ยังไม่มีชุดสำรอง กด "สำรองข้อมูลตอนนี้" เพื่อสร้างชุดแรก
                </div>
            @endforelse
        </div>

        <h2 class="mt-8 text-lg font-semibold text-stone-900">ประวัติการใช้งานชุดสำรอง</h2>
        <div class="mt-3 overflow-x-auto rounded-xl border border-stone-200 bg-white">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-stone-200 bg-stone-50 text-xs text-stone-500">
                    <tr>
                        <th class="px-4 py-3 font-medium">เวลา</th>
                        <th class="px-4 py-3 font-medium">ผู้ใช้</th>
                        <th class="px-4 py-3 font-medium">การกระทำ</th>
                        <th class="px-4 py-3 font-medium">ชุด / ไฟล์</th>
                        <th class="px-4 py-3 font-medium">IP</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-stone-100">
                    @forelse ($this->auditLogs as $log)
                        <tr>
                            <td class="whitespace-nowrap px-4 py-2.5 text-stone-600">{{ $log->created_at->format('d/m/') }}{{ $log->created_at->year + 543 }} {{ $log->created_at->format('H:i:s') }}</td>
                            <td class="px-4 py-2.5 text-stone-700">{{ $log->user?->username ?? $log->user?->name ?? '-' }}</td>
                            <td class="px-4 py-2.5 text-stone-700">{{ ['run_manual' => 'สำรองเอง', 'download' => 'ดาวน์โหลด', 'delete' => 'ลบชุด'][$log->action] ?? $log->action }}</td>
                            <td class="break-all px-4 py-2.5 font-mono text-xs text-stone-600">{{ $log->file_name ?? $log->set_name }}</td>
                            <td class="whitespace-nowrap px-4 py-2.5 text-stone-500">{{ $log->ip_address }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-stone-400">ยังไม่มีประวัติ</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </main>

    @if ($deletingSet)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
                <h3 class="text-lg font-semibold text-stone-900">ยืนยันการลบชุดสำรอง</h3>
                <p class="mt-2 text-sm text-stone-500">ต้องการลบชุด <span class="font-mono font-semibold">{{ $deletingSet }}</span> ทั้งชุดใช่หรือไม่? ลบแล้วกู้คืนไม่ได้</p>
                <div class="mt-5 flex justify-end gap-2">
                    <button wire:click="cancelDelete" type="button" class="rounded-lg border border-stone-300 px-4 py-2 text-sm text-stone-600 hover:bg-stone-50">ยกเลิก</button>
                    <button wire:click="deleteSet" type="button" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">ยืนยันลบ</button>
                </div>
            </div>
        </div>
    @endif
</div>
