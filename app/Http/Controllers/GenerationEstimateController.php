<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\PricingUnavailableException;
use App\Http\Requests\EstimateGenerationRequest;
use App\UseCases\EstimateGenerationCostUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\ControllerInterface;
use Illuminate\Http\JsonResponse;

final class GenerationEstimateController extends Controller implements ControllerInterface
{
    /**
     * The price of a generation, asked for by the form as the user types.
     *
     * Computed here rather than in the browser so that the quote and the amount held on
     * submit always come from the same code.
     */
    public function __invoke(EstimateGenerationRequest $request, EstimateGenerationCostUseCase $estimateCost): JsonResponse
    {
        try {
            $estimate = $estimateCost->run(
                $request->string('prompt')->toString(),
                $request->string('size')->toString(),
                $request->string('quality')->toString(),
                $request->integer('reference_image_count'),
            );
        } catch (PricingUnavailableException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        return response()->json($estimate);
    }
}
