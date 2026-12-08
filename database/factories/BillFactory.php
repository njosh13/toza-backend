<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Aro\Models\AroVersion;
use App\Enums\BillStatus;
use App\Enums\MatterType;
use App\Models\Bill;
use App\Models\Matter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A bill with a plausible saved calculation. It does not run the engine, so it needs no Order data;
 * use `issued()` for a frozen, numbered fee note. Tests that exercise pricing go through the API.
 *
 * @extends Factory<Bill>
 */
final class BillFactory extends Factory
{
    protected $model = Bill::class;

    public function definition(): array
    {
        return [
            'matter_id' => Matter::factory(),
            'firm_id' => fn (array $a) => Matter::withoutGlobalScopes()->whereKey($a['matter_id'])->firstOrFail()->firm_id,
            'client_id' => fn (array $a) => Matter::withoutGlobalScopes()->whereKey($a['matter_id'])->firstOrFail()->client_id,
            'matter_type' => MatterType::Conveyance,
            'schedule' => 1,
            'matter_date' => '2026-01-15',
            'basis' => 'scale',
            'inputs' => ['consideration' => 1_000_000_00],
            'adjustments' => [],
            'add_ons' => [],
            'disbursements' => [],
            'result_snapshot' => fn () => $this->snapshot(),
            'order_version_id' => fn () => AroVersion::query()->latest('created_at')->value('id') ?? AroVersion::factory()->create()->id,
            'subtotal_cents' => 100_000_00,
            'vat_cents' => 16_000_00,
            'disbursements_cents' => 0,
            'total_cents' => 116_000_00,
            'wht_memo_cents' => 0,
            'status' => BillStatus::Draft,
        ];
    }

    /** Frozen and numbered, delivered on 2026-02-01 (so deemed agreed on 2026-03-01). */
    public function issued(string $number = 'BILL-2026-0001', string $deliveredOn = '2026-02-01'): static
    {
        return $this->state(function (array $a) use ($number, $deliveredOn): array {
            $delivered = new \DateTimeImmutable($deliveredOn);

            return [
                'number' => $number,
                'status' => BillStatus::Issued,
                'issued_on' => $deliveredOn,
                'delivered_on' => $deliveredOn,
                'deemed_agreed_on' => $delivered->modify('+1 month')->format('Y-m-d'),
                'issued_snapshot' => [
                    'number' => $number, 'issued_on' => $deliveredOn, 'delivered_on' => $deliveredOn,
                    'order_version' => ['id' => 'v', 'name' => 'Order', 'commencement_date' => null],
                    'client' => ['name' => 'Client', 'address' => null, 'kra_pin' => null, 'is_vat_exempt' => false, 'vat_exemption_reference' => null, 'is_withholding_agent' => false],
                    'matter' => ['title' => 'Matter', 'file_reference' => '', 'cause_number' => null],
                    'lines' => [['schedule' => 1, 'description' => 'Fee', 'basis' => 'scale', 'rate' => null, 'base_amount' => 1_000_000_00, 'amount' => 100_000_00, 'kind' => null, 'running' => null, 'rule_references' => []]],
                    'adjustments' => [], 'disbursements' => [], 'subtotal' => 100_000_00, 'vat_rate' => 1600, 'vat_amount' => 16_000_00,
                    'disbursements_total' => 0, 'total' => 116_000_00, 'wht_memo_rate' => 0, 'wht_memo_amount' => 0,
                ],
            ];
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'schedule' => 1,
            'order_version' => ['id' => 'v', 'name' => 'Order', 'commencement_date' => null],
            'basis' => 'scale', 'complete' => true, 'missing_inputs' => [],
            'lines' => [['schedule' => 1, 'description' => 'Fee', 'basis' => 'scale', 'rate' => null, 'base_amount' => 1_000_000_00, 'amount' => 100_000_00, 'rule_references' => []]],
            'adjustments' => [], 'subtotal' => 100_000_00, 'vat_rate' => 1600, 'vat_amount' => 16_000_00, 'total' => 116_000_00,
            'wht_memo_rate' => 0, 'wht_memo_amount' => 0, 'minimum_permitted' => 100_000_00, 'warnings' => [], 'alternatives' => [],
            'explainer' => [], 'add_ons_checklist' => [],
        ];
    }
}