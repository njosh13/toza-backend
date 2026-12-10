<?php

declare(strict_types=1);

use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Mail\NotificationMail;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\OrderCalendar;
use Illuminate\Support\Facades\Mail;

/*
 * Notifications (api-contract section 13): events notify the right people, the list and read endpoints are personal,
 * preferences switch types and email on and off.
 */

function noteDay(int $plusDays = 0): string
{
    return OrderCalendar::make()->addDays(OrderCalendar::make()->todayString(), $plusDays)->format('Y-m-d');
}

beforeEach(function () {
    seedPublishedAro();

    $this->firm = Firm::factory()->create();
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);

    $make = function (FirmRole $role): User {
        $user = User::factory()->create(['current_firm_id' => $this->firm->id, 'is_advocate' => true]);
        $this->firm->users()->attach($user, ['role' => $role->value]);

        return $user;
    };
    $this->amina = $make(FirmRole::Associate);
    $this->zawadi = $make(FirmRole::Associate);
    $this->accounts = $make(FirmRole::Accounts);

    $this->client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings', 'client_number' => 'CL-ACME']);
    $this->matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->amina->id, 'matter_type' => MatterType::Conveyance]);

    $this->bill = fn () => Bill::factory()->issued('BILL-N-1', noteDay(-5))->create(['matter_id' => $this->matter->id, 'created_by' => $this->amina->id, 'deemed_agreed_on' => noteDay(25)]);
});

it('tells the matter\'s advocate when a payment is recorded, and not the person who recorded it', function () {
    $bill = ($this->bill)();

    $this->postJson("/api/v1/bills/{$bill->id}/payments", ['amount' => 10_000_00, 'paid_on' => noteDay(), 'method' => 'mpesa'])->assertCreated();

    $this->actingAs($this->amina);
    $list = $this->getJson('/api/v1/notifications')->assertOk();
    assertContract($list, 'notificationListResponse');
    $list->assertJsonPath('meta.unread_count', 1)->assertJsonPath('data.0.type', 'payment_recorded')->assertJsonPath('data.0.link.kind', 'bill')->assertJsonPath('data.0.link.id', $bill->id);

    $this->actingAs($this->partner);
    expect($this->getJson('/api/v1/notifications')->json('data'))->toBe([]);
});

it('tells the advocate when a bill is disputed', function () {
    $bill = ($this->bill)();

    $this->postJson("/api/v1/bills/{$bill->id}/dispute", ['disputed_on' => noteDay(), 'reason' => 'Too high'])->assertOk();

    $this->actingAs($this->amina);
    $this->getJson('/api/v1/notifications?filter[type]=bill_disputed')->assertOk()->assertJsonCount(1, 'data');
});

it('falls back to the bill\'s author, then to the partners, when the matter has no advocate', function () {
    $this->matter->forceFill(['responsible_advocate_id' => null])->save();
    $bill = ($this->bill)();

    $this->actingAs($this->accounts);
    $this->postJson("/api/v1/bills/{$bill->id}/payments", ['amount' => 10_000_00, 'paid_on' => noteDay(), 'method' => 'mpesa'])->assertCreated();

    $this->actingAs($this->amina);
    $this->getJson('/api/v1/notifications')->assertJsonCount(1, 'data');

    $bill->forceFill(['created_by' => null])->save();
    $this->actingAs($this->accounts);
    $this->postJson("/api/v1/bills/{$bill->id}/payments", ['amount' => 5_000_00, 'paid_on' => noteDay(), 'method' => 'mpesa'])->assertCreated();

    $this->actingAs($this->partner);
    $this->getJson('/api/v1/notifications')->assertJsonCount(1, 'data');
});

it('marks one notification read, then all; and cannot read anyone else\'s', function () {
    $bill = ($this->bill)();
    $this->postJson("/api/v1/bills/{$bill->id}/payments", ['amount' => 1_000_00, 'paid_on' => noteDay(), 'method' => 'mpesa'])->assertCreated();
    $this->postJson("/api/v1/bills/{$bill->id}/payments", ['amount' => 2_000_00, 'paid_on' => noteDay(), 'method' => 'mpesa'])->assertCreated();

    $this->actingAs($this->amina);
    $ids = $this->getJson('/api/v1/notifications')->json('data.*.id');
    expect($ids)->toHaveCount(2);

    $this->postJson("/api/v1/notifications/{$ids[0]}/read")->assertOk()->assertJsonPath('data.read_at', fn ($v) => $v !== null);
    $this->getJson('/api/v1/notifications')->assertJsonPath('meta.unread_count', 1);
    $this->getJson('/api/v1/notifications?filter[unread]=true')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/auth/me')->assertJsonPath('data.unread_notifications_count', 1);

    $this->actingAs($this->zawadi);
    $this->postJson("/api/v1/notifications/{$ids[1]}/read")->assertNotFound();
    $this->postJson('/api/v1/notifications/not-a-uuid/read')->assertNotFound();

    $this->actingAs($this->amina);
    $this->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('data.unread_count', 0)->assertJsonPath('data.updated', 1);
    $this->getJson('/api/v1/notifications?filter[unread]=true')->assertJsonCount(0, 'data');
});

it('has preferences: email off by default, types on, and a type can be switched off', function () {
    $this->actingAs($this->amina);

    $prefs = $this->getJson('/api/v1/notification-preferences')->assertOk();
    assertContract($prefs, 'notificationPreferencesResponse');
    $prefs->assertJsonPath('data.email_reminders_enabled', false)->assertJsonPath('data.types.payment_recorded', true);

    $this->putJson('/api/v1/notification-preferences', ['types' => ['payment_recorded' => false]])->assertOk()->assertJsonPath('data.types.payment_recorded', false)->assertJsonPath('data.types.bill_disputed', true);
    $this->putJson('/api/v1/notification-preferences', ['types' => ['nonsense' => true]])->assertUnprocessable();
});

it('emails only people who opted in, and not for a type they switched off', function () {
    Mail::fake();
    $this->amina->forceFill(['email_reminders_enabled' => true])->save();
    $this->zawadi->forceFill(['email_reminders_enabled' => true, 'notification_types' => ['payment_recorded' => false]])->save();
    $this->matter->forceFill(['responsible_advocate_id' => $this->amina->id])->save();

    $bill = ($this->bill)();
    $this->postJson("/api/v1/bills/{$bill->id}/payments", ['amount' => 1_000_00, 'paid_on' => noteDay(), 'method' => 'mpesa'])->assertCreated();

    Mail::assertQueued(NotificationMail::class, 1);
    Mail::assertQueued(NotificationMail::class, fn (NotificationMail $m) => $m->hasTo($this->amina->email));

    expect(UserNotification::query()->whereNotNull('emailed_at')->count())->toBe(1);
});