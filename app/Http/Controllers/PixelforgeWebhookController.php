<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\UseCases\HandlePixelforgeWebhookUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\ControllerInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PixelforgeWebhookController extends Controller implements ControllerInterface
{
    /**
     * Pixelforge treats any 2xx as delivered and retries everything else.
     *
     * So an event we already have is answered with 2xx (there is nothing to retry), and
     * a request we can't trust or read with 400.
     */
    public function __invoke(Request $request, HandlePixelforgeWebhookUseCase $handleWebhook): Response
    {
        $result = $handleWebhook->run(
            $request->getContent(),
            (string) $request->header('Pixelforge-Signature'),
        );

        return match ($result) {
            HandlePixelforgeWebhookUseCase::INVALID_SIGNATURE => response('Invalid Pixelforge signature.', 400),
            HandlePixelforgeWebhookUseCase::MALFORMED => response('Not a Pixelforge event.', 400),
            default => response()->noContent(),
        };
    }
}
