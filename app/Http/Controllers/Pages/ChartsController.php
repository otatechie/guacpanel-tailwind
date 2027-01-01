<?php

namespace App\Http\Controllers\Pages;

use App\Http\Controllers\Controller as ParentController;
use App\Services\FinancialMetricsService;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Inertia\Inertia;

class ChartsController extends ParentController implements HasMiddleware
{
    public function __construct(private FinancialMetricsService $financialMetrics) {}

    public static function middleware(): array
    {
        return [new Middleware('permission:view-users|manage-users|manage-settings|view-audits')];
    }

    public function index()
    {
        return Inertia::render('Charts', [
            'financialMetrics' => $this->financialMetrics->monthlyTotals(),
        ]);
    }
}
