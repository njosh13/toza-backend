<?php

declare(strict_types=1);

use App\Domain\Firm\FirmLogo;
use App\Enums\FirmRole;
use App\Models\Firm;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

const FIRM_KEYS = ['name', 'address_lines', 'phone', 'email', 'website', 'logo_url', 'estimate_terms', 'bill_terms', 'engagement_terms', 'election_notice', 'certificate_62a', 'certificate_68a', 'bank_details', 'mpesa_details', 'defaults', 'updated_at'];

beforeEach(function () {
    Storage::fake(FirmLogo::disk());

    $this->firm = Firm::factory()->create(['name' => 'Kimondo & Co.', 'address' => "Reinsurance Plaza\nTaifa Road"]);
    $this->admin = $this->actingAsMember(FirmRole::Admin, $this->firm);
});

/** A real 1x1 PNG (no GD needed), optionally padded to test the size limit. */
function pngFile(int $padBytes = 0): UploadedFile
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

    return UploadedFile::fake()->createWithContent('logo.png', $png.str_repeat("\0", $padBytes));
}

function svgFile(string $body = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="red"/></svg>'): UploadedFile
{
    return UploadedFile::fake()->createWithContent('logo.svg', $body);
}

it('returns the firm profile with defaults and empty wording', function () {
    $this->getJson('/api/v1/firm')->assertOk()
        ->assertJsonStructure(['data' => FIRM_KEYS])
        ->assertJsonPath('data.name', 'Kimondo & Co.')
        ->assertJsonPath('data.address_lines', ['Reinsurance Plaza', 'Taifa Road'])
        ->assertJsonPath('data.bill_terms', [])
        ->assertJsonPath('data.logo_url', null)
        ->assertJsonPath('data.defaults', ['require_second_reviewer' => false, 'floor_protection_mode' => 'warn', 'reminder_lead_days' => [7, 3, 1]]);
});

it('lets every role read the firm', function (FirmRole $role) {
    $this->actingAsMember($role, $this->firm);

    $this->getJson('/api/v1/firm')->assertOk();
})->with(fn () => FirmRole::cases());

it('lets only an administrator change it', function (FirmRole $role) {
    $this->actingAsMember($role, $this->firm);

    $this->patchJson('/api/v1/firm', ['name' => 'Hijacked'])->assertForbidden()->assertJsonStructure(['message']);
    $this->postJson('/api/v1/firm/logo', ['logo' => svgFile()])->assertForbidden();
    $this->deleteJson('/api/v1/firm/logo')->assertForbidden();

    expect($this->firm->refresh()->name)->toBe('Kimondo & Co.');
})->with([FirmRole::Partner, FirmRole::Associate, FirmRole::Accounts]);

it('merges an update, leaving omitted keys alone', function () {
    $this->patchJson('/api/v1/firm', ['name' => 'Kimondo Advocates LLP', 'website' => 'https://kimondo.co.ke', 'bill_terms' => ['Payable in 30 days.', 'Interest at 14% per annum.']])
        ->assertOk()
        ->assertJsonPath('data.name', 'Kimondo Advocates LLP')
        ->assertJsonPath('data.bill_terms', ['Payable in 30 days.', 'Interest at 14% per annum.'])
        ->assertJsonPath('data.address_lines', ['Reinsurance Plaza', 'Taifa Road']);

    $this->putJson('/api/v1/firm', ['phone' => '+254 700 000 000'])->assertOk()
        ->assertJsonPath('data.name', 'Kimondo Advocates LLP')->assertJsonPath('data.bill_terms', ['Payable in 30 days.', 'Interest at 14% per annum.']);
});

it('keeps the address lines and the legacy address in step', function () {
    $this->patchJson('/api/v1/firm', ['address_lines' => ['Westlands Towers', 'Nairobi']])->assertOk();

    expect($this->firm->refresh()->address)->toBe("Westlands Towers\nNairobi");

    $this->firm->update(['address' => "One\nTwo"]);
    $this->getJson('/api/v1/firm')->assertJsonPath('data.address_lines', ['One', 'Two']);
});

it('merges defaults key by key', function () {
    $this->patchJson('/api/v1/firm', ['defaults' => ['floor_protection_mode' => 'block']])->assertOk()
        ->assertJsonPath('data.defaults', ['require_second_reviewer' => false, 'floor_protection_mode' => 'block', 'reminder_lead_days' => [7, 3, 1]]);

    $this->patchJson('/api/v1/firm', ['defaults' => ['require_second_reviewer' => true, 'reminder_lead_days' => [14, 2]]])->assertOk()
        ->assertJsonPath('data.defaults', ['require_second_reviewer' => true, 'floor_protection_mode' => 'block', 'reminder_lead_days' => [14, 2]]);
});

it('validates the profile, wording and defaults', function () {
    $this->patchJson('/api/v1/firm', ['name' => ''])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $this->patchJson('/api/v1/firm', ['email' => 'nope'])->assertJsonValidationErrors(['email']);
    $this->patchJson('/api/v1/firm', ['bill_terms' => 'one string'])->assertJsonValidationErrors(['bill_terms']);
    $this->patchJson('/api/v1/firm', ['bank_details' => [['a' => 1]]])->assertJsonValidationErrors(['bank_details.0']);
    $this->patchJson('/api/v1/firm', ['logo_url' => 'ftp://x'])->assertJsonValidationErrors(['logo_url']);
    $this->patchJson('/api/v1/firm', ['defaults' => ['require_second_reviewer' => 'maybe']])->assertJsonValidationErrors(['defaults.require_second_reviewer']);
    $this->patchJson('/api/v1/firm', ['defaults' => ['floor_protection_mode' => 'strict']])->assertJsonValidationErrors(['defaults.floor_protection_mode']);
    $this->patchJson('/api/v1/firm', ['defaults' => ['reminder_lead_days' => []]])->assertJsonValidationErrors(['defaults.reminder_lead_days']);
    $this->patchJson('/api/v1/firm', ['defaults' => ['reminder_lead_days' => [1, 2, 3, 4, 5, 6]]])->assertJsonValidationErrors(['defaults.reminder_lead_days']);
    $this->patchJson('/api/v1/firm', ['defaults' => ['reminder_lead_days' => [0]]])->assertJsonValidationErrors(['defaults.reminder_lead_days.0']);
    $this->patchJson('/api/v1/firm', ['defaults' => ['reminder_lead_days' => [61]]])->assertJsonValidationErrors(['defaults.reminder_lead_days.0']);
    $this->patchJson('/api/v1/firm', ['defaults' => ['reminder_lead_days' => [7, 7]]])->assertJsonValidationErrors(['defaults.reminder_lead_days.1']);
    $this->patchJson('/api/v1/firm', ['defaults' => ['reminder_lead_days' => [2.5]]])->assertJsonValidationErrors(['defaults.reminder_lead_days.0']);
});

it('accepts a logo URL or path', function () {
    $this->patchJson('/api/v1/firm', ['logo_url' => 'https://cdn.example.com/logo.png'])->assertOk()->assertJsonPath('data.logo_url', 'https://cdn.example.com/logo.png');
    $this->patchJson('/api/v1/firm', ['logo_url' => '/assets/logo.png'])->assertOk();
    $this->patchJson('/api/v1/firm', ['logo_url' => null])->assertOk()->assertJsonPath('data.logo_url', null);
});

it('stores an uploaded logo and serves it publicly with CORS-friendly, inert headers', function () {
    $url = $this->postJson('/api/v1/firm/logo', ['logo' => pngFile()])
        ->assertOk()->assertJsonStructure(['data' => FIRM_KEYS])->json('data.logo_url');

    expect($url)->toStartWith('http')->toContain("/api/v1/logos/{$this->firm->id}/")->toEndWith('.png');

    auth()->logout();
    $this->get(parse_url($url, PHP_URL_PATH), ['Origin' => 'http://localhost:3000'])
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cross-Origin-Resource-Policy', 'cross-origin')
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000');
});

it('replaces the previous logo file on a new upload and clears it on delete', function () {
    $this->postJson('/api/v1/firm/logo', ['logo' => pngFile()])->assertOk();
    $first = $this->firm->refresh()->logo_path;

    $this->postJson('/api/v1/firm/logo', ['logo' => svgFile()])->assertOk();
    $second = $this->firm->refresh()->logo_path;

    expect($second)->not->toBe($first);
    Storage::disk(FirmLogo::disk())->assertMissing($first);
    Storage::disk(FirmLogo::disk())->assertExists($second);

    $this->deleteJson('/api/v1/firm/logo')->assertOk()->assertJsonPath('data.logo_url', null);
    Storage::disk(FirmLogo::disk())->assertMissing($second);
    expect($this->firm->refresh()->logo_path)->toBeNull();
});

it('replaces an uploaded logo when the URL is set by hand', function () {
    $this->postJson('/api/v1/firm/logo', ['logo' => pngFile()])->assertOk();
    $path = $this->firm->refresh()->logo_path;

    $this->patchJson('/api/v1/firm', ['logo_url' => 'https://cdn.example.com/x.png'])->assertOk();

    Storage::disk(FirmLogo::disk())->assertMissing($path);
    expect($this->firm->refresh()->logo_path)->toBeNull();
});

it('rejects a logo that is the wrong type or too large', function () {
    $this->postJson('/api/v1/firm/logo', [])->assertUnprocessable()->assertJsonValidationErrors(['logo']);
    $this->postJson('/api/v1/firm/logo', ['logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')])->assertJsonValidationErrors(['logo']);
    $this->postJson('/api/v1/firm/logo', ['logo' => UploadedFile::fake()->create('logo.gif', 10, 'image/gif')])->assertJsonValidationErrors(['logo']);
    $this->postJson('/api/v1/firm/logo', ['logo' => pngFile(2 * 1024 * 1024)])->assertJsonValidationErrors(['logo']);
});

