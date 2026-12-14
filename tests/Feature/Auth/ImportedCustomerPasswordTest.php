<?php

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use App\Notifications\VerifyCustomerEmail;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function importedPasswordUser(): User
{
    $user = User::factory()->unverified()->create(['role' => 'customer', 'password' => 'customer123']);
    $user->forceFill(['must_change_password' => true])->save();

    return $user;
}

function importedVerificationLink(User $user): string
{
    return URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $user->id, 'hash' => sha1($user->email),
    ]);
}

function importedPasswordInput(string $password = 'another-password'): array
{
    return ['current_password' => 'customer123', 'password' => $password, 'password_confirmation' => $password];
}

it('directs pending logins to verification and resumes a link opened before login', function () {
    $user = importedPasswordUser();
    $this->post('/login', ['email' => $user->email, 'password' => 'customer123'])
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('password_hash_web');
    $this->post('/logout');

    $link = importedVerificationLink($user);
    $this->get($link)->assertRedirect(route('login'));
    $this->post('/login', ['email' => $user->email, 'password' => 'customer123'])
        ->assertRedirect($link);
    $this->get($link)->assertRedirect(route('password.change'));
});

it('blocks access, email changes and password changes before the signed link', function () {
    Notification::fake();
    $user = importedPasswordUser();
    $user->wallet()->create(['balance' => 100000]);
    $this->withoutVite()->actingAs($user);
    foreach (['/customer/dashboard/orders', '/customer/dashboard/carts', '/settings/profile', '/settings/security', '/change-password'] as $url) {
        $this->get($url)->assertRedirect(route('verification.notice'));
    }
    $this->postJson('/user/passkeys', [])->assertForbidden()->assertJsonPath('code', 'email_verification_required');
    $this->getJson('/api/user')->assertForbidden()->assertJsonPath('code', 'email_verification_required');
    $this->patch(route('profile.update'), ['email' => 'other@example.test', 'name' => 'Other'])
        ->assertRedirect(route('verification.notice'));
    $this->put('/change-password', importedPasswordInput())->assertRedirect(route('verification.notice'));
    $this->get(route('verification.notice'))->assertInertia(fn (Assert $page) => $page
        ->where('email', $user->email)
        ->where('mustChangePassword', true)
        ->where('walletBalance', null));
    $this->from(route('verification.notice'))->post(route('verification.send'))
        ->assertRedirect(route('verification.notice'))->assertSessionHas('status', 'verification-link-sent');
    Notification::assertSentTo($user, VerifyCustomerEmail::class);
    $this->assertSame($user->email, $user->fresh()->email);
    $this->assertFalse($user->fresh()->hasVerifiedEmail());
    $this->post('/logout')->assertRedirect();
    $this->assertGuest();
});

it('activates the account only after the verified session saves a new password', function () {
    Event::fake([Verified::class]);
    $user = importedPasswordUser();
    $this->withoutVite()->actingAs($user)->get(importedVerificationLink($user))->assertRedirect(route('password.change'));
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
    Event::assertNotDispatched(Verified::class);
    $this->get('/customer/dashboard/orders')->assertRedirect(route('password.change'));
    $this->get('/change-password')->assertOk();
    $this->put('/change-password', [...importedPasswordInput(), 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');
    $this->put('/change-password', importedPasswordInput('customer123'))->assertSessionHasErrors('password');
    $this->put('/change-password', [...importedPasswordInput(), 'password_confirmation' => 'different'])->assertSessionHasErrors('password');

    $this->put('/change-password', importedPasswordInput())
        ->assertSessionHasNoErrors()->assertSessionMissing('import_email_verification')
        ->assertRedirect(route('customer.dashboard.orders.index'));
    $updated = $user->fresh();
    expect($updated->must_change_password)->toBeFalse()
        ->and($updated->hasVerifiedEmail())->toBeTrue()
        ->and(Hash::check('another-password', $updated->password))->toBeTrue()
        ->and($updated->remember_token)->not->toBe($user->remember_token);
    Event::assertDispatchedTimes(Verified::class, 1);
    $this->get('/customer/dashboard/orders')->assertOk();
});

it('rejects a different customer link, tampering, and an expired proof', function () {
    $user = importedPasswordUser();
    $other = importedPasswordUser();
    $link = importedVerificationLink($user);
    $this->actingAs($other)->get($link)->assertForbidden();
    $this->flushSession();
    $this->actingAs($user)->get($link.'&extra=1')->assertForbidden();

    $this->get($link)->assertRedirect(route('password.change'));
    $this->travel(61)->minutes();
    $this->get($link)->assertForbidden();
    $this->put('/change-password', importedPasswordInput())->assertRedirect(route('verification.notice'));
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('revokes a separate session that signed in using the initial password', function () {
    config(['session.driver' => 'database']);
    $this->withoutVite();
    $user = importedPasswordUser();
    $credentials = ['email' => $user->email, 'password' => 'customer123'];
    $cookie = config('session.cookie');
    $secondLogin = $this->post('/login', $credentials)->assertRedirect(route('verification.notice'));
    $secondSessionCookie = $secondLogin->getCookie($cookie, false)->getValue();
    $this->flushSession();
    Auth::forgetGuards();

    $this->post('/login', $credentials)->assertRedirect(route('verification.notice'));
    $this->get(importedVerificationLink($user))->assertRedirect(route('password.change'));
    $this->put('/change-password', importedPasswordInput())->assertRedirect(route('customer.dashboard.orders.index'));
    $this->get('/customer/dashboard/orders')->assertOk();

    $this->flushSession();
    Auth::forgetGuards();
    $this->withUnencryptedCookie($cookie, $secondSessionCookie)->get('/customer/dashboard/wallets')->assertRedirect(route('login'));
    $this->assertGuest();
});

it('keeps activation separate from password recovery', function () {
    $user = importedPasswordUser();
    expect(fn () => app(ResetUserPassword::class)->reset($user, importedPasswordInput()))->toThrow(ValidationException::class);
    expect($user->fresh()->must_change_password)->toBeTrue()
        ->and($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('throttles mandatory password changes', function () {
    $user = importedPasswordUser();
    $this->actingAs($user)->get(importedVerificationLink($user))->assertRedirect(route('password.change'));
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->put('/change-password', [])->assertSessionHasErrors();
    }
    $this->put('/change-password', [])->assertStatus(429);
});
