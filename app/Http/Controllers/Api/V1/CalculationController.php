<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Calculation\CalculationException;
use App\Domain\Calculation\ContractCalculator;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CalculateRequest;
use App\Tenancy\CurrentFirm;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * The engine contract (api-contract section 5): stateless, deterministic, rate limited.
 * Open to every signed-in user: it reads, it saves nothing. Saving an estimate or a bill is
 * what needs estimate.write or bill.write.
 */
final class CalculationController extends Controller
{
    public function __construct(private readonly ContractCalculator $calculator, private readonly CurrentFirm $firm) {}

    public function estimate(CalculateRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->run($request)]);
    }

    public function bill(CalculateRequest $request): JsonResponse
    {
        $input = $request->toInput();
        $result = $this->run($request);
        $disbursements = array_sum(array_column($input->disbursements, 'amount'));

        return response()->json(['data' => [...$result, 'disbursements_total' => $disbursements, 'bill_total' => $result['total'] + $disbursements]]);
    }

    /** @return array<string, mixed> */
    private function run(CalculateRequest $request): array
    {
        try {
            return $this->calculator->calculate($request->toInput(), $this->firm->get() ?? abort(403));
        } catch (CalculationException $e) {
            throw ValidationException::withMessages([$e->field => [$e->getMessage()]]);
        }
    }
}
