<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Mail\OrientationCompletedMail;
use App\Models\Folder;
use App\Models\FolderCompletion;
use App\Models\OrientationAcknowledgement;
use App\Models\Slide;
use App\Models\SlideView;
use App\Models\User;
use App\Notifications\OrientationCompleted;
use App\Rules\Base64Image;
use App\Support\Base64FileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;
use Storage;

class OrientationController extends Controller
{
    public function welcome(): Response|RedirectResponse
    {
        $user = Auth::user()->load(["company", "jobPosition"]);

        if ($user->hasAcknowledgedOrientation()) {
            return redirect()->route("employee.completed");
        }

        if ($user->welcome_viewed_at !== null) {
            return redirect()->route("employee.folders.index");
        }

        return Inertia::render("Employee/Welcome", [
            "user" => [
                "name" => $user->name,
                "companyName" => $user->company?->name,
                "jobPosition" => $user->jobPosition?->name
            ],
        ]);
    }

    public function beginOrientation()
    {
        $user = Auth::user();

        if ($user->welcome_viewed_at === null) {
            $user->update(["welcome_viewed_at" => now()]);
        }

        return redirect()->route("employee.folders.index");
    }

    public function uploadSignedJobDescription(Request $request): RedirectResponse
    {
        $user = Auth::user();

        abort_if($user->jobDescriptionPath() === null, 404, "No Job Description is assigned to your role");

        if ($user->hasAcknowledgedOrientation()) {
            return back()->withErrors(["error" => "Your acknowledgement has already been submitted and can no longer be changed"]);
        }

        $request->validate(["signed_jd" => ["required", "file", "mimes:pdf", "max:10240"]]);

        if ($user->signed_jd_path) {
            Storage::disk("private")->delete($user->signed_jd_path);
        }

        $path = $request->file("signed_jd")->store("job-descriptions/signed", "private");

        $user->update([
            "signed_jd_path" => $path,
            "signed_jd_uploaded_at" => now()
        ]);

        return back()->with("success", "Signed Job Description uploaded successfully");
    }

    public function index(): Response|RedirectResponse
    {
        $user = Auth::user()->load(["company.document", "jobPosition"]);

        if ($user->hasAcknowledgedOrientation()) {
            return redirect()->route("employee.completed");
        }

        $folders = $user->orientationFolders();

        $completedIds = FolderCompletion::where("user_id", $user->id)
            ->pluck("folder_id")
            ->toArray();

        $folderList = $folders->values()->map(function (Folder $folder, int $index) use ($completedIds, $folders) {
            $isCompleted = in_array($folder->id, $completedIds);

            $isLocked = false;
            for ($i = 0; $i < $index; $i++) {
                if (!in_array($folders[$i]->id, $completedIds)) {
                    $isLocked = true;
                    break;
                }
            }

            return [
                "id" => $folder->id,
                "slug" => $folder->slug,
                "name" => $folder->name,
                "slide_count" => $folder->slideCount(),
                "completed" => $isCompleted,
                "locked" => $isLocked
            ];
        });

        $document = $user->jobDescriptionPath();

        return Inertia::render("Employee/FolderList", [
            "folders" => $folderList,
            "allCompleted" => $user->hasCompletedAllFolders(),
            "user" => [
                "name" => $user->name,
                "companyName" => $user->company?->name,
                "jobPosition" => $user->jobPosition?->name,
                "jd_path" => $document,
                "signed_jd_submitted" => $user->hasSubmittedSignedJobDescription()
            ],
        ]);
    }

