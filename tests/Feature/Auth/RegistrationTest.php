<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\VerifyCustomerEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get(route('register'));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/register'));
    }

    public function test_new_customers_must_verify_their_email_before_accessing_the_account(): void
    {
        Notification::fake();
        $response = $this->withSession(['url.intended' => '/admin'])->post(route('register.store'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => 'admin',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('verification.notice'));
        $response->assertSessionMissing('url.intended');
        $this->assertDatabaseHas('users', ['email' => 'test@example.com', 'role' => 'customer']);
        $customer = User::where('email', 'test@example.com')->firstOrFail();
        Notification::assertSentToTimes($customer, VerifyCustomerEmail::class, 1);
        $this->assertFalse($customer->hasVerifiedEmail());
        $this->get('/customer/dashboard/orders')->assertRedirect(route('verification.notice'));
        $this->get('/customer/dashboard/wallets')->assertRedirect(route('verification.notice'));
        $this->post('/cart/items')->assertRedirect(route('verification.notice'));
        $this->getJson('/api/user')->assertForbidden();
        $this->get('/books')->assertOk();

        $link = Notification::sent($customer, VerifyCustomerEmail::class)->sole()->toMail($customer)->actionUrl;
        $this->get($link)->assertRedirect(route('home').'?verified=1');
        $this->assertTrue($customer->fresh()->hasVerifiedEmail());
        $this->get('/customer/dashboard/orders')->assertOk();
    }
}
