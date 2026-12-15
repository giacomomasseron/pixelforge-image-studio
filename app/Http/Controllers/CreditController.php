<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PurchaseCreditsRequest;
use App\UseCases\ListCreditHistoryUseCase;
use App\UseCases\PurchaseCreditsUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\ControllerInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CreditController extends Controller implements ControllerInterface
{
    /**
     * The user's balance, the packs they can buy, and what moved their balance.
     */
    public function index(Request $request, ListCreditHistoryUseCase $listCreditHistory): Response
    {
        return Inertia::render('credits/Index', [
            'entries' => $listCreditHistory->run($request->user()->id),
            'packs' => config('credits.packs_dollars'),
        ]);
    }

    /**
     * "Buy credits": a fake purchase that simply adds the pack to the user's balance.
     */
    public function store(PurchaseCreditsRequest $request, PurchaseCreditsUseCase $purchaseCredits): RedirectResponse
    {
        $dollars = $request->integer('dollars');

        $purchaseCredits->run($request->user()->id, $dollars);

        Inertia::flash('toast', ['type' => 'success', 'message' => "\${$dollars}.00 of credits added to your balance."]);

        return back();
    }
}
