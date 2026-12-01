<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Folder extends Model
{
    protected $fillable = [
        "company_id",
        "employee_type",
        "name",
        "slug",
        "order"
    ];

    protected function casts(): array
    {
        return [
            "order" => "integer",
            "employee_type" => "string"
        ];
    }


    protected static function booted(): void
    {
        static::creating(function (Folder $folder) {
            if (empty($folder->slug)) {
                $folder->slug = static::generateUniqueSlug($folder->name);
            }
        });

        static::updating(function (Folder $folder) {
            if ($folder->isDirty("name") && !$folder->isDirty("slug")) {
                $folder->slug = static::generateUniqueSlug($folder->name, $folder->id);
            }
        });
    }

    protected static function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $slug = Str::slug($name);
        $original = $slug;
        $count = 1;

        while (
            static::where("slug", $slug)
                ->when($ignoreId, fn($q) => $q->where("id", "!=", $ignoreId))
                ->exists()
        ) {
            $slug = $original . "-" . $count++;
        }

        return $slug;
    }

    public function scopeOrdered($query): void
    {
        $query->orderBy("order");
    }

    public function scopeForCompany($query, int $companyId): void
    {
        $query->where("company_id", $companyId);
    }

    public function scopeVisibleTo($query, string $employeeType): void
    {
        $query->where(function ($q) use ($employeeType) {
            $q->where("employee_type", "both")
                ->orWhere("employee_type", $employeeType);
        });
    }

    public function isForBoth(): bool
    {
        return $this->employee_type === "both";
    }

    public function isFieldOnly(): bool
    {
        return $this->employee_type === "field";
    }

    public function isNonFieldOnly(): bool
    {
        return $this->employee_type === "non_field";
    }


    public function isCompletedBy(User $user): bool
    {
        return $this->completions()
            ->where("user_id", $user->id)
            ->exists();
    }

    public function orderedSlides(): Collection
    {
        return Slide::query()
            ->select("slides.*")
            ->join("folder_key_topics", "folder_key_topics.id", "=", "slides.folder_key_topic_id")
            ->where("slides.folder_id", $this->id)
            ->orderBy("folder_key_topics.order")
            ->orderBy("folder_key_topics.id")
            ->orderBy("slides.order")
            ->orderBy("slides.id")
            ->get();
    }

    public function slideCount(): int
    {
        return Slide::where("folder_id", $this->id)->count();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function keyTopics(): HasMany
    {
        return $this->hasMany(FolderKeyTopic::class)->orderBy("order");
    }

    public function completions(): HasMany
    {
        return $this->hasMany(FolderCompletion::class);
    }
}