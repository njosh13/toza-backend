<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Auth\Action;
use App\Domain\Estimate\EngagementLetterWorkflow;
use App\Http\Api\ApiResponse;
use App\Http\Api\Visible;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\EngagementLetterResource;
use App\Models\EngagementLetter;
use App\Models\Matter;
use App\Models\User;
use App\Rules\NotInFuture;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Engagement letters (api-contract section 10): 404 (not visible), 403 (role), 409 (state), 422 (body). */
final class EngagementLetterController extends Controller
{
    private const WITH = ['matter.client', 'matter.responsibleAdvocate', 'estimate.client', 'estimate.author', 'author'];

    public function __construct(private readonly EngagementLetterWorkflow $workflow) {}

    /** GET /matters/{matter}/engagement-letters: newest first. */
    public function index(Request $request, string $matter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(Matter::class, $matter, $user);

        $letters = EngagementLetter::query()->where('matter_id', $record->id)->with(self::WITH)->latest('created_at')->latest('number')->get();

        return ApiResponse::collection($letters, EngagementLetterResource::class);
    }

    /** POST /matters/{matter}/engagement-letters {scope?, estimate_id?} */
    public function store(Request $request, string $matter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(Matter::class, $matter, $user);
        Gate::authorize(Action::EngagementWrite->value);

        $data = $request->validate(['scope' => ['nullable', 'string', 'max:5000'], 'estimate_id' => ['nullable', 'string']]);
        $letter = $this->workflow->create($record, $data['scope'] ?? null, $data['estimate_id'] ?? null, $user);

        return $this->respond($letter, 201);
    }

    /** PATCH|PUT /engagement-letters/{letter}: drafts only. */
    public function update(Request $request, string $letter): JsonResponse
    {
        $record = $this->load($request, $letter, 'edit');
        $data = $request->validate(['scope' => ['nullable', 'string', 'max:5000'], 'estimate_id' => ['nullable', 'string']]);

        return $this->respond($this->workflow->update($record, $data['scope'] ?? null, $request->exists('scope'), $data['estimate_id'] ?? null, $request->exists('estimate_id')));
    }

    /** DELETE /engagement-letters/{letter}: drafts only. */
    public function destroy(Request $request, string $letter): JsonResponse
    {
        $this->workflow->delete($this->load($request, $letter, 'delete'));

        return ApiResponse::noContent();
    }

    /** POST /engagement-letters/{letter}/issue {issued_on} */
    public function issue(Request $request, string $letter): JsonResponse
    {
        $record = $this->load($request, $letter, 'issue');
        $data = $request->validate(['issued_on' => ['required', 'date_format:Y-m-d', new NotInFuture]]);

        return $this->respond($this->workflow->issue($record, $data['issued_on']));
    }

    /** POST /engagement-letters/{letter}/sign {signed_on}: not before issued_on, not in the future. */
    public function sign(Request $request, string $letter): JsonResponse
    {
        $record = $this->load($request, $letter, 'sign');
        $data = $request->validate(['signed_on' => ['required', 'date_format:Y-m-d', new NotInFuture]]);

        return $this->respond($this->workflow->sign($record, $data['signed_on']));
    }

    private function load(Request $request, string $id, string $action): EngagementLetter
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(EngagementLetter::class, $id, $user, self::WITH);

        Gate::authorize(Action::EngagementWrite->value);
        $this->workflow->assertAllowed($record, $action);

        return $record;
    }

    private function respond(EngagementLetter $letter, int $status = 200): JsonResponse
    {
        return ApiResponse::item(new EngagementLetterResource($letter->refresh()->load(self::WITH)), $status);
    }
}
