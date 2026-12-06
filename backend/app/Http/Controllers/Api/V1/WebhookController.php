<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payments\RechargeService;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    public function razorpay(Request $request, RechargeService $recharges)
    {
        $result = $recharges->handleWebhook($request->getContent(), $request->header('X-Razorpay-Signature'), $request->header('X-Razorpay-Event-Id'));

        return response()->json($result);
    }
}
