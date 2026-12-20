<?php

namespace App\Http\Controllers;

use App\Services\ApiLog;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** App báo lại các lượt gọi API không tới được máy chủ, gửi khi có mạng lại. */
class ErrorReportController
{
    public function __invoke(Request $request): Response
    {
        $data = $request->validate([
            'errors' => 'required|list|max:50',
            'errors.*.ago' => 'required|integer|min:0|max:604800',
            'errors.*.method' => 'required|string|in:GET,POST',
            'errors.*.path' => ['required', 'string', 'max:200', 'regex:#^/[\w./-]*$#'],
            'errors.*.code' => 'required|string|max:40',
            'errors.*.status' => 'nullable|integer|min:0|max:599',
            'errors.*.message' => 'nullable|string|max:300',
            'errors.*.ms' => 'nullable|integer|min:0|max:3600000',
        ]);
        ApiLog::recordFromClient($request, $data['errors']);

        return response()->noContent();
    }
}
