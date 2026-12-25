<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Finance\Attachment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReceiptController extends Controller
{
    /** Shows a receipt in the browser. The type was checked when it was stored; the browser must not guess another one. */
    public function __invoke(Request $request, Attachment $attachment): StreamedResponse
    {
        abort_unless((bool) $request->user()?->is_active, 403);
        abort_if($attachment->purged_at !== null, 404);

        return Storage::disk($attachment->disk)->response($attachment->path, headers: [
            'Content-Type' => $attachment->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
