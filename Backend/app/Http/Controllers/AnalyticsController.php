<?php

namespace App\Http\Controllers;

use App\Services\AnalyticsPurchases;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AnalyticsController extends Controller
{
    public function withdraw(Request $request, AnalyticsPurchases $purchases): Response
    {
        abort_unless(AnalyticsPurchases::allowedOrigin($request->header('Origin')), 403);
        $clientId = $request->input('client_id');
        abort_unless(AnalyticsPurchases::validClientId($clientId), 422);

        $purchases->withdraw($clientId);

        return response()->noContent();
    }
}
