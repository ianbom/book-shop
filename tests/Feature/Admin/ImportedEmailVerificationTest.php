<?php

use App\Models\User;
use App\Notifications\VerifyCustomerEmail;
use App\Services\Admin\OrderImportService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['queue.default' => 'database']);
});

it('queues verification once when an import creates a customer', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    User::factory()->unverified()->create(['email' => 'existing@example.com']);
    $service = app(OrderImportService::class);
    $draft = verificationImportDraft([
        'FIRST' => 'new@example.com',
        'SECOND' => 'new@example.com',
        'EXISTING' => 'existing@example.com',
    ]);

    $this->assertDatabaseCount('jobs', 0);
    DB::transaction(function () use ($service, $draft, $admin) {
        foreach ($draft['groups'] as $group) {
            expect($service->commitGroup($draft, $group['id'], $admin)['status'])->toBe('saved');
        }
        $this->assertDatabaseCount('jobs', 0);
    });
    $service->commitGroup($draft, $draft['groups'][0]['id'], $admin);
    $nextDraft = verificationImportDraft(['THIRD' => 'new@example.com']);
    expect($service->commitGroup($nextDraft, $nextDraft['groups'][0]['id'], $admin)['status'])->toBe('saved');

    $this->assertDatabaseCount('jobs', 1);
    $this->assertDatabaseHas('users', ['email' => 'new@example.com', 'email_verified_at' => null]);
});

it('discards the verification job when the first import rolls back', function () {
    $draft = verificationImportDraft(['ROLLBACK' => 'rollback@example.com']);
    $admin = User::factory()->create(['role' => 'admin']);
    DB::unprepared("CREATE TEMP TRIGGER fail_verification_import BEFORE INSERT ON orders BEGIN SELECT RAISE(ABORT, 'injected order failure'); END");

    try {
        expect(fn () => app(OrderImportService::class)->commitGroup($draft, $draft['groups'][0]['id'], $admin))
            ->toThrow(QueryException::class);
    } finally {
        DB::unprepared('DROP TRIGGER fail_verification_import');
    }

    $this->assertDatabaseMissing('users', ['email' => 'rollback@example.com']);
    $this->assertDatabaseCount('jobs', 0);
});

it('queues verification for a newly registered customer with a database-default role', function () {
    $customer = User::create(['name' => 'Customer', 'email' => 'registered@example.com', 'password' => 'a-long-password']);

    event(new Registered($customer));

    $this->assertDatabaseCount('jobs', 1);
});

it('generates a signed link and skips queued mail for old addresses and verified customers', function () {
    $customer = User::factory()->unverified()->create()->refresh();
    $notification = new VerifyCustomerEmail($customer->email);
    $url = $notification->toMail($customer)->actionUrl;

    expect(URL::hasValidSignature(Request::create($url)))->toBeTrue()
        ->and($notification->shouldSend($customer))->toBeTrue();

    $customer->email_verified_at = now();
    expect($notification->shouldSend($customer))->toBeFalse();

    $customer->forceFill(['email' => 'changed@example.com', 'email_verified_at' => null]);
    expect($notification->shouldSend($customer))->toBeFalse();
});

function verificationImportDraft(array $orders): array
{
    $path = tempnam(sys_get_temp_dir(), 'verification-import-');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->getCurrentSheet()->setName('Sheet1');
    $writer->addRow(Row::fromValues(OrderImportService::HEADERS));
    foreach ($orders as $code => $email) {
        $writer->addRow(Row::fromValues([$code, $email, 'Customer', 'Buku', 'PO-01', 'Novel', '1', '60000', '0', '0', '0', '60000', '2026-12', '01234', 'Jalan Lama', 'processing', '300', '']));
    }
    $writer->close();

    try {
        return app(OrderImportService::class)->read($path);
    } finally {
        unlink($path);
    }
}
