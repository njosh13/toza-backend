<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Documents\DocumentSubjects;
use App\Http\Api\ApiResponse;
use App\Http\Api\ListQuery;
use App\Http\Api\ListSpec;
use App\Http\Api\Visible;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreDocumentRequest;
use App\Http\Resources\Api\DocumentResource;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Documents (api-contract section 12). The PDFs are generated on the frontend; the backend records what was produced,
 * so the bill's and the matter's Documents tabs can list it. Open to every signed-in user: an associate lists and
 * records only documents about their own work. Documents are never edited or deleted, and are not audited.
 */
final class DocumentController extends Controller
{
    public function __construct(private readonly DocumentSubjects $subjects) {}

    /** GET /documents */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $spec = new ListSpec(
            sortable: ['generated_at' => 'documents.generated_at'],
            defaultSort: '-generated_at',
            filters: [
                'bill_id' => 'documents.bill_id', 'matter_id' => 'documents.matter_id', 'client_id' => 'documents.client_id',
                'subject_type' => 'documents.subject_type', 'subject_id' => 'documents.subject_id', 'type' => 'documents.type',
            ],
        );

        $query = Visible::scopedList(Document::class, $request, $user)->with('generator');

        return ApiResponse::paginated(ListQuery::paginate($query, $request, $spec), DocumentResource::class);
    }

    /** POST /documents: 201 with the record. 422 when the subject does not exist (or is not visible) or does not fit the type. */
    public function store(StoreDocumentRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $document = $this->subjects->record($user, (string) $request->input('type'), (string) $request->input('subject_type'), $request->subject(), $request->input('number'));

        return ApiResponse::item(new DocumentResource($document->refresh()->load('generator')), 201);
    }
}