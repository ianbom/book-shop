<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use App\Notifications\VerifyCustomerEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class CustomerCredentialsTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_edit_preserves_customer_data_and_requires_a_new_verification(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $customer = User::factory()->create(['email' => 'old@example.test']);
        $customer->wallet()->create(['balance' => '150.35']);
        $order = Order::factory()->create(['user_id' => $customer->id]);
        $oldLink = (new VerifyCustomerEmail($customer->email))->toMail($customer)->actionUrl;
        $oldToken = Password::createToken($customer);
        $index = route('admin.customers.index', ['search' => 'example', 'sort' => 'name', 'sort_direction' => 'asc', 'page' => 2]);

        $this->actingAs($admin)->from($index)->patch(route('admin.customers.update', $customer), [
            'email' => ' New@Example.Test ', 'password' => '', 'password_confirmation' => '', 'current_password' => 'password',
        ])->assertSessionHasNoErrors()->assertRedirect($index);

        $updated = $customer->fresh();
        $this->assertSame('new@example.test', $updated->email);
        $this->assertNull($updated->email_verified_at);
        $this->assertSame($customer->password, $updated->password);
        $this->assertSame($updated->id, $order->fresh()->user_id);
        $this->assertSame('150.35', $updated->wallet->balance);
        $this->assertFalse(Password::tokenExists($customer, $oldToken));
        Notification::assertSentToTimes($updated, VerifyCustomerEmail::class, 1);

        $this->actingAs($updated)->get($oldLink)->assertForbidden();
        $this->get(route('customer.dashboard.wallets.index'))->assertRedirect(route('verification.notice'));
        $newLink = Notification::sent($updated, VerifyCustomerEmail::class)->sole()->toMail($updated)->actionUrl;
        $this->get($newLink)->assertRedirect(route('home').'?verified=1');
        $this->assertTrue($customer->fresh()->hasVerifiedEmail());
    }

    public function test_password_only_keeps_email_verified_and_revokes_existing_login_and_reset_link(): void
    {
        config(['session.driver' => 'database']);
        Notification::fake();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $customer = User::factory()->create();
        $oldToken = Password::createToken($customer);
        $cookieName = config('session.cookie');
        $login = $this->post('/login', ['email' => $customer->email, 'password' => 'password', 'remember' => true]);
        $login->assertRedirect(route('home'))->assertSessionHas('password_hash_web');
        $sessionCookie = $login->getCookie($cookieName, false)->getValue();
        $rememberName = Auth::guard('web')->getRecallerName();
        $rememberCookie = $login->getCookie($rememberName, false)->getValue();
        $this->flushSession();
        Auth::forgetGuards();

        $this->actingAs($admin)->patch(route('admin.customers.update', $customer), [
            'email' => $customer->email, 'password' => 'new-customer-password',
            'password_confirmation' => 'new-customer-password', 'current_password' => 'password',
        ])->assertSessionHasNoErrors();
        $this->assertTrue($customer->fresh()->hasVerifiedEmail());
        $this->assertTrue(Hash::check('new-customer-password', $customer->fresh()->password));
        $this->assertFalse(Password::tokenExists($customer, $oldToken));
        Notification::assertNothingSent();

        $this->flushSession();
        Auth::forgetGuards();
        $this->withUnencryptedCookies([$cookieName => $sessionCookie, $rememberName => $rememberCookie])
            ->get(route('customer.dashboard.orders.index'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $customer->email, 'password' => 'new-customer-password'])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($customer);
    }

    public function test_editing_both_credentials_keeps_import_activation_required(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $customer = User::factory()->unverified()->create(['password' => 'customer123']);
        $customer->forceFill(['must_change_password' => true])->save();

        $this->actingAs($admin)->patch(route('admin.customers.update', $customer), [
            'email' => 'import-new@example.test', 'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password', 'current_password' => 'password',
        ])->assertSessionHasNoErrors();

        $customer->refresh();
        $this->assertTrue($customer->must_change_password);
        $this->assertFalse($customer->hasVerifiedEmail());
        $this->assertTrue(Hash::check('replacement-password', $customer->password));
        Notification::assertSentToTimes($customer, VerifyCustomerEmail::class, 1);
        $this->actingAs($customer)->get(route('customer.dashboard.orders.index'))->assertRedirect(route('verification.notice'));
        $link = Notification::sent($customer, VerifyCustomerEmail::class)->sole()->toMail($customer)->actionUrl;
        $this->get($link)->assertRedirect(route('password.change'));
        $this->assertFalse($customer->fresh()->hasVerifiedEmail());
        $this->put(route('password.change.update'), [
            'current_password' => 'replacement-password', 'password' => 'my-own-new-password',
            'password_confirmation' => 'my-own-new-password',
        ])->assertRedirect(route('customer.dashboard.orders.index'));
        $this->assertTrue($customer->fresh()->hasVerifiedEmail());
    }

    public function test_credential_edit_validates_admin_confirmation_email_and_password(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $customer = User::factory()->create();
        User::factory()->create(['email' => 'Mixed@example.test']);
        $url = route('admin.customers.update', $customer);
        $this->actingAs($admin)->patch($url, ['email' => 'mixed@example.test', 'current_password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->patch($url, [
            'email' => 'after@example.test', 'password' => 'new-customer-password',
            'password_confirmation' => 'mismatch-password', 'current_password' => 'wrong-password',
        ])->assertSessionHasErrors(['password', 'current_password'])
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation')
            ->assertSessionMissing('_old_input.current_password');
        $this->assertSame($customer->email, $customer->fresh()->email);
        $this->assertSame($customer->password, $customer->fresh()->password);
        Notification::assertNothingSent();
    }

    public function test_credential_edit_is_admin_only_and_limited_to_existing_customers(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $customer = User::factory()->create();
        $data = ['email' => 'after@example.test', 'current_password' => 'password'];

        $this->patch(route('admin.customers.update', $customer), $data)->assertRedirect(route('login'));
        $this->actingAs($customer)->patch(route('admin.customers.update', $customer), $data)->assertForbidden();
        $this->flushSession();
        $this->actingAs($admin)->patch(route('admin.customers.update', $admin), $data)->assertNotFound();
        $customer->delete();
        $this->patch(route('admin.customers.update', $customer), $data)->assertNotFound();
    }
}
