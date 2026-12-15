<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class Base64FileStorage
{
    public static function decode(string $base64): ?string
    {
        $data = preg_replace("/^data:\w+\/[a-zA-Z0-9.+-]+;base64,/", "", $base64);
        $decoded = base64_decode($data, true);

        return $decoded === false ? null : $decoded;
    }

    public static function store(string $base64, string $folder, string $filename, string $disk = "private"): string
    {
        $decoded = self::decode($base64);

        if ($decoded === null || $decoded === "") {
            throw new InvalidArgumentException("The file data is not valid base64.");
        }

        $path = $folder . "/" . $filename;

        Storage::disk($disk)->put($path, $decoded);

        return $path;
    }
}