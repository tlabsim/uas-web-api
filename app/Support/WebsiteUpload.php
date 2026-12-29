<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class WebsiteUpload
{
    private const TYPES = [
        'image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/gif' => ['gif'],
        'image/webp' => ['webp'], 'image/avif' => ['avif'],
        'application/pdf' => ['pdf'], 'video/mp4' => ['mp4'], 'video/webm' => ['webm'],
        'audio/mpeg' => ['mp3'], 'audio/ogg' => ['ogg'], 'audio/wav' => ['wav'],
        'application/msword' => ['doc'], 'application/vnd.ms-excel' => ['xls'],
        'application/vnd.ms-powerpoint' => ['ppt'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx'],
    ];

    public static function extension(UploadedFile $file, string $field = 'file'): string
    {
        $mime = $file->getMimeType();
        $extensions = self::TYPES[$mime] ?? [];
        if (! $file->isValid() || ! in_array(strtolower($file->getClientOriginalExtension()), $extensions, true)) {
            throw ValidationException::withMessages([$field => 'Choose a supported image, PDF, Office document, audio or video with a matching file extension.']);
        }
        if (str_starts_with($mime, 'image/')) {
            $size = @getimagesize($file->getPathname());
            if (! $size || $size['mime'] !== $mime || $size[0] * $size[1] > 32000000) {
                throw ValidationException::withMessages([$field => 'Choose a valid image up to 32 megapixels.']);
            }
        }

        return $extensions[0];
    }

    public static function disposition(?string $mime): string
    {
        return isset(self::TYPES[$mime]) && ! str_starts_with($mime, 'application/') ? 'inline' : 'attachment';
    }
}
