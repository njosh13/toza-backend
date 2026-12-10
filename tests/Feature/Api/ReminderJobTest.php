<?php

declare(strict_types=1);

use App\Domain\Notifications\ReminderRunner;
use App\Enums\FirmRole;
use App\Enums\MatterType;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Estimate;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\OrderCalendar;

/*
 * The daily reminder job (api-contract section 13): lead buckets, idempotency, the recipients, the interest nudges,
 * and that it never crosses firms.
 */

function remDay(int $plusDays = 0): string
{
    return OrderCalendar::make()->addDays(OrderCalendar::make()->todayString(), $plusDays)->format('Y-m-d');
}

beforeEach(function () {
    seedPublishedAro();

    $this->firm = Firm::factory()->create();
    $this->partner = $this->actingAsMember(FirmRole::Partner, $this->firm);

    $this->amina = User::factory()->create(['current_firm_id' => $this->firm->id, 'is_advocate' => true]);
    $this->firm->users()->attach($this->amina, ['role' => FirmRole::Associate->value]);

    $this->client = Client::factory()->create(['firm_id' => $this->firm->id, 'full_name' => 'Acme Holdings', 'client_number' => 'CL-ACME']);
    $this->matter = Matter::factory()->create(['firm_id' => $this->firm->id, 'client_id' => $this->client->id, 'responsible_advocate_id' => $this->amina->id, 'matter_type' => MatterType::Conveyance]);

    $this->bill = fn (int $deemedIn, string $number = 'BILL-R-1') => Bill::factory()->issued($number, remDay($deemedIn - 30))->create(['matter_id' => $this->matter->id, 'created_by' => $this->amina->id, 'deemed_agreed_on' => remDay($deemedIn)]);
    $this->notes = fn (?string $type = null) => UserNotification::withoutGlobalScopes()->when($type, fn ($q) => $q->where('type', $type))->orderBy('created_at')->get();
});

it('picks the smallest lead that is at least the days remaining', function (int $days, int $expected) {
    expect(ReminderRunner::bucket($days, [7, 3, 1]))->toBe($expected);
})->with([[7, 7], [5, 7], [4, 7], [3, 3], [2, 3], [1, 1], [0, 1]]);

it('warns the advocate that a bill is about to be deemed agreed, once per lead bucket', function () {
    $bill = ($this->bill)(5);

    $this->artisan('reminders:send')->assertSuccessful();
    $this->artisan('reminders:send')->assertSuccessful();

    $notes = ($this->notes)('bill_deemed_agreed_soon');
    expect($notes)->toHaveCount(1)
        ->and($notes[0]->user_id)->toBe($this->amina->id)
        ->and($notes[0]->key)->toBe("deemed_soon:{$bill->id}:7")
        ->and($notes[0]->link_id)->toBe($bill->id);
});

it('is quiet when the deemed-agreement date is far off, already passed, or the bill is disputed', function () {
    ($this->bill)(20, 'BILL-FAR');
    ($this->bill)(-3, 'BILL-PAST');
    ($this->bill)(2, 'BILL-DISPUTED')->forceFill(['disputed_on' => remDay(-1), 'status' => 'disputed'])->save();

    $this->artisan('reminders:send')->assertSuccessful();

    expect(($this->notes)('bill_deemed_agreed_soon'))->toHaveCount(0);
});

it('sends the next bucket on a later day instead of repeating', function () {
    $bill = ($this->bill)(5);
    $this->artisan('reminders:send')->assertSuccessful();

    $this->travelTo(now()->addDays(3));
    $this->artisan('reminders:send')->assertSuccessful();

    expect(($this->notes)('bill_deemed_agreed_soon')->pluck('key')->all())->toBe(["deemed_soon:{$bill->id}:7", "deemed_soon:{$bill->id}:3"]);
});

it('says an estimate is expiring', function () {
    $this->actingAs($this->amina);
    $estimate = $this->postJson('/api/v1/estimates', ['matter_type' => 'conveyance', 'matter_date' => '2026-11-05', 'client_id' => $this->client->id, 'prospect' => null, 'inputs' => ['consideration' => 1_250_000_000]])->assertCreated()->json('data');
    $this->postJson("/api/v1/estimates/{$estimate['id']}/send", ['sent_on' => remDay(-10), 'valid_until' => remDay(2)])->assertOk();

    $this->artisan('reminders:send')->assertSuccessful();

    $notes = ($this->notes)('estimate_expiring');
    expect($notes)->toHaveCount(1)->and($notes[0]->key)->toBe("estimate_expiring:{$estimate['id']}:3")->and(Estimate::query()->count())->toBe(1);
});

