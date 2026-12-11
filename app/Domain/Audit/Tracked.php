<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use App\Models\Bill;
use App\Models\Client;
use App\Models\EngagementLetter;
use App\Models\Estimate;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\Taxation;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;

/**
 * The fields whose changes are written to the audit trail, and how to read them off a record in a comparable form
 * (enums as their value, dates as Y-m-d, money in cents). Take a snapshot before a change and another after it, and
 * Changes::diff() gives the entry's `changes`. An `.updated` entry with no tracked change is not written.
 */
final class Tracked
{
    private const WORK = [
        'matter_type' => ['Matter type', 'enum'],
        'basis' => ['Fee basis', 'enum'],
        'matter_date' => ['Matter date', 'date'],
        'subtotal' => ['Fees before VAT', 'money'],
        'total' => ['Total', 'money'],
        'add_ons' => ['Add-ons', 'list'],
        'notes' => ['Notes', 'text'],
    ];

    public const ESTIMATE = self::WORK;

    public const BILL = [...self::WORK, 'disbursements_total' => ['Disbursements', 'money']];

        public const TAXATION = [
        'applied_for_on' => ['Applied for on', 'date'],
        'costs_order_on' => ['Costs order on', 'date'],
        'taxing_officer' => ['Taxing officer', 'text'],
        'decision_on' => ['Decision on', 'date'],
        'reasons_received_on' => ['Reasons received on', 'date'],
        'costs_of_taxation' => ['Costs of taxation', 'money'],
        'notes' => ['Notes', 'text'],
    ];

    public const LETTER = ['scope' => ['Scope', 'text']];

    public const CLIENT = [
        'name' => ['Name', 'text'],
        'type' => ['Type', 'enum'],
        'client_number' => ['Client number', 'text'],
        'kra_pin' => ['KRA PIN', 'text'],
        'id_number' => ['ID number', 'text'],
        'email' => ['Email', 'text'],
        'phone' => ['Phone', 'text'],
        'address' => ['Address', 'text'],
        'is_withholding_agent' => ['Withholding agent', 'bool'],
        'is_vat_exempt' => ['VAT exempt', 'bool'],
        'vat_exemption_reference' => ['VAT exemption reference', 'text'],
    ];

    public const MATTER = [
        'title' => ['Title', 'text'],
        'file_reference' => ['File reference', 'text'],
        'matter_type' => ['Matter type', 'enum'],
        'forum' => ['Forum', 'enum'],
        'cause_number' => ['Cause number', 'text'],
        'value_amount' => ['Value', 'money'],
        'opened_on' => ['Opened on', 'date'],
        'completed_on' => ['Completed on', 'date'],
        'status' => ['Status', 'status'],
        'responsible_advocate' => ['Responsible advocate', 'text'],
        'schedule5_election_notice_on' => ['Schedule 5 election notified on', 'date'],
        'notes' => ['Notes', 'text'],
    ];

    public const FIRM = [
        'name' => ['Firm name', 'text'],
        'address_lines' => ['Address', 'list'],
        'phone' => ['Phone', 'text'],
        'email' => ['Email', 'text'],
        'website' => ['Website', 'text'],
        'estimate_terms' => ['Estimate terms', 'list'],
        'bill_terms' => ['Bill terms', 'list'],
        'engagement_terms' => ['Engagement letter terms', 'list'],
        'election_notice' => ['Schedule 5 election notice', 'list'],
        'certificate_62a' => ['Certificate 62A wording', 'list'],
        'certificate_68a' => ['Certificate 68A wording', 'list'],
        'bank_details' => ['Bank details', 'list'],
        'mpesa_details' => ['M-Pesa details', 'list'],
        'require_second_reviewer' => ['Second reviewer required', 'bool'],
        'floor_protection_mode' => ['Rule 3 floor protection', 'enum'],
        'reminder_lead_days' => ['Reminder lead days', 'list'],
    ];

    public const USER = [
        'name' => ['Name', 'text'],
        'email' => ['Email', 'text'],
        'role' => ['Role', 'enum'],
        'is_advocate' => ['Advocate', 'bool'],
        'active' => ['Active', 'bool'],
    ];

