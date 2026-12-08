<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Order\OrderReference;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Order reference data: read-only, unpaginated `{ data: [...] }`, open to every signed-in user. */
final class OrderController extends Controller
{
    public function __construct(private readonly OrderReference $reference) {}

    public function versions(): JsonResponse
    {
        return response()->json(['data' => $this->reference->versions()]);
    }

    public function matterTypes(): JsonResponse
    {
        return response()->json(['data' => $this->reference->matterTypes()]);
    }

    public function rules(): JsonResponse
    {
        return response()->json(['data' => $this->reference->rules()]);
    }

    public function addOns(): JsonResponse
    {
        return response()->json(['data' => $this->reference->addOns()]);
    }
}
