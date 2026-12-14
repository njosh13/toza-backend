<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Aro\Models\AroVersion;
use App\Domain\Billing\BillDraft;
use App\Domain\Billing\BillWorkflow;
use App\Domain\Billing\PaymentWorkflow;
use App\Domain\Calculation\CalculationInput;
use App\Domain\Documents\DocumentSubjects;
use App\Domain\Estimate\EngagementLetterWorkflow;
use App\Domain\Estimate\EstimateDraft;
use App\Domain\Estimate\EstimateWorkflow;
use App\Domain\Taxation\TaxationWorkflow;
use App\Enums\CourtLevel;
use App\Enums\FirmRole;
use App\Enums\Forum;
use App\Enums\MatterType;
use App\Enums\PaymentMethod;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Estimate;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\User;
use App\Tenancy\CurrentFirm;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

/**
 * Two firms. Kimondo & Co.: an admin, two partners, two associates and an accounts clerk, with six clients
 * (individual, corporate, withholding agent, VAT-exempt, government) and thirteen matters covering all twelve
 * matter types and all three statuses, some with priced work. Responsibility is spread so the ownership scope
 * has something to hide: Amina and Zawadi own three each, the partners and nobody own the rest. The firm
 * profile carries placeholder wording and non-default settings. Mutua & Partners: one partner, one client and
 * different settings. Local development only; the published ARO version is force-published.
 */
