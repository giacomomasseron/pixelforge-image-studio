<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminReportRequest;
use App\UseCases\BuildAdminReportUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\ControllerInterface;
use Inertia\Inertia;
use Inertia\Response;

final class ReportController extends Controller implements ControllerInterface
{
    /**
     * Credit spend, provider costs and profit, per day and per user.
     */
    public function __invoke(AdminReportRequest $request, BuildAdminReportUseCase $buildReport): Response
    {
        return Inertia::render('admin/Report', [
            'report' => $buildReport->run($request->startDate(), $request->endDate()),
        ]);
    }
}