it('nudges once, weekly, about unclaimed interest, and once about claimed interest', function () {
    $unclaimed = ($this->bill)(-10, 'BILL-U');
    $claimed = ($this->bill)(-10, 'BILL-C');
    $claimed->forceFill(['interest_claimed_on' => remDay(-2)])->save();

    $this->artisan('reminders:send')->assertSuccessful();
    $this->artisan('reminders:send')->assertSuccessful();

    expect(($this->notes)('interest_unclaimed')->pluck('key')->all())->toBe(["interest_unclaimed:{$unclaimed->id}:1"])
        ->and(($this->notes)('interest_accruing')->pluck('key')->all())->toBe(["interest_accruing:{$claimed->id}"]);

    $this->travelTo(now()->addDays(7));
    $this->artisan('reminders:send')->assertSuccessful();

    expect(($this->notes)('interest_unclaimed'))->toHaveCount(2)->and(($this->notes)('interest_accruing'))->toHaveCount(1);
});

it('stops the interest nudges once the bill is paid in full', function () {
    $bill = ($this->bill)(-10);
    $this->postJson("/api/v1/bills/{$bill->id}/payments", ['amount' => 116_000_00, 'paid_on' => remDay(), 'method' => 'mpesa'])->assertCreated();
    UserNotification::withoutGlobalScopes()->delete();

    $this->artisan('reminders:send')->assertSuccessful();

    expect(($this->notes)('interest_unclaimed'))->toHaveCount(0);
});

it('nudges about a matter completed two weeks ago that was never billed', function () {
    $this->matter->forceFill(['status' => 'completed', 'completed_on' => remDay(-15)])->save();

    $this->artisan('reminders:send')->assertSuccessful();
    $this->artisan('reminders:send')->assertSuccessful();

    $notes = ($this->notes)('no_bill_after_completion');
    expect($notes)->toHaveCount(1)->and($notes[0]->key)->toBe("no_bill:{$this->matter->id}");
});

it('does not nudge about a recently completed matter, or one with an issued bill', function () {
    $this->matter->forceFill(['status' => 'completed', 'completed_on' => remDay(-3)])->save();
    $this->artisan('reminders:send')->assertSuccessful();
    expect(($this->notes)('no_bill_after_completion'))->toHaveCount(0);

    $this->matter->forceFill(['completed_on' => remDay(-20)])->save();
    ($this->bill)(20);
    $this->artisan('reminders:send')->assertSuccessful();
    expect(($this->notes)('no_bill_after_completion'))->toHaveCount(0);
});

it('uses each firm\'s own lead days and never mixes firms', function () {
    $other = Firm::factory()->create(['defaults' => ['reminder_lead_days' => [2]]]);
    $otherPartner = User::factory()->create(['current_firm_id' => $other->id]);
    $other->users()->attach($otherPartner, ['role' => FirmRole::Partner->value]);
    $otherClient = Client::factory()->create(['firm_id' => $other->id, 'client_number' => 'CL-O']);
    $otherMatter = Matter::factory()->create(['firm_id' => $other->id, 'client_id' => $otherClient->id, 'responsible_advocate_id' => $otherPartner->id, 'matter_type' => MatterType::Conveyance]);
    $theirs = Bill::factory()->issued('BILL-O-1', remDay(-28))->create(['matter_id' => $otherMatter->id, 'created_by' => $otherPartner->id, 'deemed_agreed_on' => remDay(2)]);
    $mine = ($this->bill)(5);

    $this->artisan('reminders:send')->assertSuccessful();

    $byUser = ($this->notes)('bill_deemed_agreed_soon')->pluck('key', 'user_id')->all();
    expect($byUser)->toBe([$this->amina->id => "deemed_soon:{$mine->id}:7", $otherPartner->id => "deemed_soon:{$theirs->id}:2"]);
});