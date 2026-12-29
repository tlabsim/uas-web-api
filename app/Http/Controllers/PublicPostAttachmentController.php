<?php

namespace App\Http\Controllers;

use App\Models\PostAttachment;
use App\Support\WebsiteUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PublicPostAttachmentController extends Controller
{
    public function show(Request $request, string $publicKey, ?string $filename = null)
    {
        $attachment = PostAttachment::where('public_key', $publicKey)->whereHas('post', fn ($post) => $post
            ->where('post_status', 'Published')
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now())))
            ->firstOrFail();

        $path = $attachment->attachment_uri;
        abort_unless($path, 404);

        $headers = [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Robots-Tag' => 'noindex',
        ];

        if ($attachment->mime_type) {
            $headers['Content-Type'] = $attachment->mime_type;
        }

        $disk = $attachment->attachmentDisk();
        abort_unless(Storage::disk($disk)->exists($path), 404);

        return Storage::disk($disk)->response(
            $path,
            $attachment->publicFileName(),
            $headers,
            WebsiteUpload::disposition($attachment->mime_type)
        );
    }
}
