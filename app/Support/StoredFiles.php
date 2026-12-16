<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

class StoredFiles
{
    public const PUBLIC_DISK = "public";
    public const PRIVATE_DISK = "private";

    public static function deletePublic(iterable $paths): void
    {
        self::delete(self::PUBLIC_DISK, $paths);
    }

    public static function deletePrivate(iterable $paths): void
    {
        self::delete(self::PRIVATE_DISK, $paths);
    }

    private static function delete(string $disk, iterable $paths): void
    {
        $paths = collect($paths)->filter()->unique()->values()->all();

        if ($paths !== []) {
            Storage::disk($disk)->delete($paths);
        }
    }
}