    public function showFolder(Folder $folder): Response|RedirectResponse
    {
        $user = Auth::user();

        abort_unless($this->isFolderVisibleTo($user, $folder), 403, "You do not have access to this folder");

        if (!$this->previousModulesCompleted($user, $folder)) {
            return redirect()->route("employee.folders.index")
                ->withErrors(["folder" => "You must complete the previous module first"]);
        }

        $isCompleted = $user->hasCompletedFolder($folder);

        $folder->load("keyTopics.slides");

        $slides = $folder->keyTopics
            ->sortBy("order")
            ->flatMap(function ($topic) {
                return $topic->slides->sortBy("order")->map(fn($slide) => [
                    "id" => $slide->id,
                    "type" => $slide->type,
                    "file_url" => $slide->fileUrl(),
                    "order" => $slide->order,
                    "topic_id" => $topic->id,
                    "topic_name" => $topic->label
                ]);
            })->values();

        $viewedSlideIds = SlideView::where("user_id", $user->id)
            ->whereIn("slide_id", $slides->pluck("id"))
            ->pluck("slide_id")
            ->values();

        return Inertia::render("Employee/FolderViewer", [
            "folder" => [
                "id" => $folder->id,
                "slug" => $folder->slug,
                "name" => $folder->name
            ],
            "slides" => $slides,
            "isCompleted" => $isCompleted,
            "viewedSlideIds" => $viewedSlideIds
        ]);
    }

    public function recordSlideView(Slide $slide): JsonResponse
    {
        $user = Auth::user();
        $folder = $slide->keyTopic?->folder ?? $slide->folder;

        abort_if($folder === null, 404, "This slide is not attached to a module");

        abort_unless($this->isFolderVisibleTo($user, $folder), 403, "You do not have access to this module");
        abort_unless($this->previousModulesCompleted($user, $folder), 403, "You must complete the previous module first");

        $slideIds = $folder->orderedSlides()->pluck("id");
        $position = $slideIds->search($slide->id);

        abort_if($position === false, 404);

        $earlierIds = $slideIds->take($position);

        $viewedEarlier = SlideView::where("user_id", $user->id)
            ->whereIn("slide_id", $earlierIds)
            ->count();

        if ($viewedEarlier < $earlierIds->count()) {
            return response()->json([
                "message" => "Previous slides in this module must be viewed first"
            ], 422);
        }

        SlideView::firstOrCreate(
            ["user_id" => $user->id, "slide_id" => $slide->id],
            ["viewed_at" => now()]
        );

        return response()->json(["viewed" => true]);
    }

    public function completeFolder(Folder $folder): RedirectResponse
    {
        $user = Auth::user();

        abort_unless($this->isFolderVisibleTo($user, $folder), 403);

        if (!$user->hasCompletedFolder($folder)) {
            if (!$this->previousModulesCompleted($user, $folder)) {
                return redirect()->route("employee.folders.index")
                    ->withErrors(["folder" => "You must complete the previous module first"]);
            }

            $slideIds = $folder->orderedSlides()->pluck("id");

            if ($slideIds->isEmpty()) {
                return back()->withErrors([
                    "error" => "This module has no content yet. Please contact your administrator"
                ]);
            }

            $viewedCount = SlideView::where("user_id", $user->id)
                ->whereIn("slide_id", $slideIds)
                ->count();

            if ($viewedCount < $slideIds->count()) {
                return back()->withErrors([
                    "error" => "You must view every slide in this module before completing it"
                ]);
            }
        }

        FolderCompletion::firstOrCreate(
            ["user_id" => $user->id, "folder_id" => $folder->id],
            ["completed_at" => now()]
        );

        if ($user->hasCompletedAllFolders()) {
            return redirect()->route("employee.acknowledgement");
        }

        return redirect()->route("employee.folders.index")
            ->with("success", "Module completed. Keep going!");
    }

    public function acknowledgement(): Response|RedirectResponse
    {
        $user = Auth::user()->load("company.document", "jobPosition");

        if (!$user->hasCompletedAllFolders()) {
            return redirect()->route("employee.folders.index");
        }

        if ($user->hasAcknowledgedOrientation()) {
            return redirect()->route("employee.completed");
        }

        return Inertia::render("Employee/Acknowledgement", [
            "user" => $user->only("name"),
            "progress" => $user->orientationProgress(),
            "jdPath" => $user->jobDescriptionPath(),
            "signedJdSubmitted" => $user->hasSubmittedSignedJobDescription()
        ]);
    }