it('sanitises an uploaded SVG before storing it', function () {
    $evil = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script><rect width="5" height="5" onclick="x()"/></svg>';

    $this->postJson('/api/v1/firm/logo', ['logo' => svgFile($evil)])->assertOk();

    $stored = Storage::disk(FirmLogo::disk())->get($this->firm->refresh()->logo_path);

    expect($stored)->toContain('<rect')->not->toContain('script')->not->toContain('onload')->not->toContain('onclick');
});

it('refuses an SVG with a DOCTYPE or that is not an SVG', function () {
    $xxe = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>';

    $this->postJson('/api/v1/firm/logo', ['logo' => svgFile($xxe)])->assertUnprocessable()->assertJsonValidationErrors(['logo']);
    $this->postJson('/api/v1/firm/logo', ['logo' => svgFile('<html><body>hi</body></html>')])->assertUnprocessable()->assertJsonValidationErrors(['logo']);

    expect($this->firm->refresh()->logo_path)->toBeNull();
});

it('stores logos on the disk and directory named in config', function () {
    config(['toza.logos.disk' => 'public', 'toza.logos.directory' => 'brand/letterheads']);
    Storage::fake('public');

    $this->postJson('/api/v1/firm/logo', ['logo' => pngFile()])->assertOk();

    $path = $this->firm->refresh()->logo_path;
    expect($path)->toStartWith("brand/letterheads/{$this->firm->id}/");
    Storage::disk('public')->assertExists($path);

    auth()->logout();
    $this->get(parse_url($this->firm->logo_url, PHP_URL_PATH))->assertOk()->assertHeader('Content-Type', 'image/png');
});

it('answers 404 for a logo path that is not a stored logo', function () {
    auth()->logout();

    $this->get("/api/v1/logos/{$this->firm->id}/".str_repeat('a', 40).'.png')->assertNotFound();
    $this->get("/api/v1/logos/{$this->firm->id}/..%2F..%2F.env")->assertNotFound();
    $this->get('/api/v1/logos/not-a-firm/'.str_repeat('a', 40).'.png')->assertNotFound();
});
