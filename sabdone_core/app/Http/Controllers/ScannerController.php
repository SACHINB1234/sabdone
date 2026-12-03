<?php

namespace App\Http\Controllers;

use App\Services\QrTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ScannerController extends Controller
{
    public function index(): View
    {
        return view('erp.scanner');
    }

    public function scan(Request $request, QrTokenService $tokens): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'device_id' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json($tokens->consume($data['token'], $request->user()->id, $data['device_id']));
    }
}
