<?php

declare(strict_types=1);

namespace App\Domain\Firm;

use App\Models\Firm;
use App\Support\SvgSanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The firm's letterhead logo. Files live on the private disk and are served by
 * GET /api/v1/logos/{firm}/{file}, so the letterhead canvas can read them
 * cross-origin through the API's CORS rules. The file name is the content hash,
 * which makes every logo URL immutable (a new upload is a new URL).
 */
final class FirmLogo
{
    public const EXTENSIONS = ['png', 'jpg', 'webp', 'svg'];

    public function __construct(private readonly SvgSanitizer $svg) {}

    /** The disk logos are stored on (config toza.logos.disk). */
    public static function disk(): string
    {
        return (string) config('toza.logos.disk');
    }

    /** Where a firm's logos live on that disk (config toza.logos.directory). */
    public static function directory(string $firmId): string
    {
        return config('toza.logos.directory')."/{$firmId}";
    }

    public function store(Firm $firm, UploadedFile $file): void
    {
        $extension = match ($file->getMimeType()) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/svg+xml', 'image/svg', 'text/xml', 'text/plain', 'application/xml' => 'svg',
            default => throw ValidationException::withMessages(['logo' => 'Use a PNG, JPG, WebP or SVG image.']),
        };

        $contents = (string) file_get_contents($file->getRealPath());

        if ($extension === 'svg') {
            try {
                $contents = $this->svg->sanitize($contents);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['logo' => $e->getMessage()]);
            }
        }

        $name = sha1($contents).'.'.$extension;
        $path = self::directory($firm->id)."/{$name}";

        $previous = $firm->logo_path;

        Storage::disk(self::disk())->put($path, $contents);

        $firm->forceFill(['logo_path' => $path, 'logo_url' => url("/api/v1/logos/{$firm->id}/{$name}")])->save();

        if ($previous !== null && $previous !== $path) {
            Storage::disk(self::disk())->delete($previous);
        }
    }

    /** Clears the logo, deleting a stored file. */
    public function remove(Firm $firm): void
    {
        if ($firm->logo_path !== null) {
            Storage::disk(self::disk())->delete($firm->logo_path);
        }

        $firm->forceFill(['logo_path' => null, 'logo_url' => null])->save();
    }
}
