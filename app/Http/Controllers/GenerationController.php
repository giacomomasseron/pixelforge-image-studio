<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\InsufficientCreditsException;
use App\Exceptions\PricingUnavailableException;
use App\Http\Requests\StoreGenerationRequest;
use App\UseCases\CreateGenerationUseCase;
use App\UseCases\ListGenerationsUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\ControllerInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class GenerationController extends Controller implements ControllerInterface
{
    /**
     * The studio: the form to generate an image, and the user's history below it.
     */
    public function index(Request $request, ListGenerationsUseCase $listGenerations): Response
    {
        return Inertia::render('generations/Index', [
            'generations' => $listGenerations->run($request->user()->id, $request->integer('page', 1)),
            'options' => [
                'sizes' => config('pixelforge.sizes'),
                'qualities' => config('pixelforge.qualities'),
                'max_prompt_characters' => config('pixelforge.max_prompt_characters'),
                'max_reference_images' => config('pixelforge.max_reference_images'),
            ],
        ]);
    }

    public function store(StoreGenerationRequest $request, CreateGenerationUseCase $createGeneration): RedirectResponse
    {
        try {
            $createGeneration->run(
                $request->user()->id,
                $request->string('prompt')->toString(),
                $request->string('size')->toString(),
                $request->string('quality')->toString(),
                $request->array('reference_images'),
            );
        } catch (InsufficientCreditsException $exception) {
            return back()->withErrors(['credits' => $exception->getMessage()]);
        } catch (PricingUnavailableException $exception) {
            return back()->withErrors(['pricing' => $exception->getMessage()]);
        }

        return to_route('generations.index');
    }
}
