<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payments\RechargeService;
use App\Services\Payments\Roxmint\RoxmintRecharges;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    public function razorpay(Request $request, RechargeService $recharges)
    {
        $result = $recharges->handleWebhook($request->getContent(), $request->header('X-Razorpay-Signature'), $request->header('X-Razorpay-Event-Id'));

        return response()->json($result);
    }

    /**
     * POST /api/webhooks/roxmint/collections.
     * Setup challenges are answered with {"challenge": "..."} and nothing else happens.
     * Payment events: getContent() is the raw body, verified with x-payxl-timestamp / x-payxl-signature,
     * deduplicated by x-payxl-event-id, and stored before the 2xx.
     */
    public function roxmint(Request $request, RoxmintRecharges $roxmint)
    {
        $raw = $request->getContent();
        $signature = $request->header('x-payxl-signature') ?? $request->header('x-roxmint-signature');
        $timestamp = $request->header('x-payxl-timestamp') ?? $request->header('x-roxmint-timestamp');

        $query = $request->query('challenge');
        if (($challenge = $roxmint->setupChallenge($raw, is_string($query) ? $query : null, $signature, $timestamp)) !== null) {
            return response()->json(['challenge' => $challenge]);
        }

        $result = $roxmint->handleWebhook($raw, $signature, $timestamp,
            $request->header('x-payxl-event-id') ?? $request->header('x-roxmint-event-id'));

        return response()->json($result);
    }
}
