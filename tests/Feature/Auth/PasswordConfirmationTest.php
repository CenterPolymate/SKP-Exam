<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Livewire\Volt\Volt;

test('confirm password screen can be rendered', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get('/confirm-password');

    $response
        ->assertSeeVolt('pages.auth.confirm-password')
        ->assertSee('กรุณายืนยันรหัสผ่านของท่านก่อนดำเนินการต่อ')
        ->assertSee('ยืนยัน')
        ->assertDontSee('This is a secure area')
        ->assertStatus(200);
});

test('password can be confirmed', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $component = Volt::test('pages.auth.confirm-password')
        ->set('password', 'password');

    $component->call('confirmPassword');

    $component
        ->assertRedirect('/dashboard')
        ->assertHasNoErrors();
});

test('after confirming, the redirect is a full browser redirect so a download target is not rendered as page text', function () {
    $user = User::factory()->create(['role' => 'admin']);

    $this->actingAs($user)->withSession(['url.intended' => url('/admin/backups/20261215_020000/download/database')]);

    $component = Volt::test('pages.auth.confirm-password')
        ->set('password', 'password')
        ->call('confirmPassword');

    $component->assertRedirect(url('/admin/backups/20261215_020000/download/database'));
    expect($component->effects['redirectUsingNavigate'] ?? false)->toBeFalse();
});

test('password is not confirmed with invalid password', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $component = Volt::test('pages.auth.confirm-password')
        ->set('password', 'wrong-password');

    $component->call('confirmPassword');

    $component
        ->assertNoRedirect()
        ->assertHasErrors('password')
        ->assertSee('รหัสผ่านไม่ถูกต้อง');
});
