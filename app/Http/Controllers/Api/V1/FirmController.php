<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Auth\Action;
use App\Domain\Firm\FirmLogo;
use App\Http\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateFirmRequest;
use App\Http\Resources\Api\FirmResource;
use App\Models\Firm;
use App\Tenancy\CurrentFirm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

final class FirmController extends Controller
{
    public function __construct(private readonly CurrentFirm $currentFirm, private readonly FirmLogo $logo) {}

    /** GET /firm: open to every member. */
    public function show(): JsonResponse
    {
        return ApiResponse::item(new FirmResource($this->firm()));
    }

    /** PUT|PATCH /firm (settings.manage): merges; `defaults` merge key by key. */
    public function update(UpdateFirmRequest $request): JsonResponse
    {
        $firm = $this->firm();
        $data = $request->validated();

        $defaults = $data['defaults'] ?? null;
        unset($data['defaults']);

        if ($defaults !== null) {
            $data['defaults'] = [...($firm->defaults ?? []), ...$defaults];
        }

        // Pointing the logo at a URL replaces (and deletes) an uploaded file.
        if (array_key_exists('logo_url', $data)) {
            if ($data['logo_url'] === null) {
                $this->logo->remove($firm);
                unset($data['logo_url']);
            } elseif ($firm->logo_path !== null && $data['logo_url'] !== $firm->logo_url) {
                Storage::disk(FirmLogo::disk())->delete($firm->logo_path);
                $data['logo_path'] = null;
            }
        }

        $firm->update($data);

        return ApiResponse::item(new FirmResource($firm->refresh()));
    }

    /** POST /firm/logo (settings.manage): multipart `logo`, PNG, JPG, WebP or SVG, 1 MB at most. */
    public function uploadLogo(Request $request): JsonResponse
    {
        Gate::authorize(Action::SettingsManage->value);

        $request->validate(['logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp,svg', 'max:1024']]);

        $firm = $this->firm();
        $this->logo->store($firm, $request->file('logo'));

        return ApiResponse::item(new FirmResource($firm->refresh()));
    }

    /** DELETE /firm/logo (settings.manage): clears the logo. */
    public function destroyLogo(): JsonResponse
    {
        Gate::authorize(Action::SettingsManage->value);

        $firm = $this->firm();
        $this->logo->remove($firm);

        return ApiResponse::item(new FirmResource($firm->refresh()));
    }

    /** GET /logos/{firm}/{file}: public and immutable (the file name is its content hash). */
    public function logoFile(string $firm, string $file): Response
    {
        $disk = Storage::disk(FirmLogo::disk());
        $path = FirmLogo::directory($firm)."/{$file}";

        if (preg_match('/^[0-9a-f]{40}\.('.implode('|', FirmLogo::EXTENSIONS).')$/', $file, $m) !== 1
            || preg_match('/^[0-9a-f-]{36}$/', $firm) !== 1
            || ! $disk->exists($path)) {
            abort(404, 'Not found.');
        }

        return response($disk->get($path), 200, [
            'Content-Type' => ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'][$m[1]],
            'X-Content-Type-Options' => 'nosniff',
            // Even a sanitised SVG is served as an inert image.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    private function firm(): Firm
    {
        return $this->currentFirm->get() ?? abort(403, 'You are not a member of a firm yet.');
    }
}
