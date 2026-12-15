<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $password = '';

    /**
     * Confirm the current user's password.
     */
    public function confirmPassword(): void
    {
        $this->validate([
            'password' => ['required', 'string'],
        ], [
            'password.required' => 'กรุณากรอกรหัสผ่าน',
        ], [
            'password' => 'รหัสผ่าน',
        ]);

        if (! Auth::guard('web')->validate([
            'email' => Auth::user()->email,
            'password' => $this->password,
        ])) {
            throw ValidationException::withMessages([
                'password' => 'รหัสผ่านไม่ถูกต้อง',
            ]);
        }

        session(['auth.password_confirmed_at' => time()]);

        // ต้องเป็นการเปลี่ยนหน้าแบบปกติของเบราว์เซอร์ (navigate: false) ไม่ใช่ wire:navigate
        // เพราะหน้าปลายทางอาจเป็นไฟล์ดาวน์โหลด (ชุดสำรอง) ซึ่ง Livewire จะดึงมาแสดงเป็นตัวหนังสือในหน้าเว็บแทนการบันทึกไฟล์
        $this->redirectIntended(default: route('dashboard', absolute: false), navigate: false);
    }
}; ?>

<div>
    <div class="mb-4 text-sm text-gray-600 dark:text-gray-400">
        พื้นที่นี้เป็นส่วนที่ต้องการความปลอดภัยสูง กรุณายืนยันรหัสผ่านของท่านก่อนดำเนินการต่อ
    </div>

    <form wire:submit="confirmPassword">
        <!-- Password -->
        <div>
            <x-input-label for="password" value="รหัสผ่าน" />

            <x-text-input wire:model="password"
                          id="password"
                          class="block mt-1 w-full"
                          type="password"
                          name="password"
                          required autocomplete="current-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div class="flex justify-end mt-4">
            <x-primary-button>
                ยืนยัน
            </x-primary-button>
        </div>
    </form>
</div>
