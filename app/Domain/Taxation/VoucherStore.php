<?php

declare(strict_types=1);

namespace App\Domain\Taxation;

use App\Domain\Taxation\Scanning\VoucherScanner;
use App\Models\Taxation;
use App\Models\TaxationVoucher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Voucher files, strictly checked and kept private. The real type is read from the file's bytes (the client's name and
 * MIME type are never trusted), the size is checked again, the optional scanner runs, and the file is stored on the
 * private disk under a random name. It is only ever served through the API, to signed-in users who can see the case.
 */
final class VoucherStore
{
    /** The only types a voucher may be, by what the bytes say. */
    public const TYPES = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function __construct(private readonly VoucherScanner $scanner) {}

    public static function disk(): string
    {
        return (string) config('toza.vouchers.disk', 'local');
    }

    public static function maxBytes(): int
    {
        return (int) config('toza.vouchers.max_kb', 5120) * 1024;
    }

    /** Validates, scans and stores the file; returns the row's attributes (the caller saves them in its transaction). */
    public function put(Taxation $case, UploadedFile $file): array
    {
        $path = $file->getRealPath();

        if (! $file->isValid() || $path === false) {
            throw ValidationException::withMessages(['file' => ['The file could not be uploaded.']]);
        }

        $size = (int) filesize($path);

        if ($size === 0 || $size > self::maxBytes()) {
            throw ValidationException::withMessages(['file' => ['The file must be between 1 byte and '.(int) config('toza.vouchers.max_kb', 5120) / 1024 .' MB.']]);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($path);

        if (! isset(self::TYPES[$mime])) {
            throw ValidationException::withMessages(['file' => ['The file must be a PDF, PNG, JPG or WebP.']]);
        }

        if (! $this->scanner->isClean($path)) {
            throw ValidationException::withMessages(['file' => ['The file was rejected by the virus scan.']]);
        }

        $stored = trim((string) config('toza.vouchers.directory', 'vouchers'), '/')."/{$case->firm_id}/{$case->id}/".bin2hex(random_bytes(20)).'.'.self::TYPES[$mime];
        Storage::disk(self::disk())->put($stored, (string) file_get_contents($path));

        return ['file_name' => self::cleanName($file->getClientOriginalName(), self::TYPES[$mime]), 'mime' => $mime, 'size' => $size, 'path' => $stored];
    }

    public function delete(TaxationVoucher $voucher): void
    {
        Storage::disk(self::disk())->delete($voucher->path);
    }

    public function read(TaxationVoucher $voucher): ?string
    {
        $disk = Storage::disk(self::disk());

        return $disk->exists($voucher->path) ? $disk->get($voucher->path) : null;
    }

    /** The name the person gave it, made safe to show and to put in a header. */
    private static function cleanName(string $name, string $extension): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '', $name);
        $name = trim(Str::limit($name, 120, ''));

        return $name === '' ? "voucher.{$extension}" : $name;
    }
}