    /** @return array<string, mixed> */
    public static function estimate(Estimate $e): array
    {
        return self::work($e, [
            'subtotal' => $e->fee_cents,
            'total' => $e->total_cents,
        ]);
    }

    /** @return array<string, mixed> */
    public static function bill(Bill $b): array
    {
        return self::work($b, [
            'subtotal' => $b->subtotal_cents,
            'total' => $b->total_cents,
            'disbursements_total' => $b->disbursements_cents,
        ]);
    }

    /** @return array<string, mixed> */
    public static function taxation(Taxation $t): array
    {
        return self::norm([
            'applied_for_on' => $t->applied_for_on,
            'costs_order_on' => $t->costs_order_on,
            'taxing_officer' => $t->taxing_officer,
            'decision_on' => $t->decision_on,
            'reasons_received_on' => $t->reasons_received_on,
            'costs_of_taxation' => $t->costs_of_taxation_cents,
            'notes' => $t->notes,
        ]);
    }

    /** @return array<string, mixed> */
    public static function letter(EngagementLetter $l): array
    {
        return ['scope' => self::norm($l->scope)];
    }

    /** @return array<string, mixed> */
    public static function client(Client $c): array
    {
        return self::norm([
            'name' => $c->full_name,
            'type' => $c->client_type === 'individual' ? 'individual' : 'corporate',
            'client_number' => $c->client_number,
            'kra_pin' => $c->kra_pin,
            'id_number' => $c->id_number,
            'email' => $c->email,
            'phone' => $c->phone,
            'address' => $c->address,
            'is_withholding_agent' => (bool) $c->is_withholding_agent,
            'is_vat_exempt' => (bool) $c->is_vat_exempt,
            'vat_exemption_reference' => $c->vat_exemption_reference,
        ]);
    }

    /** @return array<string, mixed> */
    public static function matter(Matter $m): array
    {
        return self::norm([
            'title' => $m->title,
            'file_reference' => $m->reference,
            'matter_type' => $m->matter_type,
            'forum' => $m->forum,
            'cause_number' => $m->cause_number,
            'value_amount' => $m->value_cents,
            'opened_on' => $m->opened_on,
            'completed_on' => $m->completed_on,
            'status' => $m->status,
            'responsible_advocate' => $m->responsible_advocate_id === null ? null : User::query()->whereKey($m->responsible_advocate_id)->value('name'),
            'schedule5_election_notice_on' => $m->schedule5_election_notice_on,
            'notes' => $m->description,
        ]);
    }

    /** @return array<string, mixed> */
    public static function firm(Firm $f): array
    {
        $settings = $f->settings();

        return self::norm([
            ...$f->only(['name', 'address_lines', 'phone', 'email', 'website', ...Firm::WORDING]),
            'require_second_reviewer' => (bool) $settings['require_second_reviewer'],
            'floor_protection_mode' => $settings['floor_protection_mode'],
            'reminder_lead_days' => $settings['reminder_lead_days'],
        ]);
    }

    /** @return array<string, mixed> */
    public static function user(User $u, ?string $role): array
    {
        return self::norm([
            'name' => $u->name,
            'email' => $u->email,
            'role' => $role,
            'is_advocate' => (bool) $u->is_advocate,
            'active' => (bool) $u->active,
        ]);
    }

    /**
     * @param  array<string, int|null>  $money
     * @return array<string, mixed>
     */
    private static function work(Estimate|Bill $w, array $money): array
    {
        return self::norm([
            'matter_type' => $w->matter_type,
            'basis' => $w->basis,
            'matter_date' => $w->matter_date,
            'add_ons' => $w->add_ons,
            'notes' => $w->notes,
            ...$money,
        ]);
    }

    /** Enums as their value, dates as Y-m-d, blank strings as null. */
    private static function norm(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => self::norm($v), $value);
        }

        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_string($value) => trim($value) === '' ? null : $value,
            default => $value,
        };
    }
}