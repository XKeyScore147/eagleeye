<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounts\OtpService;
use Illuminate\Http\Request;

class OtpController extends Controller
{
    public function __construct(private readonly OtpService $otp) {}

    public function status(Request $request)
    {
        return response()->json($this->otp->status($request->user()));
    }

    public function send(Request $request)
    {
        $data = $request->validate(['channel' => ['required', 'in:email,sms']]);

        return response()->json($this->otp->send($request->user(), $data['channel']));
    }

    public function verify(Request $request)
    {
        $data = $request->validate(['channel' => ['required', 'in:email,sms'], 'code' => ['required', 'string', 'max:10']]);
        $this->otp->verify($request->user(), $data['channel'], $data['code']);

        return response()->json(['verified' => true, 'channel' => $data['channel'], 'contacts' => $this->otp->status($request->user()->fresh())]);
    }
}
