<?php

namespace App\Http\Middleware;

use App\Services\AnalyticsPurchases;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AttributeAnalyticsPurchase
{
    public function handle(Request $request, Closure $next, string $source, string $idField = 'id'): Response
    {
        $response = $next($request);
        $clientId = $request->header('X-YGT-Analytics-Client');

        if ($response instanceof JsonResponse && $response->isSuccessful()
            && AnalyticsPurchases::validClientId($clientId)
            && AnalyticsPurchases::allowedOrigin($request->header('Origin'))) {
            try {
                $data = $response->getData(true);
                $id = $data['data'][$idField] ?? null;
                if (($data['success'] ?? false) && is_int($id) && $id > 0) {
                    app(AnalyticsPurchases::class)->attribute($source, $id, $clientId);
                }
            } catch (Throwable) {
                Log::warning('Unable to attach analytics to a payment.');
            }
        }

        return $response;
    }
}
