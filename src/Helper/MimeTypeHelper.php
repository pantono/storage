<?php

namespace Pantono\Storage\Helper;

use Symfony\Component\Mime\MimeTypes;

class MimeTypeHelper
{
    public static function detectMimeType(string $fileData): ?string
    {
        $fInfo = new \finfo(FILEINFO_MIME_TYPE);
        return $fInfo->buffer($fileData) ?: null;
    }

    public static function guessMimeType(string $filename, ?string $fileData = null): ?string
    {
        if ($fileData !== null) {
            $mime = self::detectMimeType($fileData);
            if ($mime) {
                return $mime;
            }
        }

        $types = new MimeTypes();
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        if (!$extension) {
            return null;
        }
        $result = $types->getMimeTypes($extension);
        if (sizeof($result) == 0) {
            return null;
        }
        return $result[0];
    }
}