    public function submitAcknowledgement(Request $request): RedirectResponse
    {
        $user = Auth::user();

        if (!$user->hasCompletedAllFolders()) {
            return back()->withErrors(["error" => "You must complete all modules first"]);
        }

        if ($user->jobDescriptionPath() !== null && !$user->hasSubmittedSignedJobDescription()) {
            return back()->withErrors(["error" => "You must upload your signed Job Description/KPI first"]);
        }

        if ($user->hasAcknowledgedOrientation()) {
            return redirect()->route("employee.completed");
        }

        $validated = $request->validate([
            "full_name" => [
                "required",
                "string",
                function ($attribute, $value, $fail) use ($user) {
                    if (strtolower(trim($value)) !== strtolower(trim($user->name))) {
                        $fail("Your name does not match our records. Please type your full name exactly as registered");
                    }
                }
            ],
            "signature" => ["required", "string", new Base64Image(maxBytes: 2 * 1024 * 1024)],
            "photo" => ["required", "string", new Base64Image(maxBytes: 5 * 1024 * 1024)],
            "consented" => ["required", "accepted"]
        ]);

        $signaturePath = Base64FileStorage::store(
            $validated["signature"],
            "acknowledgements/signatures",
            $user->id . "_" . now()->timestamp . "_signature.png"
        );

        $photoPath = Base64FileStorage::store(
            $validated["photo"],
            "acknowledgements/photos",
            $user->id . "_" . now()->timestamp . "_photo.jpg"
        );

        $acknowledgedAt = now()->startOfSecond();
        $ipAddress = (string) $request->ip();
        $userAgent = (string) $request->userAgent();

        $hash = OrientationAcknowledgement::fingerprint(
            $user->id,
            $validated["full_name"],
            $signaturePath,
            $photoPath,
            $acknowledgedAt,
            $ipAddress,
            $userAgent
        );

        if ($hash === null) {
            Storage::disk("private")->delete([$signaturePath, $photoPath]);

            return back()->withErrors([
                "error" => "We could not save your signature or photo. Please try again"
            ]);
        }

        OrientationAcknowledgement::create([
            "user_id" => $user->id,
            "full_name_confirmation" => $validated["full_name"],
            "signature_path" => $signaturePath,
            "photo_path" => $photoPath,
            "integrity_hash" => $hash,
            "integrity_version" => OrientationAcknowledgement::HASH_VERSION,
            "ip_address" => $request->ip(),
            "user_agent" => $request->userAgent(),
            "acknowledged_at" => $acknowledgedAt
        ]);

        $acknowledgedAtLabel = $acknowledgedAt->format("F j, Y g:i A");

        $admins = User::where("role", "admin")->get();
        foreach ($admins as $admin) {
            $admin->notify(new OrientationCompleted($user));

            Mail::to($admin->email)->send(
                new OrientationCompletedMail($user, $acknowledgedAtLabel)
            );
        }

        return redirect()->route("employee.completed");
    }

    public function completed(): Response|RedirectResponse
    {
        $user = Auth::user();

        if (!$user->hasAcknowledgedOrientation()) {
            return redirect()->route("employee.welcome");
        }

        $acknowledgement = $user->orientationAcknowledgement;

        $folders = $user->orientationFolders()->values();

        $completedIds = FolderCompletion::where("user_id", $user->id)
            ->pluck("folder_id")
            ->toArray();

        return Inertia::render("Employee/Completed", [
            "user" => $user->only("name"),
            "acknowledgedAt" => $acknowledgement->acknowledged_at->format("F j, Y g:i A"),
            "folders" => $folders->map(fn($folder) => [
                "id" => $folder->id,
                "slug" => $folder->slug,
                "name" => $folder->name,
                "slide_count" => $folder->slideCount(),
                "completed" => in_array($folder->id, $completedIds)
            ]),
        ]);
    }

    public function locked(): Response
    {
        return Inertia::render("Employee/AccountExpired");
    }

    private function foldersFor(User $user): Collection
    {
        return $user->orientationFolders()->values();
    }

    private function isFolderVisibleTo(User $user, Folder $folder): bool
    {
        return $this->foldersFor($user)->contains("id", $folder->id);
    }

    private function previousModulesCompleted(User $user, Folder $folder): bool
    {
        $folders = $this->foldersFor($user);
        $index = $folders->search(fn($f) => $f->id === $folder->id);

        if ($index === false) {
            return false;
        }

        $completedIds = FolderCompletion::where("user_id", $user->id)
            ->pluck("folder_id");

        return $folders->take($index)->every(fn($f) => $completedIds->contains($f->id));
    }
}