final class DemoSeeder extends Seeder
{
    private function user(string $email, string $name, bool $isAdvocate = false): User
    {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => 'password', 'email_verified_at' => now()],
        );
        $user->forceFill(['is_advocate' => $isAdvocate, 'active' => true])->save();

        return $user;
    }

    public function run(): void
    {
        // The demo team: one user per contract role, plus a second associate so
        // the ownership scope has something to hide. Every password is "password".
        $admin = $this->user('admin@example.com', 'Grace Njeri');
        $wanjiru = $this->user('test@example.com', 'Wanjiru Kimondo', isAdvocate: true);
        $peter = $this->user('partner@example.com', 'Peter Otieno', isAdvocate: true);
        $amina = $this->user('associate@example.com', 'Amina Hassan', isAdvocate: true);
        $zawadi = $this->user('associate2@example.com', 'Zawadi Njoki', isAdvocate: true);
        $brian = $this->user('accounts@example.com', 'Brian Mwangi');

        $firm = Firm::query()->firstOrCreate(
            ['name' => 'Kimondo & Co. Advocates'],
            ['kra_pin' => 'P051234567X', 'lsk_firm_number' => 'LSK/F/1234', 'address' => "Reinsurance Plaza, 4th Floor\nTaifa Road, Nairobi", 'email' => 'accounts@kimondo.co.ke', 'phone' => '+254 700 000 000', 'vat_registered' => true, 'bill_number_prefix' => 'KC'],
        );
        $firm->users()->syncWithoutDetaching([
            $admin->id => ['role' => FirmRole::Admin->value],
            $wanjiru->id => ['role' => FirmRole::Partner->value],
            $peter->id => ['role' => FirmRole::Partner->value],
            $amina->id => ['role' => FirmRole::Associate->value],
            $zawadi->id => ['role' => FirmRole::Associate->value],
            $brian->id => ['role' => FirmRole::Accounts->value],
        ]);
        foreach ([$admin, $wanjiru, $peter, $amina, $zawadi, $brian] as $member) {
            $member->forceFill(['current_firm_id' => $firm->id])->save();
        }

        $this->firmSettings($firm, wording: true, defaults: ['require_second_reviewer' => false, 'floor_protection_mode' => 'warn', 'reminder_lead_days' => [7, 3, 1]], website: 'https://kimondo.co.ke');

        $this->secondFirm();

        app(CurrentFirm::class)->set($firm);

        $version = AroVersion::current();
        if ($version !== null && ! $version->isPublished()) {
            $version->forceFill(['status' => AroVersion::STATUS_REVIEWED, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'published_by' => $wanjiru->id, 'published_at' => now()])->save();
            $version->forceFill(['status' => AroVersion::STATUS_PUBLISHED])->save();
        }

        if (Client::query()->exists()) {
            return;
        }

        $wanjiku = Client::create(['full_name' => 'Wanjiku Njeri', 'client_number' => 'CL-0001', 'client_type' => 'individual', 'id_number' => '12345678', 'kra_pin' => 'A012345678B', 'email' => 'wanjiku@example.com', 'phone' => '+254 711 111 111']);
        $acme = Client::create(['full_name' => 'Acme Holdings Ltd', 'client_number' => 'CL-0002', 'client_type' => 'company', 'kra_pin' => 'P000111222Y', 'email' => 'legal@acme.co.ke', 'address' => 'Westlands, Nairobi', 'is_withholding_agent' => true]);
        $savanna = Client::create(['full_name' => 'Savanna Logistics Ltd', 'client_number' => 'CL-0003', 'client_type' => 'company', 'kra_pin' => 'P051777666C', 'email' => 'directors@savanna.co.ke', 'phone' => '+254 722 333 444', 'address' => 'Mombasa Road, Nairobi']);
        $mission = Client::create(['full_name' => "St. Luke's Mission Hospital", 'client_number' => 'CL-0004', 'client_type' => 'company', 'kra_pin' => 'P051555444D', 'email' => 'admin@stlukes.or.ke', 'is_vat_exempt' => true, 'vat_exemption_reference' => 'KRA/EXM/2026/014']);
        $county = Client::create(['full_name' => 'County Government of Kajiado', 'client_number' => 'CL-0005', 'client_type' => 'government', 'kra_pin' => 'P051999888K', 'email' => 'legal@kajiado.go.ke', 'is_vat_exempt' => true, 'vat_exemption_reference' => 'KRA/EXM/2026/031']);
        $kamau = Client::create(['full_name' => 'Joseph Kamau (Estate)', 'client_number' => 'CL-0006', 'client_type' => 'individual', 'id_number' => '8765432', 'phone' => '+254 733 555 666']);

        Matter::create(['client_id' => $wanjiku->id, 'responsible_advocate_id' => $amina->id, 'title' => 'Purchase of LR No. 209/1234, Kileleshwa', 'reference' => 'CONV/2026/014', 'court_level' => CourtLevel::None, 'value_cents' => 10_000_000_00, 'opened_on' => now()->subDays(20)->toDateString()]);
        Matter::create(['client_id' => $acme->id, 'responsible_advocate_id' => $zawadi->id, 'title' => 'Acme Holdings Ltd v. Bora Traders — recovery of KES 5,000,000', 'reference' => 'LIT/2026/007', 'court_level' => CourtLevel::HighCourt, 'cause_number' => 'HCCC E123 of 2026', 'value_cents' => 5_000_000_00, 'opened_on' => now()->subDays(60)->toDateString()]);
        Matter::create(['client_id' => $acme->id, 'responsible_advocate_id' => $peter->id, 'title' => 'Opinion on lease renewal — Ngong Road premises', 'reference' => 'GEN/2026/031', 'court_level' => CourtLevel::None, 'opened_on' => now()->subDays(5)->toDateString()]);

                // Workflow steps without an explicit user (a client accepting an estimate, a letter being signed) are audited
        // against whoever is signed in, so the history reads as the senior partner's work rather than as anonymous.
        auth()->setUser($peter);

        try {
            $this->moreMatters($firm, compact('wanjiku', 'acme', 'savanna', 'mission', 'county', 'kamau'), compact('peter', 'amina', 'zawadi'));
            $this->estimatesAndLetters($firm->refresh(), compact('wanjiku', 'acme', 'savanna', 'mission', 'county', 'kamau'), compact('peter', 'amina'));
            $this->billsAndPayments($firm, compact('wanjiru', 'peter', 'amina', 'zawadi'));
            $this->documents(compact('peter', 'amina'));
        } finally {
            auth()->forgetGuards();
        }
    }

    /**
     * An estimate in every status (including a prospect's and a revised one) and an engagement letter in each
     * status, all made through the same workflow the API uses. Dates are relative to today.
     *
     * @param  array<string, Client>  $c
     * @param  array<string, User>  $u
     */
    private function estimatesAndLetters(Firm $firm, array $c, array $u): void
    {
        $workflow = app(EstimateWorkflow::class);
        $letters = app(EngagementLetterWorkflow::class);
        $day = fn (int $ago): string => now()->subDays($ago)->toDateString();
        $matter = fn (string $reference): Matter => Matter::query()->where('reference', $reference)->firstOrFail();

        $make = function (User $author, MatterType $type, array $inputs, ?Client $client, ?Matter $matter = null, array $extra = [], ?array $prospect = null, ?string $notes = null) use ($workflow, $firm): Estimate {
            $input = new CalculationInput(
                matterType: $type,
                matterDate: now()->toDateString(),
                basis: $extra['basis'] ?? $type->defaultBasis(),
                inputs: $inputs,
                hourly: $extra['hourly'] ?? null,
                clientId: $client?->id,
                taxFlags: ['is_vat_exempt' => false, 'is_withholding_agent' => false],
                litigation: $extra['litigation'] ?? null,
            );

            return $workflow->create(new EstimateDraft($input, $client?->id, $prospect, $matter?->id, $notes), $author, $firm);
        };

        // Accepted, with a signed engagement letter: the sale.
        $sale = $matter('CONV/2026/014');
        $accepted = $make($u['amina'], MatterType::Conveyance, ['consideration' => 10_000_000_00], $c['wanjiku'], $sale, notes: 'Purchase of LR No. 209/1234.');
        $workflow->send($accepted, $u['amina'], $day(18), null, null);
        $workflow->accept($accepted, $day(15));
        $letter = $letters->create($sale, null, $accepted->id, $u['amina']);
        $letters->issue($letter, $day(14));
        $letters->sign($letter, $day(12));

        // A draft litigation estimate for the suit: items on the default heads, a certificate and a payment into court.
        $make($u['amina'], MatterType::HighCourtLitigation, ['sum_claimed' => 5_000_000_00], $c['acme'], $matter('LIT/2026/007'), [
            'litigation' => [
                'costs_basis' => 'party_and_party',
                'items' => [['kind' => 'drawing', 'quantity' => 14, 'description' => 'Plaint'], ['kind' => 'attendance', 'quantity' => 3]],
                'certificates' => ['multiple_advocates' => ['reference' => 'Ruling of 12 March 2026']],
                'payment_into_court' => ['amount' => 2_000_000_00],
            ],
        ], notes: 'Defended suit: two advocates certified, KES 2,000,000 paid into court.');
        // Sent, with an issued letter: the lease.
        $lease = $matter('LEASE/2026/009');
        $sent = $make($u['peter'], MatterType::Lease, ['annual_rent' => 4_800_000_00], $c['acme'], $lease);
        $workflow->send($sent, $u['peter'], $day(5), null, null);
        $letter = $letters->create($lease, 'Preparation of the lease of the Westlands office suite.', $sent->id, $u['peter']);
        $letters->issue($letter, $day(4));

        // Converted, with a draft letter: the incorporation.
        $corp = $matter('CORP/2026/004');
        $converted = $make($u['amina'], MatterType::CompanyFormation, ['nominal_capital' => 1_000_000_00], $c['savanna'], $corp);
        $workflow->send($converted, $u['amina'], $day(44), $day(14), null);
        $workflow->accept($converted, $day(42));
        $workflow->convert($converted, $u['amina'], null, null);
        $letters->create($corp, null, $converted->id, $u['amina']);

        // Declined with a reason: the trade mark.
        $declined = $make($u['amina'], MatterType::TradeMark, ['classes' => 2], $c['savanna'], $matter('TM/2026/012'));
        $workflow->send($declined, $u['amina'], $day(10), null, null);
        $workflow->decline($declined, 'The client found the fee too high and will instruct another firm.');

        // A draft: Schedule 5 hourly on a Schedule 5 matter.
        $make($u['peter'], MatterType::GeneralBusiness, [], $c['acme'], $matter('GEN/2026/031'), ['hourly' => ['hours' => 10, 'rate' => 12_000_00]]);

        // Rule 22 election: Schedule 5 hourly chosen for a probate matter (Schedule 10), sent.
        $election = $make($u['amina'], MatterType::ProbateAdministration, ['estate_value' => 18_500_000_00], $c['kamau'], $matter('PROB/2026/006'), ['basis' => 'schedule5_hourly', 'hourly' => ['hours' => 20, 'rate' => 10_000_00]]);
        $workflow->send($election, $u['amina'], $day(3), null, null);

        // A prospect's estimate (no client record yet), sent.
        $prospect = $make($u['peter'], MatterType::Conveyance, ['consideration' => 6_500_000_00], null, null, prospect: ['name' => 'Njoroge Properties Ltd', 'email' => 'info@njoroge.co.ke', 'phone' => '+254 700 123 456', 'is_vat_exempt' => false, 'is_withholding_agent' => true]);
        $workflow->send($prospect, $u['peter'], $day(2), null, null);

        // Expired: sent long ago, valid for 30 days, then the daily job ran.
        $expired = $make($u['peter'], MatterType::Conveyance, ['consideration' => 3_000_000_00], $c['county']);
        $workflow->send($expired, $u['peter'], $day(60), null, null);
        $workflow->expireDue();

        // Revised: v1 (superseded) and v2 (a draft).
        $v1 = $make($u['amina'], MatterType::Lease, ['annual_rent' => 1_200_000_00], $c['mission']);
        $workflow->send($v1, $u['amina'], $day(8), null, null);
        $workflow->revise($v1, $u['amina']);
    }

    /**
     * A bill in every lifecycle and settlement state, made through the same workflows the API uses, with the clock
     * set back to the day each step happened so issue dates, deemed-agreement dates and receipts read naturally.
     * (No taxed bill: only a taxation decision, Phase 8, can make one.)
     *
     * @param  array<string, User>  $u
     */
    private function billsAndPayments(Firm $firm, array $u): void
    {
        $bills = app(BillWorkflow::class);
        $payments = app(PaymentWorkflow::class);
        $day = fn (int $ago): string => now()->subDays($ago)->toDateString();
        $matter = fn (string $reference): Matter => Matter::query()->where('reference', $reference)->firstOrFail();

        // Runs $step as though it were $ago days ago, so dates and numbers are stamped then.
        $at = function (int $ago, Closure $step) {
            $then = now()->subDays($ago);
            Carbon::setTestNow($then);
            CarbonImmutable::setTestNow($then);

            try {
                return $step();
            } finally {
                Carbon::setTestNow();
                CarbonImmutable::setTestNow();
            }
        };

        $make = function (User $author, Matter $matter, MatterType $type, array $inputs, array $extra = [], array $disbursements = [], ?string $notes = null) use ($bills, $firm): Bill {
            $input = new CalculationInput(
                matterType: $type,
                matterDate: now()->toDateString(),
                basis: $extra['basis'] ?? $type->defaultBasis(),
                inputs: $inputs,
                hourly: $extra['hourly'] ?? null,
                clientId: $matter->client_id,
                taxFlags: ['is_vat_exempt' => false, 'is_withholding_agent' => false],
                disbursements: $disbursements,
            );

            return $bills->create(new BillDraft($input, $matter->client_id, $matter->id, null, $notes), $author, $firm);
        };

        // Reviewed by a partner, then issued and delivered `$delivered` days ago (issued the same day).
        $issue = function (Bill $bill, User $partner, int $delivered) use ($bills, $at): Bill {
            return $at($delivered, function () use ($bills, $bill, $partner): Bill {
                $bills->review($bill, $partner, null);

                return $bills->issue($bill, $partner, now()->toDateString());
            });
        };

        $pay = fn (Bill $bill, int $percent, int $ago, PaymentMethod $method, string $reference) => $at($ago, fn () => $payments->record($bill->refresh(), $u['wanjiru'], intdiv($bill->total_cents * $percent, 100), now()->toDateString(), $method, $reference));

        // Agreed (deemed), part-paid with a mistaken payment voided, interest claimed: the sale.
        $sale = $make($u['amina'], $matter('CONV/2026/014'), MatterType::Conveyance, ['consideration' => 10_000_000_00], disbursements: [['description' => 'Stamp duty (4%)', 'amount' => 400_000_00], ['description' => 'Registration fees and searches', 'amount' => 5_500_00]], notes: 'Purchase of LR No. 209/1234.');
        $issue($sale, $u['peter'], 50);
        $pay($sale, 30, 35, PaymentMethod::Mpesa, 'SJK4X9T2LP');
        $mistake = $pay($sale, 10, 20, PaymentMethod::Bank, 'DUPLICATE-TRANSFER');
        $payments->void($mistake, $u['peter'], 'Entered twice: the transfer was already recorded.');
        $pay($sale, 20, 12, PaymentMethod::Bank, 'EFT/20261105/884');

        // Disputed, taxation applied for: the High Court suit.
        $suit = $make($u['zawadi'], $matter('LIT/2026/007'), MatterType::HighCourtLitigation, ['sum_claimed' => 5_000_000_00], disbursements: [['description' => 'Court filing fees', 'amount' => 20_000_00]]);
        $issue($suit, $u['wanjiru'], 70);
        $at(40, fn () => $bills->dispute($suit->refresh(), now()->toDateString(), 'The client says the instruction fee was agreed at a lower figure.', now()->toDateString()));
    
        // Taxed: the suit's case was decided 12 days ago with part of the first fee taken off, and the Rule 11 objection filed.
        $taxation = app(TaxationWorkflow::class);
        $case = $at(40, fn () => $taxation->start($suit->refresh(), $u['wanjiru'], ['applied_for_on' => now()->toDateString(), 'taxing_officer' => 'Hon. Deputy Registrar Mwangi']));
        $first = $case->items()->where('kind', 'fee')->orderByDesc('claimed_cents')->firstOrFail();
        $at(15, fn () => $taxation->updateItem($case, $first, $u['wanjiru'], ['taxed_off' => intdiv($first->claimed_cents, 10), 'reason' => 'Reduced: the matter did not call for the higher scale.']));
        $at(12, fn () => $taxation->decide($case->refresh(), $u['wanjiru'], ['decision_on' => now()->toDateString(), 'costs_of_taxation' => 3_000_00]));
        $at(8, fn () => $taxation->reasonsReceived($case->refresh(), $u['wanjiru'], now()->toDateString()));
        $at(3, fn () => $taxation->updateObjection($case->objections()->where('type', 'to_decision')->firstOrFail(), $u['wanjiru'], ['filed_on' => now()->toDateString(), 'outcome' => 'pending', 'notes' => 'Objection filed at the High Court registry.']));
        $at(3, fn () => $taxation->addCertificate($case->refresh(), $u['wanjiru'], ['type' => 'change_of_advocates_62A', 'details' => ['previous_advocate' => 'Kamau & Associates', 'change_date' => now()->subDays(90)->toDateString(), 'notes' => 'Took over the file after the first mention.']]));

        $lease = $make($u['peter'], $matter('LEASE/2026/009'), MatterType::Lease, ['annual_rent' => 4_800_000_00], disbursements: [['description' => 'Stamp duty on the lease', 'amount' => 48_000_00]]);
        $issue($lease, $u['peter'], 10);

        // Disputed, taxation open: a voucher is still to be filed for the stamp duty.
        $at(6, fn () => $bills->dispute($lease->refresh(), now()->toDateString(), 'The client questions the stamp duty paid.', null));
        $openCase = $at(5, fn () => $taxation->start($lease->refresh(), $u['peter'], ['applied_for_on' => now()->toDateString(), 'costs_order_on' => now()->subDays(30)->toDateString()]));
        $png = tempnam(sys_get_temp_dir(), 'voucher');
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $taxation->addVoucher($openCase, $u['peter'], new UploadedFile($png, 'stamp-duty-receipt.png', 'image/png', null, true), $openCase->items()->where('kind', 'disbursement')->value('id'), 'KRA stamp duty receipt');
        @unlink($png);


        // Agreed expressly and paid in full: the incorporation.
        $corp = $make($u['amina'], $matter('CORP/2026/004'), MatterType::CompanyFormation, ['nominal_capital' => 1_000_000_00], disbursements: [['description' => 'Name search and reservation', 'amount' => 1_000_00]]);
        $issue($corp, $u['wanjiru'], 35);
        $at(30, fn () => $bills->agree($corp->refresh(), now()->toDateString()));
        $pay($corp, 100, 25, PaymentMethod::Mpesa, 'SJN7R2M9QA');

        // Deemed agreed, part-paid, then the balance written off: the rent reference.
        $tribunal = $make($u['peter'], $matter('TRIB/2026/002'), MatterType::LandlordTenantTribunal, ['amount_in_dispute' => 360_000_00]);
        $issue($tribunal, $u['peter'], 100);
        $pay($tribunal, 60, 60, PaymentMethod::Bank, 'RTGS/0919/221');
        $at(40, fn () => $payments->writeOff($tribunal->refresh(), $u['peter'], $tribunal->refresh()->balanceDue() ?? 0, 'The client is in hardship and the partner agreed to forgo the balance.', null));

        // Revised: v1 (superseded) and v2 (issued, unpaid), with a draft revision v3 open.
        $distress = $make($u['peter'], $matter('LIT/2026/011'), MatterType::SubordinateCourtLitigation, ['sum_claimed' => 850_000_00]);
        $issue($distress, $u['peter'], 45);
        $v2 = $at(12, fn () => $bills->revise($distress->refresh(), $u['peter'], 'Attendance on the second mention was missing.'));
        $issue($v2, $u['peter'], 5);
        $bills->revise($v2->refresh(), $u['peter'], 'Court fees to be added as a disbursement.');

        // Reviewed, waiting to be issued: the trade mark.
        $mark = $make($u['zawadi'], $matter('TM/2026/012'), MatterType::TradeMark, ['classes' => 2]);
        $bills->review($mark, $u['wanjiru'], null);

        // A draft: Schedule 5 hourly on a Schedule 5 matter.
        $make($u['peter'], $matter('GEN/2026/031'), MatterType::GeneralBusiness, [], ['hourly' => ['hours' => 3.5, 'rate' => 12_000_00]]);

        // Rule 6 and Rule 7: the daily job, then a claim for interest on the sale.
        $bills->deemAgreedDue();
        $bills->claimInterest($sale->refresh(), $day(5));
    }

    /**
     * The record of some PDFs the frontend produced (Phase 9c): a fee estimate, a fee note, a receipt and an interest statement
     * on an issued bill (one of them downloaded twice, as the frontend does after each download or share), and a client
     * statement. Made through the same service as POST /documents.
     *
     * @param  array<string, User>  $u
     */
    private function documents(array $u): void
    {
        $documents = app(DocumentSubjects::class);

        $estimate = Estimate::query()->whereNotNull('matter_id')->orderBy('created_at')->first();
        $bill = Bill::query()->whereNotNull('number')->where('status', 'issued')->orderBy('issued_on')->first();
        $payment = Payment::query()->whereNull('voided_at')->orderBy('paid_on')->first();

        if ($estimate !== null) {
            $documents->record($u['amina'], 'fee_estimate', 'estimate', $estimate, $estimate->number);
        }

        if ($bill !== null) {
            $documents->record($u['peter'], 'fee_note', 'bill', $bill, $bill->number);
            $documents->record($u['peter'], 'fee_note', 'bill', $bill, $bill->number);
            $documents->record($u['peter'], 'interest_statement', 'bill', $bill, null);
            $documents->record($u['peter'], 'client_statement', 'client', $bill->client()->firstOrFail(), null);
        }

        if ($payment !== null) {
            $documents->record($u['peter'], 'receipt', 'payment', $payment, $payment->number);
        }
    }

    /**
     * Every matter type and status, spread across the team. Opening dates are
     * relative to today so the dashboards always have recent work.
     *
     * @param  array<string, Client>  $c
     * @param  array<string, User>  $u
     */
    private function moreMatters(Firm $firm, array $c, array $u): void
    {
        $day = fn (int $ago): string => now()->subDays($ago)->toDateString();

        $rows = [
            // [title, reference, client, type, forum, cause, value (KES), advocate|null, opened days ago, status, completed days ago]
            ['Lease of Westlands office suite, Block B', 'LEASE/2026/009', 'acme', MatterType::Lease, Forum::NonContentious, null, 4_800_000, 'peter', 25, 'open', null],
            ['Incorporation of Savanna Logistics Ltd', 'CORP/2026/004', 'savanna', MatterType::CompanyFormation, Forum::NonContentious, null, 1_000_000, 'amina', 40, 'completed', 16],
            ['Registration of the "Tembo" trade mark (classes 25, 35)', 'TM/2026/012', 'savanna', MatterType::TradeMark, Forum::NonContentious, null, null, 'zawadi', 15, 'open', null],
            ['Landlord distress claim — Milimani CMCC E345 of 2026', 'LIT/2026/011', 'acme', MatterType::SubordinateCourtLitigation, Forum::MagistratesCourt, 'CMCC E345 of 2026', 850_000, 'peter', 35, 'open', null],
            ['Rent increase reference — BPRT 88 of 2026', 'TRIB/2026/002', 'wanjiku', MatterType::LandlordTenantTribunal, Forum::Tribunal, 'BPRT 88 of 2026', 360_000, 'peter', 18, 'open', null],
            ['Controlled tenancy dispute — Rent Restriction Tribunal', 'TRIB/2026/003', 'mission', MatterType::RentRestrictionTribunal, Forum::Tribunal, 'RRT 14 of 2026', 120_000, null, 12, 'open', null],
            ['Succession cause — Estate of the late Joseph Kamau', 'PROB/2026/006', 'kamau', MatterType::ProbateAdministration, Forum::HighCourt, 'P&A E501 of 2026', 18_500_000, 'amina', 55, 'open', null],
            ['Tax appeal — Tax Appeals Tribunal TAT 12 of 2026', 'TRIB/2026/004', 'savanna', MatterType::OtherTribunal, Forum::Tribunal, 'TAT 12 of 2026', 3_200_000, 'zawadi', 30, 'open', null],
            ['Industrial design registration — packaging range', 'IP/2026/005', 'savanna', MatterType::PatentDesign, Forum::NonContentious, null, null, null, 9, 'open', null],
            ['Discharge of charge over LR No. 7785/55', 'CONV/2026/003', 'county', MatterType::Conveyance, Forum::NonContentious, null, 25_000_000, 'peter', 120, 'closed', 100],
        ];

        foreach ($rows as [$title, $reference, $client, $type, $forum, $cause, $valueKes, $advocate, $opened, $status, $completed]) {
            Matter::create([
                'client_id' => $c[$client]->id,
                'responsible_advocate_id' => $advocate === null ? null : $u[$advocate]->id,
                'title' => $title,
                'reference' => $reference,
                'matter_type' => $type,
                'forum' => $forum,
                'cause_number' => $cause,
                'value_cents' => $valueKes === null ? null : $valueKes * 100,
                'opened_on' => $day($opened),
                'status' => $status,
                'completed_on' => $completed === null ? null : $day($completed),
            ]);
        }
    }

    /**
     * Placeholder letterhead wording and settings. ALL WORDING IS A PLACEHOLDER
     * until an advocate approves it (api-contract Q14).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function firmSettings(Firm $firm, bool $wording, array $defaults, ?string $website = null): void
    {
        $attributes = ['defaults' => $defaults, 'website' => $website];

        if ($wording) {
            $attributes += [
                'estimate_terms' => ['This estimate is based on the Advocates (Remuneration) Order and is valid for 30 days.', 'Disbursements are charged at cost.'],
                'bill_terms' => ['Payable within one month of delivery. Interest is chargeable on overdue amounts as the Order allows.'],
                'engagement_terms' => ['We act for {{client}} in {{matter}} (file {{file_reference}}).'],
                'election_notice' => ['Dear {{client}}, we elect to charge for {{matter}} (file {{file_reference}}) under Schedule 5. Dated {{date}}.'],
                'certificate_62a' => ['Certificate of change of advocates: {{client}} changed advocates from {{previous_advocate}} on {{change_date}}.'],
                'certificate_68a' => ['Certificate of default judgment entered on {{judgment_date}} for {{judgment_sum}}.'],
                'bank_details' => ['Account name: Kimondo & Co. Advocates', 'Bank: Example Bank, Westlands Branch', 'Account number: 0000000000'],
                'mpesa_details' => ['Paybill: 000000', 'Account: your bill number'],
            ];
        }

        $firm->forceFill($attributes)->save();
    }

    /**
     * A second, unrelated firm with one partner and one client: proves tenant
     * isolation (nobody in Kimondo & Co. can see, list or edit any of it).
     */
    private function secondFirm(): void
    {
        $partner = $this->user('mutua@example.com', 'Lucy Mutua', isAdvocate: true);

        $firm = Firm::query()->firstOrCreate(
            ['name' => 'Mutua & Partners'],
            ['kra_pin' => 'P052345678Y', 'lsk_firm_number' => 'LSK/F/5678', 'address' => 'Kimathi Street, Nairobi', 'email' => 'office@mutua.co.ke', 'vat_registered' => true, 'bill_number_prefix' => 'MP'],
        );
        $firm->users()->syncWithoutDetaching([$partner->id => ['role' => FirmRole::Partner->value]]);
        $partner->forceFill(['current_firm_id' => $firm->id])->save();

        $this->firmSettings($firm, wording: false, defaults: ['require_second_reviewer' => true, 'floor_protection_mode' => 'block', 'reminder_lead_days' => [14, 7, 2]]);

        $current = app(CurrentFirm::class);
        $current->set($firm);

        if (! Client::query()->exists()) {
            Client::create(['full_name' => 'Mwangi Traders Ltd', 'client_number' => 'CL-0001', 'client_type' => 'company', 'kra_pin' => 'P000333444Z', 'email' => 'info@mwangitraders.co.ke']);
        }

        $current->forget();
    }
}