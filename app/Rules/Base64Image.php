<?php

namespace App\Rules;

use App\Support\Base64FileStorage;
use Closure;
use finfo;
use Illuminate\Contracts\Validation\ValidationRule;

class Base64Image implements ValidationRule
{
    public function __construct(
        private readonly array $allowedMimes = ["image/png", "image/jpeg"],
        private readonly int $maxBytes = 2 * 1024 * 1024,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value)) {
            $fail("The :attribute must be an image.");
            return;
        }

        // Base64 text is about 4/3 the size of the data it carries. Turn away
        // absurdly long input before spending memory decoding it.
        if (strlen($value) > (int) ceil($this->maxBytes * 4 / 3) + 100) {
            $fail("The :attribute is too large.");
            return;
        }

        $decoded = Base64FileStorage::decode($value);

        if ($decoded === null || $decoded === "") {
            $fail("The :attribute is not a valid image.");
            return;
        }

        if (strlen($decoded) > $this->maxBytes) {
            $fail("The :attribute is too large.");
            return;
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($decoded);

        if (!in_array($mime, $this->allowedMimes, true) || @getimagesizefromstring($decoded) === false) {
            $labels = array_map(fn(string $m) => strtoupper(substr($m, strpos($m, "/") + 1)), $this->allowedMimes);

            $fail("The :attribute must be a valid " . implode(" or ", $labels) . " image.");
        }
    }
}