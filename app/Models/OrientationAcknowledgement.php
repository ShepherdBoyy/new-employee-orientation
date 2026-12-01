<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Storage;

class OrientationAcknowledgement extends Model
{
    public const HASH_VERSION = 2;

    public $timestamps = false;

    protected $fillable = [
        "user_id",
        "full_name_confirmation",
        "signature_path",
        "photo_path",
        "integrity_hash",
        "integrity_version",
        "ip_address",
        "user_agent",
        "acknowledged_at"
    ];

    protected $hidden = [
        "signature_path",
        "photo_path",
        "integrity_hash"
    ];

    protected function casts(): array
    {
        return [
            "acknowledged_at" => "datetime"
        ];
    }

    public static function fileDigest(string $path): ?string
    {
        $disk = Storage::disk("private");

        if (!$disk->exists($path)) {
            return null;
        }

        return hash("sha256", $disk->get($path));
    }

    public static function fingerprint(
        int $userId,
        string $fullName,
        string $signaturePath,
        string $photoPath,
        CarbonInterface $acknowledgedAt,
        string $ipAddress,
        string $userAgent
    ): ?string {
        $signatureDigest = self::fileDigest($signaturePath);
        $photoDigest = self::fileDigest($photoPath);

        if ($signatureDigest === null || $photoDigest === null) {
            return null;
        }

        $payload = json_encode([
            "version" => self::HASH_VERSION,
            "user_id" => $userId,
            "full_name" => $fullName,
            "signature_sha256" => $signatureDigest,
            "photo_sha256" => $photoDigest,
            "acknowledged_at" => $acknowledgedAt->copy()->utc()->format("Y-m-d\TH:i:s\Z"),
            "ip_address" => $ipAddress,
            "user_agent" => $userAgent
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return hash_hmac("sha256", $payload, (string) config("app.key"));
    }
    
    public function verifyIntegrity(): bool
    {
        $expected = (int) $this->integrity_version === 1
            ? $this->legacyHash()
            : $this->currentHash();

        return $expected !== null && hash_equals($expected, (string) $this->integrity_hash);
    }

    private function legacyHash(): string
    {
        return hash("sha256", implode("|", [
            $this->user_id,
            $this->full_name_confirmation,
            $this->signature_path,
            $this->photo_path,
            $this->acknowledged_at->format("F j, Y g:i A")
        ]));
    }

    private function currentHash(): ?string
    {
        return self::fingerprint(
            (int) $this->user_id,
            (string) $this->full_name_confirmation,
            (string) $this->signature_path,
            (string) $this->photo_path,
            $this->acknowledged_at,
            (string) $this->ip_address,
            (string) $this->user_agent
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}