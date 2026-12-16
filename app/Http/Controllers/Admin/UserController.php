<?php

namespace App\Http\Controllers\Admin;

use App\Exports\EmployeesExport;
use App\Http\Controllers\Controller;
use App\Mail\EmployeeWelcomeMail;
use App\Models\Company;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\StoredFiles;
use Auth;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class UserController extends Controller
{
    public function admins(): Response
    {
        $admins = User::where("role", "admin")
            ->latest()
            ->get();

        return Inertia::render("Admin/Users/Admins", [
            "admins" => $admins,
        ]);
    }

    public function index(Request $request): Response
    {
        $perPage = $request->query("per_page", 10);

        $baseQuery = User::query()
            ->where("role", "employee")
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->input('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', '%' . $search . '%')
                        ->orWhere('email', 'like', '%' . $search . '%');
                });
            })
            ->when($request->filled('company_id'), function ($query) use ($request) {
                $query->where('company_id', $request->input('company_id'));
            });

        $stats = [
            "total" => (clone $baseQuery)->count(),
            "acknowledged" => (clone $baseQuery)->whereHas("orientationAcknowledgement")->count(),
            "in_progress" => (clone $baseQuery)
                ->whereDoesntHave("orientationAcknowledgement")
                ->whereHas("folderCompletions")
                ->count(),
            "not_started" => (clone $baseQuery)
                ->whereDoesntHave("orientationAcknowledgement")
                ->whereDoesntHave("folderCompletions")
                ->count()
        ];

        $employees = (clone $baseQuery)
            ->when($request->filled("status"), function ($query) use ($request) {
                match ($request->input("status")) {
                    "acknowledged" => $query->whereHas("orientationAcknowledgement"),
                    "in_progress" => $query->whereDoesntHave("orientationAcknowledgement")->whereHas("folderCompletions"),
                    "not_started" => $query->whereDoesntHave("orientationAcknowledgement")->whereDoesntHave("folderCompletions"),
                    default => $query
                };
            })
            ->with("company", "jobPosition")
            ->latest()
            ->paginate($perPage)
            ->withQueryString()
            ->through(function (User $employee) {
                $totalFolders = $employee->company
                    ? $employee->company->foldersForEmployee($employee)->count()
                    : 0;

                $completedFolders = $employee->folderCompletions()->count();

                $status = match (true) {
                    $employee->hasAcknowledgedOrientation() => "acknowledged",
                    $completedFolders > 0 => "in_progress",
                    default => "not_started"
                };

                return [
                    "id" => $employee->id,
                    "name" => $employee->name,
                    "email" => $employee->email,
                    "expires_at" => $employee->expires_at,
                    "company" => $employee->company,
                    "job_position" => $employee->jobPosition,
                    "total_folders" => $totalFolders,
                    "completed_folders" => $completedFolders,
                    "status" => $status
                ];
            });

        $companies = Company::with([
            "jobs" => function ($query) {
                $query->select("job_positions.id", "job_positions.name")
                    ->whereHas("document", function ($q) {
                        $q->whereColumn("documents.company_id", "company_job_position.company_id");
                    });
            }
        ])->get(["id", "name"]);

        return Inertia::render("Admin/Users/Employees", [
            "employees" => $employees,
            "companies" => $companies,
            "stats" => $stats,
            "filters" => [
                "search" => $request->input("search"),
                "company_id" => $request->input("company_id"),
                "status" => $request->input("status"),
                "per_page" => (int) $perPage,
            ]
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            "name" => ["required", "string", "max:255"],
            "email" => ["required", "email", "unique:users,email"],
            "role" => ["required", Rule::in(["admin", "employee"])],
            "company_id" => ["nullable", "exists:companies,id", Rule::requiredIf($request->role === "employee")],
            "job_position_id" => ["nullable", "exists:job_positions,id"],
        ]);

        $plainPassword = $validated["role"] === "admin"
            ? User::generateDefaultPassword($validated["name"])
            : User::generateTemporaryPassword();

        try {
            $user = DB::transaction(function () use ($validated, $plainPassword) {
                $user = User::create([
                    "name" => $validated["name"],
                    "email" => $validated["email"],
                    "role" => $validated["role"],
                    "company_id" => $validated["role"] === "admin" ? null : $validated["company_id"],
                    "job_position_id" => $validated['role'] === "admin" ? null : ($validated["job_position_id"] ?? null),
                    "password" => $plainPassword,
                    "expires_at" => $validated["role"] === "employee" ? now()->addDays(2) : null
                ]);

                if ($user->isEmployee()) {
                    Mail::to($user->email)->send(new EmployeeWelcomeMail($user, $plainPassword));
                }

                return $user;
            });
        } catch (TransportExceptionInterface $e) {
            report($e);

            return back()->withErrors([
                "email" => "The account was not created because the login e-mail could not be sent. Please check the mail settings and try again"
            ]);
        }

        AuditLogger::record(
            "created",
            ucfirst($user->role) . " \"{$user->name}\" ({$user->email}) was created",
            $user,
            [],
            $user->only(["name", "email", "role", "company_id", "job_position_id"]),
        );

        return back()->with("success", "User created successfully");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            "name" => ["required", "string", "max:255"],
            "email" => ["required", "email", Rule::unique("users")->ignore($user->id)],
            "company_id" => [
                "nullable",
                "exists:companies,id",
                Rule::requiredIf($user->role === "employee")
            ],
            "job_position_id" => ["nullable", "exists:job_positions,id"]
        ]);

        $oldValues = $user->only(["name", "email", "company_id", "job_position_id"]);

        $user->update([
            "name" => $validated["name"],
            "email" => $validated["email"],
            "company_id" => $user->isAdmin() ? null : $validated["company_id"],
            "job_position_id" => $user->isAdmin() ? null : ($validated["job_position_id"] ?? null)
        ]);

        AuditLogger::record(
            "updated",
            ucfirst($user->role) . " \"{$user->name}\" was updated",
            $user,
            $oldValues,
            $user->only(["name", "email", "company_id", "job_position_id"])
        );

        return back()->with("success", "User updated successfully");
    }

    public function resendCredentials(User $user): RedirectResponse
    {
        if (!$user->isEmployee()) {
            return back()->withErrors([
                "error" => "Credentials can only be resent to employee accounts"
            ]);
        }

        if (!$user->hasAcknowledgedOrientation()) {
            return back()->withErrors([
                "error" => "{$user->name} has already completed orientation, so there is no need for new credentials"
            ]);
        }

        $plainPassword = User::generateTemporaryPassword();

        try {
            DB::transaction(function () use ($user, $plainPassword) {
                $user->password = $plainPassword;
                $user->expires_at = now()->addDays(2);
                $user->setRememberToken(Str::random(60));
                $user->save();

                Mail::to($user->email)->send(new EmployeeWelcomeMail($user, $plainPassword));
            });
        } catch (TransportExceptionInterface $e) {
            report($e);

            return back()->withErrors([
                "error" => "The e-mail could not be sent, so the password was not changed. Please check the mail settings and try again"
            ]);
        }

        AuditLogger::record(
            "credentials_resent",
            "New login credentials were sent to employee \"{$user->name}\" ({$user->email})",
            $user
        );

        return back()->with("success", "New credentials were sent to {$user->email}");
    }

    public function destroy(User $user): RedirectResponse
    {
        $privatePaths = $user->privateFilePaths();

        AuditLogger::record(
            "deleted",
            ucfirst($user->role) . " \"{$user->name}\" ({$user->email}) was deleted",
            $user
        );

        $user->delete();

        StoredFiles::deletePrivate($privatePaths);

        return back()->with("success", "User deleted successfully");
    }

    public function progress(User $user): JsonResponse
    {
        abort_unless($user->isEmployee(), 404);

        $folders = $user->company
            ? $user->company->foldersForEmployee($user)
            : collect();

        $completions = $user->folderCompletions()
            ->pluck("completed_at", "folder_id");

        $folderProgress = $folders->map(function ($folder) use ($completions) {
            return [
                "id" => $folder->id,
                "name" => $folder->name,
                "slide_count" => $folder->slideCount(),
                "completed" => $completions->has($folder->id),
                "completed_at" => $completions->get($folder->id)
            ];
        });

        $acknowledgement = $user->orientationAcknowledgement;

        return response()->json([
            "folders" => $folderProgress,
            "acknowledgement" => $acknowledgement ? [
                "acknowledged_at" => $acknowledgement->acknowledged_at->format("F j, Y g:i A"),
            ] : null,
            "signed_jd_submitted" => $user->hasSubmittedSignedJobDescription(),
            "signed_jd_uploaded_at" => $user->signed_jd_uploaded_at?->format("F j, Y g:i A")
        ]);
    }

    public function downloadSignedJobDescription(User $user)
    {
        abort_unless($user->isEmployee(), 404);
        abort_if(!$user->hasSubmittedSignedJobDescription(), 404, "This employee has not uploaded a signed Job Description yet");

        AuditLogger::record(
            "exported",
            "Downloaded signed Job Description for \"{$user->name}\"",
            $user
        );

        return Storage::disk("private")->download(
            $user->signed_jd_path,
            Str::slug($user->name) . "-signed-jd.pdf"
        );
    }
    public function exportAcknowledgementPdf(User $user)
    {
        abort_unless($user->isEmployee(), 404);

        $acknowledgement = $user->orientationAcknowledgement;

        abort_if(!$acknowledgement, 404, "This employee has not submitted their acknowledgement yet");

        if (!$acknowledgement->verifyIntegrity()) {
            AuditLogger::record(
                "integrity_failed",
                "Integrity check FAILED for \"{$user->name}\"'s acknowledgement record; certificate not issued",
                $user
            );
            abort(409, "This acknowledgement record failed its integrity check, so no certificate was issued. Please contact your system administrator");
        }

        abort_if(
            !$user->company,
            422,
            "This employee is no longer assigned to a company, so the module list for the certificate cannot be built. Assign the employee to a company first."
        );

        AuditLogger::record(
            "exported",
            "Exported acknowledgement PDF for \"{$user->name}\"",
            $user
        );

        $folders = $user->orientationFolders()->load("keyTopics.slides");

        $modules = $folders
            ->map(function ($folder) {
                $keyTopics = $folder->keyTopics
                    ->filter(fn($topic) => $topic->slides->isNotEmpty())
                    ->sortBy("order")
                    ->pluck("label")
                    ->values()
                    ->toArray();

                return [
                    "name" => $folder->name,
                    "key_topics" => $keyTopics
                ];
            })
            ->filter(fn($module) => !empty($module["key_topics"]))
            ->values();

        $signaturePath = Storage::disk("private")->path($acknowledgement->getRawOriginal("signature_path"));
        $photoPath = Storage::disk("private")->path($acknowledgement->getRawOriginal("photo_path"));

        $hrAdmin = Auth::user();
        $hrSignaturePath = $hrAdmin->hasSignature()
            ? Storage::disk("private")->path($hrAdmin->signature_path)
            : null;

        $pdf = Pdf::loadView("pdf.acknowledgement-certificate", [
            "employeeName" => $user->name,
            "jobPosition" => $user->jobPosition?->name,
            "companyName" => $user->company?->name,
            "acknowledgedAt" => $acknowledgement->acknowledged_at->format("F j, Y"),
            "integrityCode" => strtoupper(substr($acknowledgement->integrity_hash, 0, 16)),
            "modules" => $modules,
            "fullNameConfirmation" => $acknowledgement->full_name_confirmation,
            "signaturePath" => $signaturePath,
            "photoPath" => $photoPath,
            "hrAdminName" => $hrAdmin->name,
            "hrSignaturePath" => $hrSignaturePath,
            "generatedAt" => now()->format("F j, Y \\a\\t g:i A"),
            "hasJobDescription" => $user->jobDescriptionPath() !== null,
            "signedJdUploadedAt" => $user->signed_jd_uploaded_at?->format("F j, Y g:i A"),
        ]);

        $filename = Str::slug($user->name) . "-orientation-acknowledgement.pdf";

        return $pdf->stream($filename);
    }

    public function exportEmployees()
    {
        AuditLogger::record("exported", "Exported the employee list");

        $filename = "employees-" . now()->format("Y-m-d") . ".xlsx";

        return Excel::download(new EmployeesExport, $filename);
    }
}