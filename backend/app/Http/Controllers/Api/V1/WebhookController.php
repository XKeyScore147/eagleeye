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
     * POST /api/webhooks/roxmint/collections. getContent() is the raw request body, read before any JSON parsing.
     * 2xx only after the event is stored; bad signatures get 401 and nothing is stored.
     */
    public function roxmint(Request $request, RoxmintRecharges $roxmint)
    {
        $result = $roxmint->handleWebhook(
            $request->getContent(),
            $request->header('X-Roxmint-Signature'),
            $request->header('X-Roxmint-Timestamp'),
            $request->header('X-Roxmint-Event-Id'),
        );

        return response()->json($result);
    }
}
