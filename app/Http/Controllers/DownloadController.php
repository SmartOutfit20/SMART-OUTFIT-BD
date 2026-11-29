<?php

namespace App\Http\Controllers;

use App\Models\OrderDownload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadController extends Controller
{
    public function show(Request $request, string $token): StreamedResponse
    {
        $download = OrderDownload::query()
            ->with('order')
            ->where('token', $token)
            ->firstOrFail();

        abort_unless($download->order?->payment_status === 'verified', 403, 'Payment is not verified yet.');
        abort_if($download->isExpired(), 410, 'This download link has expired.');
        abort_unless(
            $download->isUnlimited() || $download->download_count < $download->download_limit,
            403,
            'Download limit reached.'
        );
        abort_unless(
            $download->file_path !== '' && Storage::disk('local')->exists($download->file_path),
            404,
            'File not found.'
        );

        $download->increment('download_count');

        $name = $download->file_name ?: basename($download->file_path);

        return Storage::disk('local')->download($download->file_path, $name);
    }
};
